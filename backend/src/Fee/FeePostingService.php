<?php

declare(strict_types=1);

namespace ItiErp\Fee;

use Closure;
use DomainException;
use PDO;
use Throwable;

/**
 * Protected domain service only. NEVER expose this class through an unauthenticated
 * route. The injected authorizer must derive actor/institute from a verified session.
 *
 * All money is validated as decimal strings and calculated as integer paise.
 * Lock ordering: account -> financial source -> cash drawer.
 */
final class FeePostingService
{
    /** @param Closure(string, int, int): bool $authorizer */
    public function __construct(
        private readonly PDO $db,
        private readonly Closure $authorizer,
    ) {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /**
     * @param array<int, string> $allocations charge_id => decimal INR
     * @return array{payment_id:int, receipt_number:string, idempotent:bool}
     */
    public function postPayment(
        int $instituteId,
        int $actorId,
        int $accountId,
        string $amount,
        string $method,
        string $paymentNumber,
        string $receiptNumber,
        string $idempotencyKey,
        array $allocations,
        ?int $drawerId,
        ?string $nextDueDate,
        ?string $reference = null,
        bool $allowAdvanceCredit = false,
    ): array {
        $this->authorize('fee.payment.post', $instituteId, $actorId);
        $total = Money::positive($amount);
        if (!in_array($method, ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE', 'OTHER'], true)) {
            throw new DomainException('Invalid payment method');
        }
        if (($method === 'CASH') !== ($drawerId !== null)) {
            throw new DomainException('Cash payment requires a drawer; noncash must not use one');
        }
        $this->required($paymentNumber, $receiptNumber, $idempotencyKey);
        $this->validateDate($nextDueDate);

        return $this->transaction(function () use (
            $instituteId, $actorId, $accountId, $total, $method, $paymentNumber,
            $receiptNumber, $idempotencyKey, $allocations, $drawerId, $nextDueDate, $reference, $allowAdvanceCredit
        ): array {
            $account = $this->account($instituteId, $accountId);
            $existing = $this->one(
                'SELECT id, student_fee_account_id, amount FROM fee_payments WHERE institute_id = ? AND idempotency_key = ?',
                [$instituteId, $idempotencyKey]
            );
            if ($existing !== null) {
                if ((int) $existing['student_fee_account_id'] !== $accountId
                    || Money::paise((string) $existing['amount']) !== $total) {
                    throw new DomainException('Idempotency key reused for another payment');
                }
                $receipt = $this->one('SELECT receipt_number FROM fee_receipts WHERE institute_id = ? AND payment_id = ?', [$instituteId, $existing['id']]);
                if ($receipt === null) {
                    throw new DomainException('Existing payment has no receipt; investigate incomplete posting');
                }
                return ['payment_id' => (int) $existing['id'], 'receipt_number' => (string) $receipt['receipt_number'], 'idempotent' => true];
            }
            if ($account['account_status'] !== 'OPEN') {
                throw new DomainException('Fee account is not open');
            }
            $allocated = 0;
            foreach ($allocations as $chargeId => $part) {
                if (!is_int($chargeId) || $chargeId <= 0) {
                    throw new DomainException('Invalid charge identifier');
                }
                $p = Money::positive($part);
                $available = $this->chargeDue($instituteId, $accountId, $chargeId);
                if ($p > $available) {
                    throw new DomainException('Payment over-allocates a charge');
                }
                $allocated += $p;
            }
            if ($allocated > $total) {
                throw new DomainException('Total allocations exceed payment');
            }
            if ($allocated < $total) {
                if (!$allowAdvanceCredit) {
                    throw new DomainException('Unallocated advance credit requires explicit approval');
                }
                $this->authorize('fee.payment.advance', $instituteId, $actorId);
            }
            if ($drawerId !== null) {
                $this->openDrawer($instituteId, $drawerId);
            }
            $this->execute(
                'INSERT INTO fee_payments (institute_id, student_fee_account_id, payment_number, idempotency_key, amount, payment_method, reference_number, payment_date, status, collected_by, cash_drawer_session_id) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)',
                [$instituteId, $accountId, $paymentNumber, $idempotencyKey, Money::decimal($total), $method, $reference, 'POSTED', $actorId, $drawerId]
            );
            $paymentId = (int) $this->db->lastInsertId();
            foreach ($allocations as $chargeId => $part) {
                $this->execute(
                    'INSERT INTO fee_payment_allocations (institute_id, fee_payment_id, student_fee_charge_id, student_fee_account_id, allocated_amount) VALUES (?, ?, ?, ?, ?)',
                    [$instituteId, $paymentId, $chargeId, $accountId, Money::decimal(Money::positive($part))]
                );
            }
            $this->execute(
                'INSERT INTO fee_receipts (institute_id, payment_id, receipt_number, issued_at, issued_by, status) VALUES (?, ?, ?, NOW(), ?, ?)',
                [$instituteId, $paymentId, $receiptNumber, $actorId, 'ISSUED']
            );
            $this->ledger($instituteId, $accountId, 'PAYMENT', 'fee_payments', $paymentId, 0, $total, $actorId);
            if ($drawerId !== null) {
                $this->movement($instituteId, $drawerId, 'PAYMENT_IN', 'fee_payments', $paymentId, $total, $actorId);
            }
            $this->setDue($instituteId, $accountId, $paymentId, $nextDueDate, 'PAYMENT', $actorId);
            return ['payment_id' => $paymentId, 'receipt_number' => $receiptNumber, 'idempotent' => false];
        });
    }

    /** Apply a pre-requested waiver with charge allocations, only once. */
    public function approveWaiver(int $instituteId, int $actorId, int $waiverId): void
    {
        $this->authorize('fee.waiver.approve', $instituteId, $actorId);
        $this->transaction(function () use ($instituteId, $actorId, $waiverId): void {
            $w = $this->one('SELECT * FROM fee_waivers WHERE id = ? AND institute_id = ?', [$waiverId, $instituteId]);
            if ($w === null) {
                throw new DomainException('Waiver not found');
            }
            $accountId = (int) $w['student_fee_account_id'];
            $this->account($instituteId, $accountId);
            $w = $this->requiredRow('SELECT * FROM fee_waivers WHERE id = ? AND institute_id = ? FOR UPDATE', [$waiverId, $instituteId]);
            if ($w['status'] !== 'PENDING' || (int) $w['requested_by'] === $actorId) {
                throw new DomainException('Waiver must be pending and approved by a different actor');
            }
            $parts = $this->all('SELECT student_fee_charge_id, allocated_amount FROM fee_waiver_allocations WHERE institute_id = ? AND fee_waiver_id = ?', [$instituteId, $waiverId]);
            $sum = 0;
            foreach ($parts as $part) {
                $p = Money::positive((string) $part['allocated_amount']);
                if ($p > $this->chargeDue($instituteId, $accountId, (int) $part['student_fee_charge_id'])) {
                    throw new DomainException('Waiver exceeds remaining charge');
                }
                $sum += $p;
            }
            if ($sum !== Money::positive((string) $w['amount'])) {
                throw new DomainException('Waiver allocations must equal waiver amount');
            }
            $this->execute('UPDATE fee_waivers SET status = ?, approved_by = ?, approved_at = NOW() WHERE id = ?', ['APPROVED', $actorId, $waiverId]);
            $this->ledger($instituteId, $accountId, 'WAIVER', 'fee_waivers', $waiverId, 0, $sum, $actorId);
            $this->refreshAccount($instituteId, $accountId, $actorId);
        });
    }

    /** Reserve available refund credit at approval, without paying it yet. */
    public function approveRefund(int $instituteId, int $actorId, int $refundId): void
    {
        $this->authorize('fee.refund.approve', $instituteId, $actorId);
        $this->transaction(function () use ($instituteId, $actorId, $refundId): void {
            $refund = $this->requiredRow('SELECT * FROM fee_refunds WHERE institute_id = ? AND id = ?', [$instituteId, $refundId]);
            $accountId = (int) $refund['student_fee_account_id'];
            $this->account($instituteId, $accountId);
            $refund = $this->requiredRow('SELECT * FROM fee_refunds WHERE institute_id = ? AND id = ? FOR UPDATE', [$instituteId, $refundId]);
            if ($refund['status'] !== 'PENDING' || (int) $refund['requested_by'] === $actorId) {
                throw new DomainException('Refund must be pending and approved by a different actor');
            }
            $amount = Money::positive((string) $refund['amount']);
            $this->verifyRefundSources($instituteId, $accountId, $refundId, $amount);
            if ($amount > $this->availableCredit($instituteId, $accountId) - $this->reservedRefunds($instituteId, $accountId)) {
                throw new DomainException('Insufficient unreserved available credit');
            }
            $this->execute('UPDATE fee_refunds SET status = ?, approved_by = ?, approved_at = NOW() WHERE id = ?', ['APPROVED', $actorId, $refundId]);
        });
    }

    /** Disburse a previously approved refund; re-check source and account credit. */
    public function payRefund(int $instituteId, int $actorId, int $refundId, ?int $drawerId): void
    {
        $this->authorize('fee.refund.pay', $instituteId, $actorId);
        $this->transaction(function () use ($instituteId, $actorId, $refundId, $drawerId): void {
            $refund = $this->requiredRow('SELECT * FROM fee_refunds WHERE institute_id = ? AND id = ?', [$instituteId, $refundId]);
            $accountId = (int) $refund['student_fee_account_id'];
            $this->account($instituteId, $accountId);
            $refund = $this->requiredRow('SELECT * FROM fee_refunds WHERE institute_id = ? AND id = ? FOR UPDATE', [$instituteId, $refundId]);
            if ($refund['status'] !== 'APPROVED') {
                throw new DomainException('Refund is not approved');
            }
            $amount = Money::positive((string) $refund['amount']);
            $this->verifyRefundSources($instituteId, $accountId, $refundId, $amount);
            if ($this->availableCredit($instituteId, $accountId) < $amount
                || $this->availableCredit($instituteId, $accountId) - $amount
                    < $this->reservedRefunds($instituteId, $accountId, $refundId)) {
                throw new DomainException('Insufficient credit after other refund reservations');
            }
            if (($refund['refund_method'] === 'CASH') !== ($drawerId !== null)) {
                throw new DomainException('Cash refunds need an active cash drawer');
            }
            if ($drawerId !== null) {
                $this->openDrawer($instituteId, $drawerId);
            }
            $this->execute(
                'UPDATE fee_refunds SET status = ?, paid_by = ?, refunded_at = NOW(), cash_drawer_session_id = ? WHERE id = ?',
                ['PAID', $actorId, $drawerId, $refundId]
            );
            $this->ledger($instituteId, $accountId, 'REFUND', 'fee_refunds', $refundId, $amount, 0, $actorId);
            $this->refreshAccount($instituteId, $accountId, $actorId);
            if ($drawerId !== null) {
                $this->movement($instituteId, $drawerId, 'REFUND_OUT', 'fee_refunds', $refundId, $amount, $actorId);
            }
        });
    }

    /** Execute one approved full reversal; no deletion of historical allocations. */
    public function executeReversal(int $instituteId, int $actorId, int $reversalId, ?int $cashDrawerId, ?string $nextDueDate): void
    {
        $this->authorize('fee.reversal.execute', $instituteId, $actorId);
        $this->transaction(function () use ($instituteId, $actorId, $reversalId, $cashDrawerId, $nextDueDate): void {
            $reversal = $this->requiredRow('SELECT * FROM fee_payment_reversals WHERE id = ? AND institute_id = ?', [$reversalId, $instituteId]);
            $payment = $this->requiredRow('SELECT * FROM fee_payments WHERE id = ? AND institute_id = ?', [$reversal['original_payment_id'], $instituteId]);
            $accountId = (int) $payment['student_fee_account_id'];
            $this->account($instituteId, $accountId);
            $reversal = $this->requiredRow('SELECT * FROM fee_payment_reversals WHERE id = ? AND institute_id = ? FOR UPDATE', [$reversalId, $instituteId]);
            $payment = $this->requiredRow('SELECT * FROM fee_payments WHERE id = ? AND institute_id = ? FOR UPDATE', [$reversal['original_payment_id'], $instituteId]);
            if ($reversal['status'] !== 'APPROVED' || $payment['status'] !== 'POSTED' || $reversal['approved_by'] === null
                || (int) $reversal['requested_by'] === $actorId) {
                throw new DomainException('Reversal not executable');
            }
            $linkedRefund = $this->one(
                "SELECT ra.id FROM fee_refund_allocations ra JOIN fee_refunds r ON r.id = ra.fee_refund_id AND r.institute_id = ra.institute_id WHERE ra.institute_id = ? AND ra.source_type = 'PAYMENT_CREDIT' AND ra.source_id = ? AND r.status IN ('APPROVED','PAID') LIMIT 1",
                [$instituteId, $payment['id']]
            );
            if ($linkedRefund !== null) {
                throw new DomainException('Cannot reverse a payment reserved or used by a refund');
            }
            $amount = Money::positive((string) $payment['amount']);
            $remainingCredit = max(0, $this->availableCredit($instituteId, $accountId) - $amount);
            if ($remainingCredit < $this->reservedRefunds($instituteId, $accountId)) {
                throw new DomainException('Reversal would invalidate reserved refund credit');
            }
            if ($payment['payment_method'] === 'CASH') {
                if ($cashDrawerId === null) {
                    throw new DomainException('Cash reversal requires an active drawer for cash outflow');
                }
                $this->openDrawer($instituteId, $cashDrawerId);
            } elseif ($cashDrawerId !== null) {
                throw new DomainException('Noncash reversal cannot affect cash drawer');
            }
            $this->execute('UPDATE fee_payment_reversals SET status = ?, reversed_at = NOW() WHERE id = ?', ['EXECUTED', $reversalId]);
            $this->execute('UPDATE fee_payments SET status = ? WHERE id = ?', ['REVERSED', $payment['id']]);
            $this->execute('UPDATE fee_receipts SET status = ?, voided_at = NOW(), void_reason = ? WHERE institute_id = ? AND payment_id = ?', ['VOID', 'Original payment reversed', $instituteId, $payment['id']]);
            $this->ledger($instituteId, $accountId, 'REVERSAL', 'fee_payment_reversals', $reversalId, $amount, 0, $actorId);
            $this->setDue($instituteId, $accountId, null, $nextDueDate, 'REVERSAL', $actorId);
            if ($cashDrawerId !== null) {
                $this->movement($instituteId, $cashDrawerId, 'PAYMENT_REVERSAL_OUT', 'fee_payment_reversals', $reversalId, $amount, $actorId);
            }
        });
    }

    /** Close a drawer under row lock; amount is operator-counted physical cash. */
    public function closeDrawer(int $instituteId, int $actorId, int $drawerId, string $countedCash, ?string $note): void
    {
        $this->authorize('fee.drawer.close', $instituteId, $actorId);
        $counted = Money::paise($countedCash);
        $this->transaction(function () use ($instituteId, $actorId, $drawerId, $counted, $note): void {
            $drawer = $this->openDrawer($instituteId, $drawerId);
            $expected = Money::paise((string) $drawer['opening_balance']);
            $rows = $this->all('SELECT movement_type, amount FROM cash_drawer_movements WHERE institute_id = ? AND cash_drawer_session_id = ?', [$instituteId, $drawerId]);
            foreach ($rows as $r) {
                $value = Money::positive((string) $r['amount']);
                if ($r['movement_type'] === 'OPENING') {
                    // Opening balance already comes from cash_drawer_sessions.
                    continue;
                }
                if (in_array($r['movement_type'], ['PAYMENT_IN', 'ADJUSTMENT_IN'], true)) {
                    $expected += $value;
                } else {
                    $expected -= $value;
                }
            }
            if ($expected < 0) {
                throw new DomainException('Cash drawer expected balance cannot be negative');
            }
            $this->execute(
                'UPDATE cash_drawer_sessions SET status = ?, closed_by = ?, closed_at = NOW(), expected_closing_balance = ?, actual_closing_balance = ?, difference_amount = ?, closing_note = ? WHERE institute_id = ? AND id = ?',
                ['CLOSED', $actorId, Money::decimal($expected), Money::decimal($counted), self::signedDecimal($counted - $expected), $note, $instituteId, $drawerId]
            );
        });
    }

    private static function signedDecimal(int $paise): string
    {
        return ($paise < 0 ? '-' : '') . Money::decimal(abs($paise));
    }

    private function chargeDue(int $instituteId, int $accountId, int $chargeId): int
    {
        $charge = $this->requiredRow(
            'SELECT amount FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ? AND id = ?',
            [$instituteId, $accountId, $chargeId]
        );
        $charged = Money::positive((string) $charge['amount']);
        $payments = $this->one(
            "SELECT COALESCE(SUM(a.allocated_amount), 0) total FROM fee_payment_allocations a JOIN fee_payments p ON p.id = a.fee_payment_id AND p.institute_id = a.institute_id WHERE a.institute_id = ? AND a.student_fee_account_id = ? AND a.student_fee_charge_id = ? AND p.status = 'POSTED'",
            [$instituteId, $accountId, $chargeId]
        );
        $waivers = $this->one(
            "SELECT COALESCE(SUM(a.allocated_amount), 0) total FROM fee_waiver_allocations a JOIN fee_waivers w ON w.id = a.fee_waiver_id AND w.institute_id = a.institute_id WHERE a.institute_id = ? AND a.student_fee_account_id = ? AND a.student_fee_charge_id = ? AND w.status = 'APPROVED'",
            [$instituteId, $accountId, $chargeId]
        );
        $adjustments = $this->all(
            "SELECT adjustment_type, amount FROM student_fee_charge_adjustments WHERE institute_id = ? AND student_fee_account_id = ? AND student_fee_charge_id = ? AND status = 'APPROVED'",
            [$instituteId, $accountId, $chargeId]
        );
        $due = $charged - Money::paise((string) $payments['total']) - Money::paise((string) $waivers['total']);
        foreach ($adjustments as $adjustment) {
            $v = Money::positive((string) $adjustment['amount']);
            $due += $adjustment['adjustment_type'] === 'DEBIT' ? $v : -$v;
        }
        return max(0, $due);
    }

    private function availableCredit(int $instituteId, int $accountId): int
    {
        $row = $this->one(
            'SELECT COALESCE(SUM(credit_amount), 0) credits, COALESCE(SUM(debit_amount), 0) debits FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?',
            [$instituteId, $accountId]
        );
        return max(0, Money::paise((string) $row['credits']) - Money::paise((string) $row['debits']));
    }

    private function reservedRefunds(int $instituteId, int $accountId, ?int $excludeId = null): int
    {
        $row = $this->one(
            "SELECT COALESCE(SUM(amount), 0) total FROM fee_refunds WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'APPROVED' AND (? IS NULL OR id <> ?)",
            [$instituteId, $accountId, $excludeId, $excludeId]
        );
        return Money::paise((string) $row['total']);
    }

    private function verifyRefundSources(int $instituteId, int $accountId, int $refundId, int $amount): void
    {
        $parts = $this->all('SELECT source_type, source_id, allocated_amount FROM fee_refund_allocations WHERE institute_id = ? AND student_fee_account_id = ? AND fee_refund_id = ?', [$instituteId, $accountId, $refundId]);
        $total = 0;
        foreach ($parts as $part) {
            $p = Money::positive((string) $part['allocated_amount']);
            if ($part['source_type'] === 'PAYMENT_CREDIT') {
                $source = $this->requiredRow("SELECT amount FROM fee_payments WHERE id = ? AND institute_id = ? AND student_fee_account_id = ? AND status = 'POSTED'", [$part['source_id'], $instituteId, $accountId]);
                $applied = $this->one('SELECT COALESCE(SUM(allocated_amount), 0) total FROM fee_payment_allocations WHERE institute_id = ? AND student_fee_account_id = ? AND fee_payment_id = ?', [$instituteId, $accountId, $part['source_id']]);
                $capacity = Money::positive((string) $source['amount']) - Money::paise((string) $applied['total']);
            } elseif ($part['source_type'] === 'CHARGE_CREDIT') {
                $source = $this->requiredRow("SELECT amount FROM student_fee_charge_adjustments WHERE id = ? AND institute_id = ? AND student_fee_account_id = ? AND adjustment_type = 'CREDIT' AND status = 'APPROVED'", [$part['source_id'], $instituteId, $accountId]);
                $capacity = Money::positive((string) $source['amount']);
            } else {
                throw new DomainException('Unsupported refund source');
            }
            $used = $this->one(
                "SELECT COALESCE(SUM(a.allocated_amount), 0) total FROM fee_refund_allocations a JOIN fee_refunds r ON r.id = a.fee_refund_id AND r.institute_id = a.institute_id WHERE a.institute_id = ? AND a.source_type = ? AND a.source_id = ? AND a.fee_refund_id <> ? AND r.status IN ('APPROVED','PAID')",
                [$instituteId, $part['source_type'], $part['source_id'], $refundId]
            );
            if ($p > $capacity - Money::paise((string) $used['total'])) {
                throw new DomainException('Refund source credit over-allocated');
            }
            $total += $p;
        }
        if ($total !== $amount) {
            throw new DomainException('Refund sources must equal refund amount');
        }
    }

    /** @return array<string, mixed> */
    private function account(int $instituteId, int $accountId): array
    {
        $row = $this->requiredRow(
            'SELECT * FROM student_fee_accounts WHERE id = ? AND institute_id = ? FOR UPDATE',
            [$accountId, $instituteId]
        );
        if ($row['account_status'] === 'CLOSED') {
            throw new DomainException('Fee account closed');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function openDrawer(int $instituteId, int $drawerId): array
    {
        $drawer = $this->requiredRow(
            'SELECT * FROM cash_drawer_sessions WHERE id = ? AND institute_id = ? FOR UPDATE',
            [$drawerId, $instituteId]
        );
        if ($drawer['status'] !== 'OPEN') {
            throw new DomainException('Drawer is closed');
        }
        return $drawer;
    }

    /** Refresh settlement after a credit or refund while keeping existing due date if still unpaid. */
    private function refreshAccount(int $instituteId, int $accountId, int $actorId): void
    {
        $balance = $this->one('SELECT COALESCE(SUM(debit_amount), 0) debit, COALESCE(SUM(credit_amount), 0) credit FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?', [$instituteId, $accountId]);
        $net = Money::paise((string) $balance['debit']) - Money::paise((string) $balance['credit']);
        if ($net === 0) {
            $this->setDue($instituteId, $accountId, null, null, 'SETTLEMENT', $actorId);
        } elseif ($net < 0) {
            $this->execute('UPDATE student_fee_accounts SET account_status = ?, next_due_date = NULL WHERE institute_id = ? AND id = ?', ['OPEN', $instituteId, $accountId]);
        } else {
            $this->execute('UPDATE student_fee_accounts SET account_status = ? WHERE institute_id = ? AND id = ?', ['OPEN', $instituteId, $accountId]);
        }
    }

    private function setDue(int $instituteId, int $accountId, ?int $paymentId, ?string $date, string $source, int $actorId): void
    {
        $this->validateDate($date);
        $account = $this->account($instituteId, $accountId);
        $balance = $this->one('SELECT COALESCE(SUM(debit_amount), 0) debit, COALESCE(SUM(credit_amount), 0) credit FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?', [$instituteId, $accountId]);
        $outstanding = Money::paise((string) $balance['debit']) - Money::paise((string) $balance['credit']);
        if ($outstanding <= 0) {
            $date = null;
        } elseif ($date === null) {
            throw new DomainException('Next due date is required while outstanding remains');
        }
        $this->execute(
            'INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$instituteId, $accountId, $paymentId, $account['next_due_date'], $date, $source, $actorId]
        );
        $this->execute(
            'UPDATE student_fee_accounts SET next_due_date = ?, account_status = ? WHERE institute_id = ? AND id = ?',
            [$date, $outstanding === 0 ? 'SETTLED' : 'OPEN', $instituteId, $accountId]
        );
    }

    private function ledger(int $instituteId, int $accountId, string $type, string $source, int $sourceId, int $debit, int $credit, int $actorId): void
    {
        $this->execute(
            'INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)',
            [$instituteId, $accountId, $type, $source, $sourceId, Money::decimal($debit), Money::decimal($credit), $actorId]
        );
    }

    private function movement(int $instituteId, int $drawerId, string $type, string $source, int $sourceId, int $amount, int $actorId): void
    {
        $this->execute(
            'INSERT INTO cash_drawer_movements (institute_id, cash_drawer_session_id, movement_type, source_type, source_id, amount, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$instituteId, $drawerId, $type, $source, $sourceId, Money::decimal($amount), $actorId]
        );
    }

    private function authorize(string $action, int $instituteId, int $actorId): void
    {
        if ($instituteId <= 0 || $actorId <= 0 || !($this->authorizer)($action, $instituteId, $actorId)) {
            throw new DomainException('Access denied');
        }
    }

    private function validateDate(?string $date): void
    {
        if ($date !== null) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new DomainException('Invalid due date');
            }
        }
    }

    private function required(string ...$fields): void
    {
        foreach ($fields as $field) {
            if (trim($field) === '') {
                throw new DomainException('Required identifier missing');
            }
        }
    }

    /** @param list<mixed> $params */
    private function execute(string $sql, array $params): void
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
    }

    /** @param list<mixed> $params
     *  @return array<string,mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param list<mixed> $params
     *  @return array<string,mixed>
     */
    private function requiredRow(string $sql, array $params): array
    {
        return $this->one($sql, $params) ?? throw new DomainException('Referenced financial record not found');
    }

    /** @param list<mixed> $params
     *  @return list<array<string,mixed>>
     */
    private function all(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @template T
     *  @param Closure():T $work
     *  @return T
     */
    private function transaction(Closure $work): mixed
    {
        if ($this->db->inTransaction()) {
            throw new DomainException('Financial operation requires its own transaction boundary');
        }
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
