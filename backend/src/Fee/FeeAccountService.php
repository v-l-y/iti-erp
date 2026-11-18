<?php

declare(strict_types=1);

namespace ItiErp\Fee;

use Closure;
use DomainException;
use PDO;
use Throwable;

/**
 * No HTTP routes are registered. The callback must verify a real authenticated
 * Principal/Administrator and institute membership; deny by default.
 */
final class FeeAccountService
{
    /** @param Closure(string, int, int): bool $authorize */
    public function __construct(private readonly PDO $db, private readonly Closure $authorize)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function postInitialCharges(int $institute, int $actor, int $account, string $dueDate): void
    {
        $this->guard('fee.charges.post', $institute, $actor);
        $this->date($dueDate);
        $this->atomic(function () use ($institute, $actor, $account, $dueDate): void {
            $a = $this->lockAccount($institute, $account);
            if ($a['account_status'] !== 'OPEN') {
                throw new DomainException('Fee account not open');
            }
            if ($this->one('SELECT id FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ? LIMIT 1', [$institute, $account])) {
                throw new DomainException('Initial charges already posted');
            }
            $version = $this->requireRow('SELECT status FROM fee_structures WHERE institute_id = ? AND id = ? FOR UPDATE', [$institute, $a['fee_structure_id']]);
            if ($version['status'] !== 'ACTIVE') {
                throw new DomainException('Fee structure not active');
            }
            $items = $this->all('SELECT id, fee_head_id, amount FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ? ORDER BY id', [$institute, $a['fee_structure_id']]);
            $total = 0;
            foreach ($items as $item) {
                $paise = Money::paise((string) $item['amount']);
                if ($paise === 0) {
                    continue;
                }
                $this->run('INSERT INTO student_fee_charges (institute_id, student_fee_account_id, fee_head_id, source_structure_item_id, fee_structure_id, amount, charged_at, created_by) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)',
                    [$institute, $account, $item['fee_head_id'], $item['id'], $a['fee_structure_id'], Money::decimal($paise), $actor]);
                $chargeId = (int) $this->db->lastInsertId();
                $this->ledger($institute, $account, 'CHARGE', 'student_fee_charges', $chargeId, $paise, 0, $actor);
                $total += $paise;
            }
            if ($total <= 0) {
                throw new DomainException('Fee structure has no chargeable items');
            }
            $this->due($institute, $account, $actor, $dueDate, 'POLICY', 'Initial charges posted');
        });
    }

    public function approveAdjustment(int $institute, int $actor, int $adjustmentId, ?string $nextDueDate): void
    {
        $this->guard('fee.adjustment.approve', $institute, $actor);
        $this->atomic(function () use ($institute, $actor, $adjustmentId, $nextDueDate): void {
            $pre = $this->requireRow('SELECT student_fee_account_id FROM student_fee_charge_adjustments WHERE institute_id = ? AND id = ?', [$institute, $adjustmentId]);
            $account = (int) $pre['student_fee_account_id'];
            $a = $this->lockAccount($institute, $account);
            $entry = $this->requireRow('SELECT * FROM student_fee_charge_adjustments WHERE institute_id = ? AND id = ? FOR UPDATE', [$institute, $adjustmentId]);
            if ($entry['status'] !== 'PENDING' || (int) $entry['requested_by'] === $actor) {
                throw new DomainException('Independent approval required');
            }
            $amount = Money::positive((string) $entry['amount']);
            $this->run('UPDATE student_fee_charge_adjustments SET status = ?, approved_by = ?, approved_at = NOW() WHERE institute_id = ? AND id = ?', ['APPROVED', $actor, $institute, $adjustmentId]);
            $this->ledger($institute, $account, 'ADJUSTMENT', 'student_fee_charge_adjustments', $adjustmentId,
                $entry['adjustment_type'] === 'DEBIT' ? $amount : 0,
                $entry['adjustment_type'] === 'CREDIT' ? $amount : 0, $actor);
            $this->due($institute, $account, $actor, $nextDueDate ?? $a['next_due_date'], 'MANUAL', 'Approved charge adjustment');
        });
    }

