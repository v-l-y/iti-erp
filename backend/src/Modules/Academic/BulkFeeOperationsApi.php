<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../Fees/FeePosting.php';

final class BulkFeeOperationsApi extends ApiModule
{
    // --- Bulk Payment Processor ---
    
    private function processBulkPayment(int $instituteId, int $userId, int $operationId, int $itemId, array $input): array
    {
        // Input: student_fee_account_id (or the older fee_account_id), amount, payment_method,
        // optional receipt_book_number, reference_number, payment_date, next_due_date, due_reason and allocations.
        // The payment itself is posted by the same FeePosting class as the single payment screen.
        $accountId = (int) ($input['student_fee_account_id'] ?? $input['fee_account_id'] ?? 0);
        if (!$accountId) {
            return ['success' => false, 'error' => 'Missing required field: student_fee_account_id'];
        }
        if (($input['amount'] ?? '') === '') {
            return ['success' => false, 'error' => 'Missing required field: amount'];
        }
        if (($input['payment_method'] ?? '') === '') {
            return ['success' => false, 'error' => 'Missing required field: payment_method'];
        }
        
        $payload = [
            // Fixed per item, so a retried operation can never post the same row twice.
            'idempotency_key' => "bulk-{$operationId}-{$itemId}",
            'amount' => $input['amount'],
            'payment_method' => $input['payment_method'],
            'reference_number' => $input['reference_number'] ?? null,
            'receipt_book_number' => $input['receipt_book_number'] ?? $input['receipt_number'] ?? null,
            'payment_date' => $input['payment_date'] ?? null,
            'next_due_date' => $input['next_due_date'] ?? null,
            'due_reason' => $input['due_reason'] ?? null,
            'allocations' => $input['allocations'] ?? [],
        ];
        try {
            $result = (new FeePosting($this->db, $this->auditLogger))->postPayment(
                $instituteId,
                $accountId,
                $userId,
                $payload,
                $this->instituteAuthorizer->allows($userId, $instituteId, 'fees.sensitive'),
                true,
            );
        } catch (FeePostingException $error) {
            return ['success' => false, 'error' => $error->getMessage()];
        }
        
        return ['success' => true, 'data' => [
            'id' => $result['id'],
            'payment_number' => $result['payment_number'],
            'receipt_number' => $result['receipt_number'],
            'type' => 'payment',
        ]];
    }

    // --- Bulk Waiver Processor ---

    private function processBulkWaiver(int $instituteId, int $userId, array $input, int $operationId = 0, int $itemId = 0, bool $interrupted = false): array
    {
        $accountId = (int) ($input['student_fee_account_id'] ?? $input['fee_account_id'] ?? 0);
        if (!$accountId) {
            return ['success' => false, 'error' => 'Missing required field: student_fee_account_id'];
        }
        $reason = (string) ($input['reason'] ?? '');
        $storedReason = $this->bulkStoredReason($reason, $operationId, $itemId);
        $work = function () use ($instituteId, $userId, $accountId, $input, $reason, $storedReason, $interrupted): array {
            // The request reason carries a deterministic marker written inside the same transaction
            // as the waiver, so a retry can find the request a crashed worker already created.
            if ($storedReason !== '') {
                $existing = $this->existingBulkRequest('fee_waivers', 'waiver_number', $instituteId, $accountId, $storedReason);
                if ($existing !== null) {
                    return ['success' => true, 'data' => [
                        'id' => $existing['id'],
                        'waiver_number' => $existing['number'],
                        'amount' => $existing['amount'],
                        'type' => 'waiver',
                        'status' => $existing['status'],
                    ]];
                }
            }
            if ($interrupted) {
                // Older workers had no deterministic marker. Creating another waiver could double-charge
                // the concession, so make the uncertain row fail clearly for manual review instead.
                return ['success' => false, 'error' => 'The previous attempt was interrupted and may already have created a waiver request. Check Fees for this account before submitting this row again.'];
            }
            try {
                $result = (new FeePosting($this->db, $this->auditLogger))->requestWaiver(
                    $instituteId,
                    $userId,
                    $accountId,
                    $input['amount'] ?? null,
                    $storedReason !== '' ? $storedReason : $reason,
                    self::waiverTerms($input),
                );
            } catch (FeePostingException $error) {
                return ['success' => false, 'error' => $error->getMessage()];
            }
            return ['success' => true, 'data' => [
                'id' => $result['id'],
                'waiver_number' => $result['waiver_number'],
                'amount' => $result['amount'],
                'type' => 'waiver',
                'status' => $result['status'],
            ]];
        };
        return ($storedReason !== '' && $operationId > 0 && $itemId > 0)
            ? $this->underBulkRequestLock($operationId, $itemId, $work)
            : $work();
    }

