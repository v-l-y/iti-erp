<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/FeeConcessions.php';

/**
 * A fee posting rejected by a business rule. Callers map it to an API error; the shared posting
 * logic stays free of ApiResponse so single, bulk and retry paths behave identically.
 */
final class FeePostingException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}

/**
 * One posting implementation for single and bulk fee operations.
 *
 * Every entry point locks the student_fee_accounts row first, uses Money (integer paise) and issues
 * numbers through DocumentNumber, so a bulk payment cannot take a different path from the payment
 * screen. Callers own CSRF, permission checks and the HTTP response.
 */
final class FeePosting
{
    public function __construct(
        private readonly PDO $db,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * A new due date must lie between the trainee's start and five years after the fee account was opened.
     * The start is the admission date or the account opening date (India), whichever is earlier: a trainee
     * entered late has an account opened today but instalments that were due after the admission.
     * Keeping the recorded date is always allowed. Call with the account row locked.
     */
    /** @return array{openedAt: DateTimeImmutable, openedOn: string, admittedOn: string} */
    private static function accountOpenInfo(PDO $db, int $instituteId, int $accountId): array
    {
        $query = $db->prepare(
            'SELECT sfa.created_at, a.admitted_on
             FROM student_fee_accounts sfa
             JOIN enrollments e ON e.id = sfa.enrollment_id AND e.institute_id = sfa.institute_id
             JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
             WHERE sfa.id = ? AND sfa.institute_id = ?'
        );
        $query->execute([$accountId, $instituteId]);
        $row = $query->fetch();
        if (!$row) {
            throw new FeePostingException('FEE_ACCOUNT_NOT_FOUND', 'Fee account was not found.', 404);
        }
        $openedAt = (new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Asia/Kolkata'));
        return [
            'openedAt' => $openedAt,
            'openedOn' => $openedAt->format('Y-m-d'),
            'admittedOn' => (string) $row['admitted_on'],
        ];
    }

    public static function assertDueDateAllowed(PDO $db, int $instituteId, int $accountId, ?string $dueDate, ?string $recordedDueDate): void
    {
        if ($dueDate === null || $dueDate === $recordedDueDate) {
            return;
        }
        $info = self::accountOpenInfo($db, $instituteId, $accountId);
        $openedAt = $info['openedAt'];
        $openedOn = $info['openedOn'];
        $admittedOn = $info['admittedOn'];
        if ($dueDate < min($openedOn, $admittedOn)) {
            throw new FeePostingException('DUE_DATE_BEFORE_ACCOUNT_OPENED', $admittedOn < $openedOn
                ? 'The due date cannot be earlier than the admission date, ' . DateValue::display($admittedOn) . ' (fee account opened on ' . DateValue::display($openedOn) . ').'
                : 'The due date cannot be earlier than the fee account opening date, ' . DateValue::display($openedOn) . '.', 422);
        }
        $latest = $openedAt->modify('+5 years')->format('Y-m-d');
        if ($dueDate > $latest) {
            throw new FeePostingException('DUE_DATE_TOO_LATE', "The due date cannot be later than " . DateValue::display($latest) . ", five years after the fee account was opened.", 422);
        }
    }

    /**
     * The due date after a posting that leaves $balance (paise). $requested is the date given with it, $recorded the account's.
     * Once everything due now is paid, only the fee of a course year that has not started is left, so an earlier date moves
     * to the day that year starts; otherwise that fee would be overdue on its first day. A reversal or a debit that makes
     * a fee due again takes that move back.
     */
    public static function dueDateAfter(PDO $db, int $instituteId, int $accountId, int $balance, ?string $requested, ?string $recorded): ?string
    {
        if ($balance <= 0) return null;
        $date = $requested ?? $recorded;
        $start = FeeReminders::nextYearStart($db, $instituteId, $accountId);
        if ($start === null) return $date;
        if ($balance <= Money::parseCents(FeeReminders::laterYearFee($db, $instituteId, $accountId))) {
            return $date === null || $date < $start ? $start : $date;
        }
        if ($requested === null && $recorded === $start) {
            $moved = $db->prepare('SELECT previous_due_date, next_due_date FROM fee_due_updates WHERE institute_id = ? AND student_fee_account_id = ? ORDER BY id DESC LIMIT 1');
            $moved->execute([$instituteId, $accountId]);
            $last = $moved->fetch();
            // Without an earlier date the fee is due from today.
            if ($last && $last['next_due_date'] === $start) return $last['previous_due_date'] ?? DateValue::todayIst();
        }
        return $date;
    }

    /** A back-dated payment cannot be earlier than the admission or the fee account opening, whichever is earlier. */
    public static function assertPaymentDateAllowed(PDO $db, int $instituteId, int $accountId, string $paymentDate): void
    {
        $info = self::accountOpenInfo($db, $instituteId, $accountId);
        if ($paymentDate < min($info['openedOn'], $info['admittedOn'])) {
            throw new FeePostingException('PAYMENT_DATE_BEFORE_ACCOUNT_OPENED', $info['admittedOn'] < $info['openedOn']
                ? 'The payment date cannot be earlier than the admission date, ' . DateValue::display($info['admittedOn']) . ' (fee account opened on ' . DateValue::display($info['openedOn']) . ').'
                : 'The payment date cannot be earlier than the fee account opening date, ' . DateValue::display($info['openedOn']) . '.', 422);
        }
    }

    /**
     * Posts one payment and its receipt. The payment key is fixed by the caller (the UI request key,
     * or bulk-{operation id}-{item id}); retrying the same key and request replays the original result.
     *
     * @return array{id:int,payment_number:string,receipt_number:string,receipt_book_number:?string,balance:string,replayed?:bool}
     */
    public function postPayment(
        int $instituteId,
        int $accountId,
        int $actorId,
        array $body,
        bool $canChangeDueDate,
        bool $allowAutoAllocate = false,
    ): array {
        $idempotency = trim((string) ($body['idempotency_key'] ?? ''));
        $amount = Money::parseCents($body['amount'] ?? null);
        $method = $body['payment_method'] ?? '';
        $reference = isset($body['reference_number']) ? trim((string) $body['reference_number']) : null;
        if ($reference === '') {
            $reference = null;
        }
        $dueDate = $body['next_due_date'] ?? null;
        if ($dueDate === '') {
            $dueDate = null;
        }
        $reason = isset($body['due_reason']) ? trim((string) $body['due_reason']) : null;
        if ($reason === '') {
            $reason = null;
        }
        // Optional payment date (IST calendar date). Empty means today in India.
        $paymentDateInput = $body['payment_date'] ?? null;
        if ($paymentDateInput === '') {
            $paymentDateInput = null;
        }
        $rawAllocations = $body['allocations'] ?? [];

        if ($idempotency === '' || strlen($idempotency) > 100
            || $amount === false || $amount < 1
            || !in_array($method, ['CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER'], true)
            || ($reference !== null && Text::length($reference) > 100)
            || ($dueDate !== null && !DateValue::isValid($dueDate))
            || ($reason !== null && Text::length($reason) > 500)
            || ($paymentDateInput !== null && !DateValue::isValid($paymentDateInput))
            || !is_array($rawAllocations)) {
            throw new FeePostingException('VALIDATION_FAILED', 'Payment details are invalid.', 422);
        }

        $nowIst = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
        $paymentDate = $paymentDateInput ?? $nowIst->format('Y-m-d');
        if ($paymentDate > $nowIst->format('Y-m-d')) {
            throw new FeePostingException('PAYMENT_DATE_IN_FUTURE', 'The payment date cannot be in the future.', 422);
        }

        if ($reference === null && in_array($method, ['UPI','BANK_TRANSFER','CARD','CHEQUE'], true)) {
            throw new FeePostingException('PAYMENT_REFERENCE_REQUIRED', 'Enter the transaction or cheque number for this payment method.', 422);
        }

        // Empty allocation rows from the bulk form mean "split oldest charge first on the server".
        $allocations = [];
        foreach ($rawAllocations as $allocation) {
            if (!is_array($allocation)) {
                throw new FeePostingException('VALIDATION_FAILED', 'Payment allocation is invalid.', 422);
            }
            $chargeId = filter_var($allocation['charge_id'] ?? null, FILTER_VALIDATE_INT);
            $chargeAmount = Money::parseCents($allocation['amount'] ?? null);
            $blank = !$chargeId && ($allocation['amount'] ?? '') === '';
            if ($blank) {
                continue;
            }
            if (!$chargeId || $chargeAmount === false || $chargeAmount < 1) {
                throw new FeePostingException('VALIDATION_FAILED', 'Payment allocation is invalid or duplicated.', 422);
            }
            if (isset($allocations[$chargeId])) {
                throw new FeePostingException('VALIDATION_FAILED', 'Payment allocation is invalid or duplicated.', 422);
            }
            $allocations[$chargeId] = $chargeAmount;
        }
        if ($allocations !== []) {
            ksort($allocations, SORT_NUMERIC);
        }
        if ($allocations === [] && !$allowAutoAllocate) {
            throw new FeePostingException('VALIDATION_FAILED', 'Payment details are invalid.', 422);
        }

        $receiptBookNumber = trim((string) ($body['receipt_book_number'] ?? ''));
        if ($receiptBookNumber === '') {
            $receiptBookNumber = null;
        } elseif (Text::length($receiptBookNumber) > 60) {
            throw new FeePostingException('VALIDATION_FAILED', 'Receipt book number must be 60 characters or fewer.', 422);
        }
        $fingerprint = hash('sha256', json_encode([
            'account_id' => $accountId,
            'amount_cents' => $amount,
            'payment_method' => $method,
            'reference_number' => $reference,
            'payment_date' => $paymentDateInput,
            'next_due_date' => $dueDate,
            'due_reason' => $reason,
            'receipt_book_number' => $receiptBookNumber,
            'allocations' => $allocations,
        ], JSON_THROW_ON_ERROR));

        $pdo = $this->db;
        $resolveRetry = function () use ($pdo, $instituteId, $idempotency, $fingerprint, $accountId): ?array {
            $stmt = $pdo->prepare(
                'SELECT p.id, p.payment_number, p.student_fee_account_id, p.request_fingerprint, p.posting_balance,
                        r.receipt_number, r.receipt_book_number
                 FROM fee_payments p
                 LEFT JOIN fee_receipts r ON r.payment_id = p.id AND r.institute_id = p.institute_id
                 WHERE p.institute_id = ? AND p.idempotency_key = ? LIMIT 1'
            );
            $stmt->execute([$instituteId, $idempotency]);
            $existing = $stmt->fetch();
            if (!$existing) {
                return null;
            }
            if ((int) $existing['student_fee_account_id'] !== $accountId
                || !is_string($existing['request_fingerprint'])
                || !hash_equals($existing['request_fingerprint'], $fingerprint)) {
                throw new FeePostingException('IDEMPOTENCY_CONFLICT', 'Idempotency key was already used for a different payment request.', 409);
            }
            if ($existing['posting_balance'] === null || $existing['receipt_number'] === null) {
                throw new FeePostingException('IDEMPOTENCY_LEGACY_CONFLICT', 'The original payment result cannot be safely replayed.', 409);
            }
            return [
                'id' => (int) $existing['id'],
                'payment_number' => $existing['payment_number'],
                'receipt_number' => $existing['receipt_number'],
                'receipt_book_number' => $existing['receipt_book_number'],
                'balance' => Money::formatCents(max(0, Money::parseSignedCents((string) $existing['posting_balance']))),
                'replayed' => true,
            ];
        };

        $pdo->beginTransaction();
        try {
            $account = $pdo->prepare('SELECT id, account_status, next_due_date FROM student_fee_accounts WHERE id = ? AND institute_id = ? FOR UPDATE');
            $account->execute([$accountId, $instituteId]);
            $accountRow = $account->fetch();
            $retry = $resolveRetry();
            if ($retry !== null) {
                $pdo->rollBack();
                return $retry;
            }
            if (!$accountRow || $accountRow['account_status'] !== 'OPEN') {
                throw new FeePostingException('FEE_ACCOUNT_CLOSED', 'Fee account is unavailable or closed.', 409);
            }

            self::assertDueDateAllowed($pdo, $instituteId, $accountId, $dueDate, $accountRow['next_due_date']);
            if ($paymentDateInput !== null) {
                self::assertPaymentDateAllowed($pdo, $instituteId, $accountId, $paymentDate);
            }

            $drawerId = null;
            if ($method === 'CASH') {
                $drawer = $pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id = ? AND opened_by = ? AND status = 'OPEN' FOR UPDATE");
                $drawer->execute([$instituteId, $actorId]);
                $drawerId = $drawer->fetchColumn();
                if (!$drawerId) {
                    throw new FeePostingException('CASH_DRAWER_REQUIRED', 'Open a cash drawer before accepting cash.', 409);
                }
            }

            // Build the oldest-first split only when the caller did not supply allocations (bulk payment).
            if ($allocations === [] && $allowAutoAllocate) {
                $charges = $pdo->prepare(
                    "SELECT c.id, c.amount,
                        COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p
                            ON p.id = pa.fee_payment_id AND p.institute_id = pa.institute_id AND p.status = 'POSTED'
                            WHERE pa.institute_id = c.institute_id AND pa.student_fee_charge_id = c.id), 0) AS paid,
                        COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w
                            ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = 'APPROVED'
                            WHERE wa.institute_id = c.institute_id AND wa.student_fee_charge_id = c.id), 0) AS waived,
                        COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type = 'DEBIT' THEN ad.amount ELSE -ad.amount END)
                            FROM student_fee_charge_adjustments ad
                            WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id
                              AND ad.status = 'APPROVED'), 0) AS adjusted,
                        COALESCE((SELECT SUM(ra.allocated_amount) FROM fee_refund_allocations ra JOIN fee_refunds rf
                            ON rf.id = ra.fee_refund_id AND rf.institute_id = ra.institute_id AND rf.status = 'PAID'
                            WHERE ra.institute_id = c.institute_id AND ra.student_fee_charge_id = c.id), 0) AS refunded
                     FROM student_fee_charges c
                     WHERE c.institute_id = ? AND c.student_fee_account_id = ?
                     ORDER BY c.charged_at, c.id FOR UPDATE"
                );
                $charges->execute([$instituteId, $accountId]);
                $remaining = $amount;
                foreach ($charges->fetchAll() as $charge) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $outstanding = Money::parseCents((string) $charge['amount'])
                        - Money::parseCents((string) $charge['paid'])
                        - Money::parseCents((string) $charge['waived']) + Money::parseSignedCents((string) $charge['adjusted'])
                        + Money::parseCents((string) $charge['refunded']);
                    if ($outstanding <= 0) {
                        continue;
                    }
                    $take = min($remaining, $outstanding);
                    $allocations[(int) $charge['id']] = $take;
                    $remaining -= $take;
                }
                if ($remaining > 0) {
                    throw new FeePostingException('PAYMENT_VALIDATION_FAILED', 'Payment exceeds the unpaid charge balance.', 422);
                }
            }

            $normalized = [];
            $sum = 0;
            // Prepared once: the same locked charge read runs for every allocated fee head.
            $chargeQuery = $pdo->prepare(
                "SELECT c.amount, c.fee_head_id, c.fee_structure_id,
                    COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p
                        ON p.id = pa.fee_payment_id AND p.institute_id = pa.institute_id AND p.status = 'POSTED'
                        WHERE pa.institute_id = c.institute_id AND pa.student_fee_charge_id = c.id), 0) AS paid,
                    COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w
                        ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = 'APPROVED'
                        WHERE wa.institute_id = c.institute_id AND wa.student_fee_charge_id = c.id), 0) AS waived,
                    COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type = 'DEBIT' THEN ad.amount ELSE -ad.amount END)
                        FROM student_fee_charge_adjustments ad
                        WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id
                          AND ad.status = 'APPROVED'), 0) AS adjusted,
                    COALESCE((SELECT SUM(ra.allocated_amount) FROM fee_refund_allocations ra JOIN fee_refunds rf
                        ON rf.id = ra.fee_refund_id AND rf.institute_id = ra.institute_id AND rf.status = 'PAID'
                        WHERE ra.institute_id = c.institute_id AND ra.student_fee_charge_id = c.id), 0) AS refunded
                 FROM student_fee_charges c
                 WHERE c.id = ? AND c.institute_id = ? AND c.student_fee_account_id = ? FOR UPDATE"
            );
            foreach ($allocations as $chargeId => $cents) {
                $chargeQuery->execute([(int) $chargeId, $instituteId, $accountId]);
                $charge = $chargeQuery->fetch();
                if (!$charge) {
                    throw new FeePostingException('PAYMENT_VALIDATION_FAILED', 'Allocation charge does not belong to this account.', 422);
                }
                $outstanding = Money::parseCents((string) $charge['amount'])
                    - Money::parseCents((string) $charge['paid'])
                    - Money::parseCents((string) $charge['waived']) + Money::parseSignedCents((string) $charge['adjusted'])
                    + Money::parseCents((string) $charge['refunded']);
                if ($cents > $outstanding) {
                    throw new FeePostingException('PAYMENT_VALIDATION_FAILED', 'Allocation exceeds the unpaid charge balance.', 422);
                }
                $normalized[$chargeId] = [$cents, $charge];
                $sum += $cents;
            }
            if ($sum !== $amount) {
                throw new FeePostingException('PAYMENT_VALIDATION_FAILED', 'Payment allocations must equal the payment amount.', 422);
            }
            $owed = $pdo->prepare('SELECT COALESCE(SUM(debit_amount - credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?');
            $owed->execute([$instituteId, $accountId]);
            $owedCents = Money::parseSignedCents((string) $owed->fetchColumn());
            if ($amount > $owedCents) {
                throw new FeePostingException('PAYMENT_VALIDATION_FAILED', 'Payment exceeds the account total outstanding of ' . Money::formatCents(max(0, $owedCents)) . '.', 422);
            }

            $number = DocumentNumber::next($pdo, $instituteId, 'PAY');
            // One transaction reference settles one payment. The institute lock above serialises payments, and the
            // locking read sees the latest committed rows. A reversed payment frees its reference.
            if ($method !== 'CASH' && $reference !== null) {
                $duplicate = $pdo->prepare(
                    "SELECT r.receipt_number FROM fee_payments p
                     JOIN fee_receipts r ON r.payment_id = p.id AND r.institute_id = p.institute_id
                     WHERE p.institute_id = ? AND p.status = 'POSTED' AND p.payment_method = ? AND p.reference_number = ? LIMIT 1 FOR UPDATE"
                );
                $duplicate->execute([$instituteId, $method, $reference]);
                $usedOn = $duplicate->fetchColumn();
                if ($usedOn !== false) {
                    throw new FeePostingException('DUPLICATE_PAYMENT_REFERENCE', "This reference is already recorded on receipt {$usedOn}.", 409);
                }
            }
            $receiptNumber = DocumentNumber::nextReceipt($pdo, $instituteId, $paymentDate);
            // Chosen date keeps the current India time of day, then converts to the UTC storage timestamp.
            $paymentAtIst = $paymentDateInput === null
                ? $nowIst
                : $nowIst->setDate((int) substr($paymentDate, 0, 4), (int) substr($paymentDate, 5, 2), (int) substr($paymentDate, 8, 2));
            $paymentTimestampUtc = $paymentAtIst->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $insert = $pdo->prepare(
                "INSERT INTO fee_payments (institute_id, student_fee_account_id, payment_number, idempotency_key, request_fingerprint, amount, payment_method, reference_number, payment_date, status, collected_by, cash_drawer_session_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'POSTED', ?, ?)"
            );
            $insert->execute([$instituteId, $accountId, $number, $idempotency, $fingerprint, Money::formatCents($amount), $method, $reference, $paymentTimestampUtc, $actorId, $drawerId]);
            $paymentId = (int) $pdo->lastInsertId();
            $alloc = $pdo->prepare('INSERT INTO fee_payment_allocations (institute_id, fee_payment_id, student_fee_charge_id, student_fee_account_id, allocated_amount) VALUES (?, ?, ?, ?, ?)');
            // The ledger entry and receipt snapshot use the same date as the payment, so a back-dated payment
            // appears on its chosen date in account history, the ledger register and the receipt register.
            $ledger = $pdo->prepare(
                "INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                 VALUES (?, ?, 'PAYMENT', 'PAYMENT', ?, 0, ?, ?, ?)"
            );
            foreach ($normalized as $chargeId => [$cents, $charge]) {
                $alloc->execute([$instituteId, $paymentId, $chargeId, $accountId, Money::formatCents($cents)]);
            }
            $ledger->execute([$instituteId, $accountId, $paymentId, Money::formatCents($amount), $paymentTimestampUtc, $actorId]);

            $receipt = $pdo->prepare(
                "INSERT INTO fee_receipts (institute_id, payment_id, student_fee_account_id, receipt_number, receipt_book_number, received_amount, payment_method, payment_reference, issued_at, issued_by, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ISSUED')"
            );
            $receipt->execute([$instituteId, $paymentId, $accountId, $receiptNumber, $receiptBookNumber, Money::formatCents($amount), $method, $reference, $paymentTimestampUtc, $actorId]);

            if ($drawerId) {
                $movement = $pdo->prepare(
                    "INSERT INTO cash_drawer_movements (institute_id, cash_drawer_session_id, movement_type, source_type, source_id, amount, created_by)
                     VALUES (?, ?, 'PAYMENT_IN', 'PAYMENT', ?, ?, ?)"
                );
                $movement->execute([$instituteId, $drawerId, $paymentId, Money::formatCents($amount), $actorId]);
            }

            $balanceQuery = $pdo->prepare('SELECT COALESCE(SUM(debit_amount - credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?');
            $balanceQuery->execute([$instituteId, $accountId]);
            $balance = Money::parseSignedCents((string) $balanceQuery->fetchColumn());
            $oldDue = $accountRow['next_due_date'];
            // A part payment keeps the current due date unless one is given. Moving an existing due date is the
            // Principal's standalone due-date change (fees.sensitive), so a payment cannot be used to postpone it.
            if ($balance > 0 && $oldDue !== null && $dueDate !== null && $dueDate !== $oldDue && !$canChangeDueDate) {
                throw new FeePostingException('DUE_DATE_CHANGE_FORBIDDEN', 'Only the Principal can change the due date. Leave it as ' . DateValue::display($oldDue) . ' to record this payment.', 403);
            }
            $nextDue = self::dueDateAfter($pdo, $instituteId, $accountId, $balance, $dueDate, $oldDue);
            if ($balance > 0 && $nextDue === null) {
                throw new FeePostingException('NEXT_DUE_DATE_REQUIRED', 'Set the next due date for the remaining balance.', 422);
            }
            if ($oldDue !== $nextDue) {
                $pdo->prepare('UPDATE student_fee_accounts SET next_due_date = ? WHERE id = ? AND institute_id = ?')->execute([$nextDue, $accountId, $instituteId]);
                $source = $balance <= 0 ? 'SETTLEMENT' : 'PAYMENT';
                $updateDue = $pdo->prepare('INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $updateDue->execute([$instituteId, $accountId, $paymentId, $oldDue, $nextDue, $source, $reason, $actorId]);
            }
            $pdo->prepare('UPDATE fee_payments SET posting_balance = ? WHERE id = ? AND institute_id = ?')
                ->execute([Money::formatCents($balance), $paymentId, $instituteId]);
            // Audited inside the transaction: a payment never exists without its audit entry.
            $this->auditLogger->record($actorId, null, $instituteId, 'FEE_PAYMENT_POSTED', 'SUCCESS', 'fee_payment', $paymentId);
            $pdo->commit();
        } catch (FeePostingException $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $error->getCode() === '23000') {
                // A same-key request on another account may race past its account lock.
                // The unique key resolves that race; read the winner after rolling back.
                $retry = $resolveRetry();
                if ($retry !== null) {
                    return $retry;
                }
                throw new FeePostingException('PAYMENT_CONFLICT', 'Payment or receipt number already exists.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        return [
            'id' => $paymentId,
            'payment_number' => $number,
            'receipt_number' => $receiptNumber,
            'receipt_book_number' => $receiptBookNumber,
            'balance' => Money::formatCents(max(0, $balance)),
        ];
    }

    /**
     * The charges a waiver covers, each with its amount after approved adjustments: [charge_id => paise]. A session's
     * structure posts each line once per course year, first year first; a whole-course structure has no separate years.
     */
    private static function chargesInScope(PDO $pdo, int $instituteId, int $accountId, string $scope, ?int $courseYear): array
    {
        $query = $pdo->prepare(
            "SELECT c.id, c.amount, c.source_structure_item_id, h.charge_basis, s.session_year,
                COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type = 'DEBIT' THEN ad.amount ELSE -ad.amount END) FROM student_fee_charge_adjustments ad
                    WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id AND ad.status = 'APPROVED'), 0) AS adjusted
             FROM student_fee_charges c JOIN fee_heads h ON h.id = c.fee_head_id AND h.institute_id = c.institute_id
             JOIN fee_structures s ON s.id = c.fee_structure_id AND s.institute_id = c.institute_id
             WHERE c.institute_id = ? AND c.student_fee_account_id = ? ORDER BY c.id"
        );
        $query->execute([$instituteId, $accountId]);
        $covered = $times = [];
        foreach ($query->fetchAll() as $charge) {
            if ($courseYear !== null && $charge['session_year'] === null) {
                throw new FeePostingException('WAIVER_VALIDATION_FAILED', 'This account has one fee for the whole course, so the waiver cannot be for one year.');
            }
            $year = $times[$charge['source_structure_item_id'] ?? "c{$charge['id']}"] = ($times[$charge['source_structure_item_id'] ?? "c{$charge['id']}"] ?? 0) + 1;
            if (($scope === 'TRAINING' && $charge['charge_basis'] !== 'TRAINING') || ($courseYear !== null && $year !== $courseYear)) continue;
            $covered[(int) $charge['id']] = max(0, Money::parseCents((string) $charge['amount']) + Money::parseSignedCents((string) $charge['adjusted']));
        }
        if ($covered === []) {
            throw new FeePostingException('WAIVER_VALIDATION_FAILED', $scope === 'TRAINING' && $courseYear === null
                ? 'This account has no separate training fee. Choose the whole fee.' : 'This account has no such fee in that year.');
        }
        return $covered;
    }

    /** @return array{percent: string, charge_scope: string, course_year: ?int, fee_concession_id: int} */
    public static function concessionTerms(array $concession): array
    {
        return [
            'percent' => (string) $concession['percent'],
            'charge_scope' => (string) $concession['charge_scope'],
            'course_year' => $concession['course_year'] === null ? null : (int) $concession['course_year'],
            'fee_concession_id' => (int) $concession['id'],
        ];
    }

    /** The paise a percent comes to on the fee it covers, to the nearest rupee. */
    public static function percentAmount(PDO $pdo, int $instituteId, int $accountId, array $terms): int
    {
        $base = array_sum(self::chargesInScope($pdo, $instituteId, $accountId, $terms['charge_scope'], $terms['course_year']));
        // The percent has two decimals, so parseCents gives hundredths of a percent.
        $amount = min($base, intdiv($base * (int) Money::parseCents($terms['percent']) + 500000, 1000000) * 100);
        if ($amount < 1) throw new FeePostingException('WAIVER_VALIDATION_FAILED', 'This percent comes to less than one rupee.');
        return $amount;
    }

    /**
     * A waiver covers the whole fee, or only the training fee and/or one course year: it is split over every charge it
     * covers that still has an unpaid amount, in proportion to that unpaid amount. Leftover paise go
     * one by one to the oldest charges. $pending are the waivers still waiting (amount, charge_scope,
     * course_year). With $nextYear, what does not fit in the course year goes to the other one. Returns [charge_id => cents]. Call inside a transaction after
     * locking the account row; the charge rows are locked here.
     */
    public static function waiverSplit(PDO $pdo, int $instituteId, int $accountId, int $amount, array $pending = [], string $scope = 'ALL', ?int $courseYear = null, bool $nextYear = false): array
    {
        $charges = $pdo->prepare(
            "SELECT c.id, c.amount,
                COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p
                    ON p.id = pa.fee_payment_id AND p.institute_id = pa.institute_id AND p.status = 'POSTED'
                    WHERE pa.institute_id = c.institute_id AND pa.student_fee_charge_id = c.id), 0) AS paid,
                COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w
                    ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = 'APPROVED'
                    WHERE wa.institute_id = c.institute_id AND wa.student_fee_charge_id = c.id), 0) AS waived,
                COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type = 'DEBIT' THEN ad.amount ELSE -ad.amount END)
                    FROM student_fee_charge_adjustments ad
                    WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id
                      AND ad.status = 'APPROVED'), 0) AS adjusted,
                COALESCE((SELECT SUM(ra.allocated_amount) FROM fee_refund_allocations ra JOIN fee_refunds rf
                    ON rf.id = ra.fee_refund_id AND rf.institute_id = ra.institute_id AND rf.status = 'PAID'
                    WHERE ra.institute_id = c.institute_id AND ra.student_fee_charge_id = c.id), 0) AS refunded
             FROM student_fee_charges c
             WHERE c.institute_id = ? AND c.student_fee_account_id = ?
             ORDER BY c.charged_at, c.id FOR UPDATE"
        );
        $charges->execute([$instituteId, $accountId]);
        $unpaid = [];
        foreach ($charges->fetchAll() as $charge) {
            $left = Money::parseCents((string) $charge['amount'])
                - Money::parseCents((string) $charge['paid'])
                - Money::parseCents((string) $charge['waived'])
                + Money::parseSignedCents((string) $charge['adjusted'])
                + Money::parseCents((string) $charge['refunded']);
            if ($left > 0) {
                $unpaid[(int) $charge['id']] = $left;
            }
        }
        $reserved = array_sum(array_map(static fn(array $waiver): int => (int) Money::parseCents((string) $waiver['amount']), $pending));
        $total = array_sum($unpaid);
        // A credit on one head (for example after a credit adjustment) lowers what the trainee really owes.
        // The waiver is also capped at the account's ledger balance, so it never turns into refundable credit.
        $balance = $pdo->prepare('SELECT COALESCE(SUM(debit_amount - credit_amount), 0) FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?');
        $balance->execute([$instituteId, $accountId]);
        $limit = min($total, max(0, Money::parseSignedCents((string) $balance->fetchColumn())));
        if ($amount < 1 || $amount > $limit - $reserved) {
            throw new FeePostingException(
                'WAIVER_VALIDATION_FAILED',
                $reserved > 0
                    ? 'Waiver amount cannot be more than the unpaid fee of the account (' . Money::display($limit)
                        . ') less the waivers already waiting for approval (' . Money::display($reserved) . ').'
                    : 'Waiver amount cannot be more than the unpaid fee of the account (' . Money::display($limit) . ').',
                422
            );
        }
        // Waivers already waiting take their part first, so two requests cannot count on the same unpaid fee.
        foreach ($pending as $waiver) {
            $waiting = self::waiverShares($pdo, $instituteId, $accountId, Money::parseCents((string) $waiver['amount']), $unpaid,
                $waiver['charge_scope'], $waiver['course_year'] === null ? null : (int) $waiver['course_year'], true);
            foreach ($waiting as [$part, $charges]) {
                foreach (self::shareOut($part, $charges) as $chargeId => $cents) $unpaid[$chargeId] -= $cents;
            }
            $unpaid = array_filter($unpaid);
        }
        $shares = self::waiverShares($pdo, $instituteId, $accountId, $amount, $unpaid, $scope, $courseYear, $nextYear);
        $free = array_sum(array_column($shares, 0));
        if ($free < $amount) {
            throw new FeePostingException('WAIVER_VALIDATION_FAILED', 'Waiver amount cannot be more than ' . Money::display($free) . ', what is still unpaid on the fee it covers'
                . ($reserved > 0 ? ' after the waivers already waiting for approval.' : '.'));
        }
        $split = [];
        foreach ($shares as [$part, $charges]) $split += self::shareOut($part, $charges);
        return $split;
    }

    /**
     * Shares an amount over charges in proportion to what is unpaid on each; what is left over goes one by one to the oldest.
     * Whole rupees are shared as whole rupees, so half of an odd amount does not leave 50 paise on each year.
     * @param array<int, int> $unpaid
     * @return array<int, int>
     */
    private static function shareOut(int $amount, array $unpaid): array
    {
        if ($amount % 100 === 0 && array_filter($unpaid, static fn(int $cents): bool => $cents % 100 !== 0) === []) {
            $rupees = static fn(int $cents): int => intdiv($cents, 100);
            return array_map(static fn(int $share): int => $share * 100, self::shareUnits($rupees($amount), array_map($rupees, $unpaid)));
        }
        return self::shareUnits($amount, $unpaid);
    }

    /** @param array<int, int> $unpaid @return array<int, int> */
    private static function shareUnits(int $amount, array $unpaid): array
    {
        $total = array_sum($unpaid);
        $split = [];
        $given = 0;
        foreach ($unpaid as $chargeId => $left) {
            $split[$chargeId] = self::proportionalShare($amount, $left, $total);
            $given += $split[$chargeId];
        }
        foreach ($unpaid as $chargeId => $left) {
            if ($given >= $amount) break;
            if ($split[$chargeId] < $left) {
                $split[$chargeId]++;
                $given++;
            }
        }
        return array_filter($split, static fn(int $cents): bool => $cents > 0);
    }

    /**
     * The charges that take a waiver, as [[paise, unpaid charges], ...]. What does not fit in its course year (paid
     * before the Principal decided) goes to the same fee of the other year, so the trainee does not lose it.
     */
    private static function waiverShares(PDO $pdo, int $instituteId, int $accountId, int $amount, array $unpaid, string $scope, ?int $courseYear, bool $nextYear): array
    {
        $covered = array_intersect_key($unpaid, self::chargesInScope($pdo, $instituteId, $accountId, $scope, $courseYear));
        $first = min($amount, array_sum($covered));
        $shares = $first > 0 ? [[$first, $covered]] : [];
        if ($amount > $first && $nextYear && $courseYear !== null) {
            $other = array_diff_key(array_intersect_key($unpaid, self::chargesInScope($pdo, $instituteId, $accountId, $scope, null)), $covered);
            if ($more = min($amount - $first, array_sum($other))) $shares[] = [$more, $other];
        }
        return $shares;
    }

    /**
     * floor($amount * $weight / $total) for nonnegative, schema-sized money integers, without the
     * intermediate product overflowing 64-bit PHP. The per-charge multiplication at the end of a
     * DECIMAL(12,2) column would exceed PHP_INT_MAX, so the division is done as a binary long division:
     * after each bit of $amount the remainder stays below $total, so the double and the bit*weight
     * term remain small. $amount <= $total for a proportional waiver split.
     */
    private static function proportionalShare(int $amount, int $weight, int $total): int
    {
        if ($amount <= 0 || $weight <= 0 || $total <= 0) return 0;
        if ($amount === $total) return $weight;
        $quotient = 0;
        $remainder = 0;
        foreach (str_split(decbin($amount)) as $bit) {
            $quotient *= 2;
            $remainder = $remainder * 2 + ((int) $bit) * $weight;
            if ($remainder >= $total) {
                $quotient += intdiv($remainder, $total);
                $remainder %= $total;
            }
        }
        return $quotient;
    }

    /** A batch request keeps its row marker at the end of the stored reason, so a retry finds it. Screens show only the reason. */
    public const BULK_NOTE = "\n\nBulk request [";

    /** SQL for the reason as staff wrote it. $column is a fixed column name, never request input. */
    public static function reasonColumn(string $column): string
    {
        return "SUBSTRING_INDEX({$column}, '" . self::BULK_NOTE . "', 1)";
    }

    /** Creates a pending waiver request by amount, percent or concession; approval stays in the workflow API. $input: percent, charge_scope, course_year, fee_concession_id. */
    public function requestWaiver(int $instituteId, int $actorId, int $accountId, mixed $amountInput, string $reason, array $input = []): array
    {
        $this->db->beginTransaction();
        try {
            $result = $this->createWaiver($instituteId, $actorId, $accountId, $amountInput, $reason, $input);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        return $result;
    }

    /** The same inside the caller's transaction, for a batch that is checked as a whole and then rolled back. */
    public function createWaiver(int $instituteId, int $actorId, int $accountId, mixed $amountInput, string $reason, array $input = []): array
    {
        $invalid = static fn(string $message) => new FeePostingException('VALIDATION_FAILED', $message, 422);
        $given = static fn(string $key): bool => ($input[$key] ?? null) !== null && $input[$key] !== '';
        $hasAmount = $amountInput !== null && $amountInput !== '';
        if ((int) $hasAmount + (int) $given('percent') + (int) $given('fee_concession_id') !== 1) {
            throw $invalid('Give one of: a concession, an amount or a percent.');
        }
        if (!$accountId || trim($reason) === '' || Text::length($reason) > Text::MAX_REASON) throw $invalid('Waiver request is invalid.');
        $amount = $hasAmount ? Money::parseCents($amountInput) : null;
        if ($hasAmount && ($amount === false || $amount < 1)) throw $invalid('Waiver request is invalid.');
        $terms = [
            'percent' => $given('percent') ? self::percentInput($input['percent']) : null,
            'charge_scope' => $given('charge_scope') ? $input['charge_scope'] : 'ALL',
            'course_year' => $given('course_year') ? filter_var($input['course_year'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2]]) : null,
            'fee_concession_id' => null,
        ];
        if (!in_array($terms['charge_scope'], FeeConcessions::SCOPES, true)) throw $invalid('Choose the whole fee or the training fee.');
        if ($terms['course_year'] === false) throw $invalid('Choose the whole course, the first year or the second year.');
        $pdo = $this->db;
        $account = $pdo->prepare("SELECT id FROM student_fee_accounts WHERE id = ? AND institute_id = ? AND account_status = 'OPEN' FOR UPDATE");
        $account->execute([$accountId, $instituteId]);
        if (!$account->fetchColumn()) {
            throw new FeePostingException('FEE_ACCOUNT_UNAVAILABLE', 'Only an open fee account can request a waiver.', 409);
        }
        if ($given('fee_concession_id')) {
            $query = $pdo->prepare("SELECT * FROM fee_concessions WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'");
            $query->execute([(int) filter_var($input['fee_concession_id'], FILTER_VALIDATE_INT), $instituteId]);
            $concession = $query->fetch();
            if (!$concession) throw $invalid('Choose an active concession of this institute.');
            if (!in_array($concession['applies_to'], FeeConcessions::groupsOf($pdo, $instituteId, $accountId), true)) {
                throw new FeePostingException('CONCESSION_NOT_FOR_TRAINEE', 'By the admission record, this trainee is not in the group of this concession.', 422);
            }
            $used = $pdo->prepare("SELECT waiver_number FROM fee_waivers WHERE institute_id = ? AND student_fee_account_id = ? AND fee_concession_id = ? AND status IN ('PENDING', 'APPROVED') LIMIT 1");
            $used->execute([$instituteId, $accountId, $concession['id']]);
            if ($number = $used->fetchColumn()) {
                throw new FeePostingException('CONCESSION_ALREADY_GIVEN', "This trainee already has this concession (waiver {$number}).", 409);
            }
            $terms = self::concessionTerms($concession);
        }
        $amount ??= self::percentAmount($pdo, $instituteId, $accountId, $terms);
        return self::insertWaiver($pdo, $instituteId, $actorId, $accountId, $amount, trim($reason), $terms);
    }

    /** A percent above 0 and up to 100 with at most two decimals. */
    public static function percentInput(mixed $value): string
    {
        $percent = Money::parseCents($value);
        if ($percent === false || $percent < 1 || $percent > 10000) {
            throw new FeePostingException('VALIDATION_FAILED', 'The percent must be more than 0 and not above 100.', 422);
        }
        return Money::formatCents($percent);
    }

    /** Saves a pending waiver that fits what is unpaid. Call inside a transaction with the account row locked. */
    public static function insertWaiver(PDO $pdo, int $instituteId, int $actorId, int $accountId, int $amount, string $reason, array $terms): array
    {
        // Pending waivers of this account are counted, so together they never exceed the unpaid fee.
        $pending = $pdo->prepare("SELECT amount, charge_scope, course_year FROM fee_waivers WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'PENDING' ORDER BY id");
        $pending->execute([$instituteId, $accountId]);
        // The terms of a concession are fixed, so when its year is already paid it goes to the other year.
        self::waiverSplit($pdo, $instituteId, $accountId, $amount, $pending->fetchAll(), $terms['charge_scope'], $terms['course_year'], $terms['fee_concession_id'] !== null);
        $number = DocumentNumber::next($pdo, $instituteId, 'WVR');
        $pdo->prepare('INSERT INTO fee_waivers (institute_id, student_fee_account_id, waiver_number, amount, fee_concession_id, percent, charge_scope, course_year, reason, requested_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$instituteId, $accountId, $number, Money::formatCents($amount), $terms['fee_concession_id'], $terms['percent'], $terms['charge_scope'], $terms['course_year'], $reason, $actorId]);
        $id = (int) $pdo->lastInsertId();
        return ['id' => $id, 'waiver_number' => $number, 'amount' => Money::formatCents($amount), 'status' => 'PENDING'];
    }

    /** Creates a pending refund request against verified net account credit. */
    public function requestRefund(
        int $instituteId,
        int $actorId,
        int $accountId,
        mixed $amountInput,
        string $method,
        ?string $reference,
        string $reason,
    ): array {
        $amount = Money::parseCents($amountInput);
        $reference = $reference !== null && trim($reference) !== '' ? trim($reference) : null;
        if (!$accountId || $amount === false || $amount < 1
            || !in_array($method, ['CASH','UPI','BANK_TRANSFER','OTHER'], true)
            || trim($reason) === '' || Text::length($reason) > Text::MAX_REASON || ($reference !== null && Text::length($reference) > 100)) {
            throw new FeePostingException('VALIDATION_FAILED', 'Refund request is invalid.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $account = $pdo->prepare('SELECT id FROM student_fee_accounts WHERE id = ? AND institute_id = ? FOR UPDATE');
            $account->execute([$accountId, $instituteId]);
            if (!$account->fetchColumn()) {
                throw new FeePostingException('FEE_ACCOUNT_NOT_FOUND', 'Fee account was not found.', 404);
            }
            $balance = $pdo->prepare('SELECT COALESCE(SUM(debit_amount - credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?');
            $balance->execute([$instituteId, $accountId]);
            $net = Money::parseSignedCents((string) $balance->fetchColumn());
            $pending = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM fee_refunds WHERE institute_id = ? AND student_fee_account_id = ? AND status IN ('PENDING','APPROVED')");
            $pending->execute([$instituteId, $accountId]);
            $credit = max(0, -$net - Money::parseCents((string) $pending->fetchColumn()));
            if ($amount > $credit) {
                throw new FeePostingException('REFUND_CREDIT_EXCEEDED', 'The refund cannot be more than the available credit of ' . Money::display($credit) . '.', 409);
            }
            $number = DocumentNumber::next($pdo, $instituteId, 'RFD');
            $stmt = $pdo->prepare('INSERT INTO fee_refunds (institute_id, student_fee_account_id, refund_number, amount, refund_method, reference_number, reason, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$instituteId, $accountId, $number, Money::formatCents($amount), $method, $reference, trim($reason), $actorId]);
            $id = (int) $pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        return ['id' => $id, 'refund_number' => $number, 'status' => 'PENDING'];
    }
}