    public function approveReversal(int $institute, int $actor, int $reversalId): void
    {
        $this->guard('fee.reversal.approve', $institute, $actor);
        $this->atomic(function () use ($institute, $actor, $reversalId): void {
            $pre = $this->requireRow('SELECT p.student_fee_account_id FROM fee_payment_reversals r JOIN fee_payments p ON p.id = r.original_payment_id AND p.institute_id = r.institute_id WHERE r.institute_id = ? AND r.id = ?', [$institute, $reversalId]);
            $this->lockAccount($institute, (int) $pre['student_fee_account_id']);
            $entry = $this->requireRow('SELECT * FROM fee_payment_reversals WHERE institute_id = ? AND id = ? FOR UPDATE', [$institute, $reversalId]);
            if ($entry['status'] !== 'PENDING' || (int) $entry['requested_by'] === $actor) {
                throw new DomainException('Independent reversal approval required');
            }
            $this->run('UPDATE fee_payment_reversals SET status = ?, approved_by = ? WHERE institute_id = ? AND id = ?', ['APPROVED', $actor, $institute, $reversalId]);
        });
    }

    public function changeDueDate(int $institute, int $actor, int $account, ?string $date, string $reason): void
    {
        $this->guard('fee.due.update', $institute, $actor);
        if (trim($reason) === '') {
            throw new DomainException('Due date change requires reason');
        }
        $this->atomic(function () use ($institute, $actor, $account, $date, $reason): void {
            $a = $this->lockAccount($institute, $account);
            if ($a['account_status'] === 'CLOSED') {
                throw new DomainException('Fee account closed');
            }
            $this->due($institute, $account, $actor, $date, 'MANUAL', $reason);
        });
    }

    private function due(int $institute, int $account, int $actor, ?string $date, string $source, string $reason): void
    {
        if ($date !== null) {
            $this->date($date);
        }
        $a = $this->lockAccount($institute, $account);
        $totals = $this->requireRow('SELECT COALESCE(SUM(debit_amount), 0) debits, COALESCE(SUM(credit_amount), 0) credits FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?', [$institute, $account]);
        $net = Money::paise((string) $totals['debits']) - Money::paise((string) $totals['credits']);
        if ($net <= 0) {
            $date = null;
        } elseif ($date === null) {
            throw new DomainException('Next due date required for outstanding fee');
        }
        $this->run('INSERT INTO fee_due_updates (institute_id, student_fee_account_id, previous_due_date, next_due_date, change_source, reason, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$institute, $account, $a['next_due_date'], $date, $source, $reason, $actor]);
        $this->run('UPDATE student_fee_accounts SET next_due_date = ?, account_status = ? WHERE institute_id = ? AND id = ?',
            [$date, $net === 0 ? 'SETTLED' : 'OPEN', $institute, $account]);
    }

    private function ledger(int $institute, int $account, string $kind, string $type, int $id, int $debit, int $credit, int $actor): void
    {
        $this->run('INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)',
            [$institute, $account, $kind, $type, $id, Money::decimal($debit), Money::decimal($credit), $actor]);
    }

    /** @return array<string,mixed> */
    private function lockAccount(int $institute, int $account): array
    {
        $row = $this->requireRow(
            'SELECT * FROM student_fee_accounts WHERE institute_id = ? AND id = ? FOR UPDATE',
            [$institute, $account]
        );
        if ($row['account_status'] === 'CLOSED') {
            throw new DomainException('Fee account closed');
        }
        return $row;
    }

    private function guard(string $action, int $institute, int $actor): void
    {
        if ($institute <= 0 || $actor <= 0 || !($this->authorize)($action, $institute, $actor)) {
            throw new DomainException('Access denied');
        }
    }

    private function date(string $value): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new DomainException('Invalid date');
        }
    }

    /** @param list<mixed> $params */
    private function run(string $sql, array $params): void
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
        $value = $stmt->fetch(PDO::FETCH_ASSOC);
        return $value === false ? null : $value;
    }

    /** @param list<mixed> $params
     *  @return array<string,mixed>
     */
    private function requireRow(string $sql, array $params): array
    {
        return $this->one($sql, $params) ?? throw new DomainException('Financial record not found');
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
     *  @param Closure():T $fn
     *  @return T
     */
    private function atomic(Closure $fn): mixed
    {
        if ($this->db->inTransaction()) {
            throw new DomainException('Financial transaction must own its transaction boundary');
        }
        $this->db->beginTransaction();
        try {
            $result = $fn();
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