    // --- Bulk Refund Processor ---

    private function processBulkRefund(int $instituteId, int $userId, array $input, int $operationId = 0, int $itemId = 0, bool $interrupted = false): array
    {
        $accountId = (int) ($input['student_fee_account_id'] ?? $input['fee_account_id'] ?? 0);
        if (!$accountId) {
            return ['success' => false, 'error' => 'Missing required field: student_fee_account_id'];
        }
        $reason = (string) ($input['reason'] ?? '');
        $storedReason = $this->bulkStoredReason($reason, $operationId, $itemId);
        $work = function () use ($instituteId, $userId, $accountId, $input, $reason, $storedReason, $interrupted): array {
            if ($storedReason !== '') {
                $existing = $this->existingBulkRequest('fee_refunds', 'refund_number', $instituteId, $accountId, $storedReason);
                if ($existing !== null) {
                    return ['success' => true, 'data' => [
                        'id' => $existing['id'],
                        'refund_number' => $existing['number'],
                        'type' => 'refund',
                        'status' => $existing['status'],
                    ]];
                }
            }
            if ($interrupted) {
                return ['success' => false, 'error' => 'The previous attempt was interrupted and may already have created a refund request. Check Fees for this account before submitting this row again.'];
            }
            try {
                $result = (new FeePosting($this->db, $this->auditLogger))->requestRefund(
                    $instituteId,
                    $userId,
                    $accountId,
                    $input['amount'] ?? null,
                    (string) ($input['refund_method'] ?? 'CASH'),
                    isset($input['reference_number']) ? (string) $input['reference_number'] : null,
                    $storedReason !== '' ? $storedReason : $reason,
                );
            } catch (FeePostingException $error) {
                return ['success' => false, 'error' => $error->getMessage()];
            }
            return ['success' => true, 'data' => [
                'id' => $result['id'],
                'refund_number' => $result['refund_number'],
                'type' => 'refund',
                'status' => $result['status'],
            ]];
        };
        return ($storedReason !== '' && $operationId > 0 && $itemId > 0)
            ? $this->underBulkRequestLock($operationId, $itemId, $work)
            : $work();
    }

    private static function bulkRequestMarker(int $operationId, int $itemId): string
    {
        return '[bulk-op:' . $operationId . ';item:' . $itemId . ']';
    }

    private function bulkStoredReason(string $reason, int $operationId, int $itemId): string
    {
        $reason = trim($reason);
        if ($reason === '' || $operationId <= 0 || $itemId <= 0) return $reason;
        return $reason . substr(FeePosting::BULK_NOTE, 0, -1) . self::bulkRequestMarker($operationId, $itemId);
    }

    /** @return array{id:int,number:string,amount:string,status:string}|null */
    private function existingBulkRequest(string $table, string $numberColumn, int $instituteId, int $accountId, string $storedReason): ?array
    {
        // $table and $numberColumn are fixed literals supplied by the two callers, never request input.
        $stmt = $this->db->prepare(
            "SELECT id, {$numberColumn} AS number, amount, status FROM {$table}
             WHERE institute_id = ? AND student_fee_account_id = ? AND reason = ? ORDER BY id LIMIT 1"
        );
        $stmt->execute([$instituteId, $accountId, $storedReason]);
        $row = $stmt->fetch();
        return $row ? ['id' => (int) $row['id'], 'number' => (string) $row['number'], 'amount' => (string) $row['amount'], 'status' => (string) $row['status']] : null;
    }

    private function underBulkRequestLock(int $operationId, int $itemId, callable $work): mixed
    {
        $name = 'bulk-request-' . $operationId . '-' . $itemId;
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 15)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Another process is handling this bulk row. Try again later.');
        }
        try {
            return $work();
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
            $release->fetchColumn();
        }
    }

    /** @return array<int, array<string, mixed>> fee accounts of this institute with trainee and balance, by account id */
    public static function feeAccountsById(PDO $db, int $instituteId, array $accountIds): array
    {
        $accountIds = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
        if ($accountIds === []) return [];
        $marks = implode(',', array_fill(0, count($accountIds), '?'));
        $query = $db->prepare(
            "SELECT f.id, f.account_status, f.next_due_date, st.full_name, ad.application_number,
                    COALESCE((SELECT SUM(l.debit_amount - l.credit_amount) FROM student_fee_ledger_entries l
                              WHERE l.institute_id = f.institute_id AND l.student_fee_account_id = f.id), 0) AS balance,
                    COALESCE((SELECT SUM(r.amount) FROM fee_refunds r WHERE r.institute_id = f.institute_id
                              AND r.student_fee_account_id = f.id AND r.status IN ('PENDING','APPROVED')), 0) AS pending_refund
             FROM student_fee_accounts f
             JOIN enrollments e ON e.id = f.enrollment_id AND e.institute_id = f.institute_id
             JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
             JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
             WHERE f.institute_id = ? AND f.id IN ({$marks})"
        );
        $query->execute([$instituteId, ...$accountIds]);
        return array_column($query->fetchAll(), null, 'id');
    }

    /**
     * Refuse the whole batch before anything is queued when a row cannot be posted, naming every such row.
     * This is an early check for the person entering the rows; FeePosting still decides each row under lock.
     *
     * @return list<string> the rupees of each waiver, also of one asked for by percent or concession; empty for other rows
     */
    private function requireUsableFeeRows(int $userId, int $instituteId, string $type, array $rows): array
    {
        $accounts = self::feeAccountsById($this->db, $instituteId, array_map(
            static fn($row) => is_array($row) && is_scalar($row['student_fee_account_id'] ?? $row['fee_account_id'] ?? null)
                ? ($row['student_fee_account_id'] ?? $row['fee_account_id']) : 0, $rows));
        $canChangeDueDate = $this->instituteAuthorizer->allows($userId, $instituteId, 'fees.sensitive');
        $methods = $type === 'REFUND_REQUEST' ? ['CASH','UPI','BANK_TRANSFER','OTHER'] : ['CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER'];
        $text = static fn($value): string => is_scalar($value) ? trim((string) $value) : '';
        $used = [];
        $references = $type === 'PAYMENT_POSTING' ? $this->usedReferences($instituteId, $rows) : [];
        $waivers = $type === 'WAIVER_REQUEST' ? $this->tryWaivers($instituteId, $userId, $rows, $accounts) : [];
        $needsDrawer = false;
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $problems = [];
        foreach (array_values($rows) as $index => $row) {
            $row = is_array($row) ? $row : [];
            $accountId = (int) $text($row['student_fee_account_id'] ?? $row['fee_account_id'] ?? '');
            $account = $accounts[$accountId] ?? null;
            $amount = Money::parseCents($row['amount'] ?? null);
            $found = [];
            if ($account === null) $found[] = 'choose the trainee';
            elseif ($account['account_status'] !== 'OPEN' && $type !== 'REFUND_REQUEST') $found[] = 'the fee account is closed';
            if ($type !== 'WAIVER_REQUEST' && ($amount === false || $amount < 1)) $found[] = 'enter the amount';
            if ($type !== 'WAIVER_REQUEST') {
                $method = $text($row[$type === 'REFUND_REQUEST' ? 'refund_method' : 'payment_method'] ?? '');
                $reference = $text($row['reference_number'] ?? '');
                if (!in_array($method, $methods, true)) $found[] = 'choose the method';
                if (Text::length($reference) > 100) $found[] = 'the reference number is too long';
                if ($type === 'PAYMENT_POSTING') {
                    if ($reference === '' && in_array($method, ['UPI','BANK_TRANSFER','CARD','CHEQUE'], true)) $found[] = 'enter the transaction or cheque number';
                    if ($method !== 'CASH' && $reference !== '') {
                        // One transaction reference settles one payment, as in FeePosting.
                        $key = self::referenceKey($method, $reference);
                        if (isset($references[$key])) $found[] = "this reference is already used on {$references[$key]}";
                        else $references[$key] = 'row ' . ($index + 1);
                    }
                    if (Text::length($text($row['receipt_book_number'] ?? '')) > 60) $found[] = 'the receipt book number is too long';
                    if (Text::length($text($row['due_reason'] ?? '')) > 500) $found[] = 'the reason for the due date is too long';
                    if ($method === 'CASH') $needsDrawer = true;
                    $paidOn = $text($row['payment_date'] ?? '');
                    if ($paidOn !== '' && !DateValue::isValid($paidOn)) {
                        $found[] = 'the payment date is not valid';
                    } elseif ($paidOn > $today) {
                        $found[] = 'the payment date cannot be in the future';
                    } elseif ($paidOn !== '' && $account !== null) {
                        try {
                            FeePosting::assertPaymentDateAllowed($this->db, $instituteId, $accountId, $paidOn);
                        } catch (FeePostingException $error) {
                            $found[] = lcfirst(rtrim($error->getMessage(), '.'));
                        }
                    }
                }
            }
            if ($type !== 'PAYMENT_POSTING') {
                $reason = $text($row['reason'] ?? '');
                if ($reason === '') $found[] = 'enter the reason';
                // Room for the row marker kept with the reason.
                elseif (Text::length($reason) > Text::MAX_REASON - 100) $found[] = 'the reason is too long';
            }
            if ($type === 'WAIVER_REQUEST') {
                if ($found === [] && $waivers[$index]['error'] !== null) $found[] = lcfirst(rtrim($waivers[$index]['error'], '.'));
            } elseif ($account !== null && $amount !== false && $amount > 0) {
                // Several rows may name one trainee; together they must fit the balance (or the credit, for a refund).
                $used[$accountId] = ($used[$accountId] ?? 0) + $amount;
                $balance = Money::parseSignedCents((string) $account['balance']);
                // Refunds already waiting use up their part, as in FeePosting.
                $waiting = $type === 'REFUND_REQUEST' ? (int) Money::parseCents((string) $account['pending_refund']) : 0;
                $limit = max(0, ($type === 'REFUND_REQUEST' ? -$balance : $balance) - $waiting);
                if ($used[$accountId] > $limit) {
                    $found[] = 'the amount is more than the ' . ($type === 'REFUND_REQUEST' ? 'available credit' : 'balance') . ' of ' . Money::display($limit)
                        . ($waiting > 0 ? ' left after the refunds already waiting (' . Money::display($waiting) . ')' : '');
                } elseif ($type === 'PAYMENT_POSTING') {
                    $due = $text($row['next_due_date'] ?? '');
                    $recorded = $account['next_due_date'];
                    if ($due !== '' && !DateValue::isValid($due)) {
                        $found[] = 'the next due date is not valid';
                    } elseif ($used[$accountId] < $limit) {
                        // Once only the fee of a later course year is left, FeePosting sets the start of that year by itself.
                        if ($due === '' && $recorded === null
                            && $limit - $used[$accountId] > (int) Money::parseCents(FeeReminders::laterYearFee($this->db, $instituteId, $accountId))) $found[] = 'enter the next due date for the remaining balance';
                        if ($due !== '' && $recorded !== null && $due !== $recorded && !$canChangeDueDate) $found[] = "only the Principal can change the due date; leave it empty to keep " . DateValue::display($recorded);
                        try {
                            FeePosting::assertDueDateAllowed($this->db, $instituteId, $accountId, $due === '' ? null : $due, $recorded);
                        } catch (FeePostingException $error) {
                            $found[] = lcfirst(rtrim($error->getMessage(), '.'));
                        }
                        // A later row of this trainee in the same batch continues with the date set here.
                        if ($due !== '') $accounts[$accountId]['next_due_date'] = $due;
                    }
                }
            }
            if ($found !== []) {
                $problems[] = ['row' => $index + 1, 'message' => 'Row ' . ($index + 1) . ($account ? " ({$account['full_name']})" : '') . ': ' . implode('; ', $found) . '.'];
            }
        }
        if ($problems !== []) {
            $shown = array_column(array_slice($problems, 0, 10), 'message');
            if (count($problems) > 10) $shown[] = (count($problems) - 10) . ' more rows need attention.';
            ApiResponse::error('BULK_ROWS_INVALID', 'Nothing was saved. ' . implode(' ', $shown), 422, ['rows' => $problems]);
        }
        if ($needsDrawer) {
            $drawer = $this->db->prepare("SELECT 1 FROM cash_drawer_sessions WHERE institute_id = ? AND opened_by = ? AND status = 'OPEN' LIMIT 1");
            $drawer->execute([$instituteId, $userId]);
            if (!$drawer->fetchColumn()) {
                ApiResponse::error('CASH_DRAWER_REQUIRED', 'Nothing was saved. Open your cash drawer (Fees, Cash drawer) before posting cash payments.', 409);
            }
        }
        return array_column($waivers, 'amount');
    }

    private static function waiverTerms(array $row): array
    {
        return array_intersect_key($row, ['percent' => 1, 'charge_scope' => 1, 'course_year' => 1, 'fee_concession_id' => 1]);
    }

    /**
     * Makes every waiver of the batch by the code of the single request and undoes them all, so each row is checked by the
     * real rules, together with the rows above it and the waivers already waiting.
     *
     * @return list<array{amount: ?string, error: ?string}>
     */
    private function tryWaivers(int $instituteId, int $userId, array $rows, array $accounts): array
    {
        $posting = new FeePosting($this->db, $this->auditLogger);
        $results = $given = [];
        $this->db->beginTransaction();
        try {
            // Every account is locked first and in one order, so two batches cannot block each other.
            $ids = array_keys($accounts);
            sort($ids);
            $lock = $this->db->prepare('SELECT id FROM student_fee_accounts WHERE id = ? AND institute_id = ? FOR UPDATE');
            foreach ($ids as $id) $lock->execute([$id, $instituteId]);
            foreach (array_values($rows) as $index => $row) {
                $row = is_array($row) ? $row : [];
                $accountId = $row['student_fee_account_id'] ?? $row['fee_account_id'] ?? 0;
                $concession = json_encode([$accountId, $row['fee_concession_id'] ?? null]);
                $this->db->exec('SAVEPOINT waiver_row');
                try {
                    $waiver = $posting->createWaiver($instituteId, $userId, is_scalar($accountId) ? (int) $accountId : 0, $row['amount'] ?? null,
                        is_scalar($row['reason'] ?? null) ? (string) $row['reason'] : '', self::waiverTerms($row));
                    $results[] = ['amount' => $waiver['amount'], 'error' => null];
                    $given[$concession] = $index + 1;
                } catch (FeePostingException $error) {
                    $this->db->exec('ROLLBACK TO SAVEPOINT waiver_row');
                    // The waiver number of a row above is undone with this check, so the row is named instead.
                    $results[] = ['amount' => null, 'error' => $error->errorCode === 'CONCESSION_ALREADY_GIVEN' && isset($given[$concession])
                        ? "Row {$given[$concession]} already gives this concession to this trainee" : $error->getMessage()];
                }
            }
        } finally {
            if ($this->db->inTransaction()) $this->db->rollBack();
        }
        return $results;
    }

    private static function referenceKey(string $method, string $reference): string
    {
        return $method . '|' . mb_strtolower($reference, 'UTF-8');
    }

    /** @return array<string, string> receipt that already uses a reference of these rows, by method and reference */
    private function usedReferences(int $instituteId, array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $reference = is_array($row) && is_scalar($row['reference_number'] ?? null) ? trim((string) $row['reference_number']) : '';
            if ($reference !== '') $wanted[$reference] = true;
        }
        if ($wanted === []) return [];
        $query = $this->db->prepare(
            "SELECT p.payment_method, p.reference_number, r.receipt_number FROM fee_payments p
             JOIN fee_receipts r ON r.payment_id = p.id AND r.institute_id = p.institute_id
             WHERE p.institute_id = ? AND p.status = 'POSTED' AND p.payment_method <> 'CASH'
               AND p.reference_number IN (" . implode(',', array_fill(0, count($wanted), '?')) . ')'
        );
        $query->execute([$instituteId, ...array_map('strval', array_keys($wanted))]);
        $used = [];
        foreach ($query->fetchAll() as $row) $used[self::referenceKey($row['payment_method'], $row['reference_number'])] = "receipt {$row['receipt_number']}";
        return $used;
    }

    /** Process one queued fee row with the same code as the single screen. */
    public function processItem(string $type, int $instituteId, int $userId, int $operationId, int $itemId, array $input, bool $interrupted = false): array
    {
        return match ($type) {
            'PAYMENT_POSTING' => $this->processBulkPayment($instituteId, $userId, $operationId, $itemId, $input),
            'WAIVER_REQUEST' => $this->processBulkWaiver($instituteId, $userId, $input, $operationId, $itemId, $interrupted),
            'REFUND_REQUEST' => $this->processBulkRefund($instituteId, $userId, $input, $operationId, $itemId, $interrupted),
            default => ['success' => false, 'error' => 'Unknown operation type'],
        };
    }

    // --- Batch Payment Posting ---
    public function batchPayments(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        
        $body = $this->validatedBody();
        $payments = $body['payments'] ?? null; // array of payment objects
        
        if (!is_array($payments) || count($payments) === 0) {
            ApiResponse::error('VALIDATION_FAILED', 'Payments array is required.', 422);
        }
        if (count($payments) > 1000) {
            ApiResponse::error('VALIDATION_FAILED', 'Maximum 1000 payments per batch.', 422);
        }
        $this->requireUsableFeeRows((int) $session['user_id'], $instituteId, 'PAYMENT_POSTING', $payments);
        
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, source_filename, total_records, created_by) 
                 VALUES (?, 'PAYMENT_POSTING', 'batch_payments.json', ?, ?)"
            );
            $stmt->execute([$instituteId, count($payments), $session['user_id']]);
            $operationId = (int) $this->db->lastInsertId();
            
            $itemStmt = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, `row_number`, input_data, status) VALUES (?, ?, ?, 'PENDING')"
            );
            foreach ($payments as $index => $payment) {
                $itemStmt->execute([$operationId, $index + 1, json_encode($payment, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }
            
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_PAYMENT_POSTING_STARTED', 'SUCCESS', 'bulk_operation', $operationId);
        ApiResponse::json(['id' => $operationId, 'total_records' => count($payments), 'status' => 'PENDING'], 201);
    }
    
    // --- Bulk Waiver/Refund Requests ---
    public function batchWaiverRefund(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        
        $body = $this->validatedBody();
        $requests = $body['requests'] ?? null;
        $type = $body['type'] ?? null; // 'waiver' or 'refund'
        
        if (!in_array($type, ['waiver', 'refund'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Type must be waiver or refund.', 422);
        }
        if (!is_array($requests) || count($requests) === 0) {
            ApiResponse::error('VALIDATION_FAILED', 'Requests array is required.', 422);
        }
        if (count($requests) > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Maximum 500 requests per batch.', 422);
        }
        
        $operationType = $type === 'waiver' ? 'WAIVER_REQUEST' : 'REFUND_REQUEST';
        $amounts = $this->requireUsableFeeRows((int) $session['user_id'], $instituteId, $operationType, $requests);
        // The screen shows the rupees of every waiver before it is sent.
        if (($body['check'] ?? false) === true) ApiResponse::json(['data' => ['amounts' => $amounts]]);
        
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, source_filename, total_records, created_by) 
                 VALUES (?, ?, 'batch_{$type}s.json', ?, ?)"
            );
            $stmt->execute([$instituteId, $operationType, count($requests), $session['user_id']]);
            $operationId = (int) $this->db->lastInsertId();
            
            $itemStmt = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, `row_number`, input_data, status) VALUES (?, ?, ?, 'PENDING')"
            );
            foreach ($requests as $index => $request) {
                $itemStmt->execute([$operationId, $index + 1, json_encode($request, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }
            
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, "BULK_{$operationType}_STARTED", 'SUCCESS', 'bulk_operation', $operationId);
        ApiResponse::json(['id' => $operationId, 'total_records' => count($requests), 'status' => 'PENDING'], 201);
    }

    public function feeOperationRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/payments$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->batchPayments($session, (int) $m[1]);
            return true;
        }

        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/waiver-refund$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->batchWaiverRefund($session, (int) $m[1]);
            return true;
        }

        return false;
    }
}
