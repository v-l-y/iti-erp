<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class FeeApi extends ApiModule
{



    public function feeHeads(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare('SELECT id, head_code, head_name, description, status FROM fee_heads WHERE institute_id = ? ORDER BY head_name');
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createFeeHead(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
        $body = $this->validatedBody();
        $code = strtoupper(trim((string) ($body['head_code'] ?? '')));
        $name = trim((string) ($body['head_name'] ?? ''));
        $description = isset($body['description']) ? trim((string) $body['description']) : null;
        if ($code === '' || strlen($code) > 40 || $name === '' || strlen($name) > 150
            || ($description !== null && strlen($description) > 500)) {
            ApiResponse::error('VALIDATION_FAILED', 'Fee head details are invalid.', 422);
        }
        try {
            $stmt = $this->db->prepare('INSERT INTO fee_heads (institute_id, head_code, head_name, description) VALUES (?, ?, ?, ?)');
            $stmt->execute([$instituteId, $code, $name, $description]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_HEAD_EXISTS', 'Fee head code already exists.', 409);
            throw $error;
        }
        ApiResponse::json(['id' => (int) $this->db->lastInsertId()], 201);
    }

    public function feeStructures(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare(
            'SELECT f.id, f.cts_trade_id, t.trade_name, f.structure_code, f.structure_name,
                    f.version_no, f.effective_from, f.effective_to, f.status
             FROM fee_structures f JOIN cts_trades t ON t.id = f.cts_trade_id
             WHERE f.institute_id = ? ORDER BY t.trade_name, f.version_no DESC'
        );
        $stmt->execute([$instituteId]);
        $structures = $stmt->fetchAll();
        $items = $this->db->prepare(
            'SELECT i.fee_structure_id, i.fee_head_id, h.head_code, h.head_name, i.amount
             FROM fee_structure_items i JOIN fee_heads h ON h.id = i.fee_head_id AND h.institute_id = i.institute_id
             WHERE i.institute_id = ? ORDER BY h.head_name'
        );
        $items->execute([$instituteId]);
        $items = $items->fetchAll();
        // Each structure carries its own fee-head lines and total, so the list and its detail view show them.
        $byStructure = [];
        foreach ($items as $item) $byStructure[$item['fee_structure_id']][] = $item;
        foreach ($structures as &$structure) {
            $lines = $byStructure[$structure['id']] ?? [];
            $structure['total_amount'] = Money::formatCents(array_sum(array_map(fn ($line) => Money::parseCents($line['amount']), $lines)));
            $structure['fee_items'] = array_map(fn ($line) => ['head_code' => $line['head_code'], 'head_name' => $line['head_name'], 'amount' => $line['amount']], $lines);
        }
        unset($structure);
        ApiResponse::json(['data' => $structures, 'items' => $items]);
    }

    public function createFeeStructure(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        $tradeId = filter_var($body['cts_trade_id'] ?? null, FILTER_VALIDATE_INT);
        $code = trim((string) ($body['structure_code'] ?? ''));
        $name = trim((string) ($body['structure_name'] ?? ''));
        $version = filter_var($body['version_no'] ?? null, FILTER_VALIDATE_INT);
        $from = $body['effective_from'] ?? '';
        $to = $body['effective_to'] ?? null;
        $items = $body['items'] ?? null;
        if (!$tradeId || ($version !== null && $version !== false && $version < 1) || $code === '' || strlen($code) > 50 || $name === '' || strlen($name) > 150
            || !DateValue::isValid($from) || ($to !== null && !DateValue::isValid($to)) || ($to !== null && $to < $from)
            || !is_array($items) || count($items) < 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Fee structure details are invalid.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $trade = $pdo->prepare("SELECT id FROM cts_trades WHERE id = ? AND status = 'ACTIVE'");
            $trade->execute([$tradeId]);
            if (!$trade->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('CTS_TRADE_NOT_FOUND', 'Selected CTS trade is not active.', 422);
            }
            $unit = $pdo->prepare("SELECT id FROM trade_units WHERE institute_id = ? AND cts_trade_id = ? AND status = 'ACTIVE' AND affiliation_status = 'AFFILIATED' LIMIT 1");
            $unit->execute([$instituteId, $tradeId]);
            if (!$unit->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('CTS_TRADE_NOT_IN_INSTITUTE', 'This trade has no affiliated unit in this institute.', 422);
            }
            if (!$version) {
                // Applicability is institute + CTS trade: the next version follows the trade's highest one.
                $next = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM fee_structures WHERE institute_id = ? AND cts_trade_id = ? FOR UPDATE');
                $next->execute([$instituteId, $tradeId]);
                $version = (int) $next->fetchColumn();
            }
            $insert = $pdo->prepare(
                "INSERT INTO fee_structures (institute_id, cts_trade_id, structure_code, structure_name, version_no, effective_from, effective_to, status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'DRAFT', ?)"
            );
            $insert->execute([$instituteId, $tradeId, $code, $name, $version, $from, $to, $session['user_id']]);
            $structureId = (int) $pdo->lastInsertId();
            $itemInsert = $pdo->prepare('INSERT INTO fee_structure_items (institute_id, fee_structure_id, fee_head_id, amount) VALUES (?, ?, ?, ?)');
            foreach ($items as $item) {
                if (!is_array($item)) throw new DomainException('Invalid fee structure item.');
                $headId = filter_var($item['fee_head_id'] ?? null, FILTER_VALIDATE_INT);
                $amount = Money::parseCents($item['amount'] ?? null);
                if (!$headId || $amount === false) throw new DomainException('Invalid fee structure item.');
                $head = $pdo->prepare("SELECT id FROM fee_heads WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'");
                $head->execute([$headId, $instituteId]);
                if (!$head->fetchColumn()) throw new DomainException('Fee head is not active in this institute.');
                $itemInsert->execute([$instituteId, $structureId, $headId, Money::formatCents($amount)]);
            }
            $pdo->commit();
        } catch (DomainException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error('VALIDATION_FAILED', $error->getMessage(), 422);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_STRUCTURE_EXISTS', 'Structure code or version already exists.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $structureId, 'status' => 'DRAFT', 'version_no' => $version,
            'message' => "Fee structure saved as draft version {$version}."], 201);
    }

    public function activateFeeStructure(array $session, int $instituteId, int $structureId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.approve');
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, cts_trade_id, status, effective_from, effective_to FROM fee_structures WHERE id = ? AND institute_id = ? FOR UPDATE');
            $stmt->execute([$structureId, $instituteId]);
            $structure = $stmt->fetch();
            if (!$structure || $structure['status'] !== 'DRAFT') {
                $pdo->rollBack();
                ApiResponse::error('INVALID_FEE_STRUCTURE_STATE', 'Only a draft fee structure can be activated.', 409);
            }
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            if ($structure['effective_from'] > $today || ($structure['effective_to'] !== null && $structure['effective_to'] < $today)) {
                ApiResponse::error('FEE_STRUCTURE_NOT_EFFECTIVE','Activate this draft only during its effective date range. The current structure is retained.',422);
            }
            $count = $pdo->prepare('SELECT COUNT(*) FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?');
            $count->execute([$instituteId, $structureId]);
            if ((int) $count->fetchColumn() < 1) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_EMPTY', 'A fee structure needs at least one item.', 422);
            }
            $retire = $pdo->prepare(
                "UPDATE fee_structures SET status = 'INACTIVE'
                 WHERE institute_id = ? AND cts_trade_id = ? AND status = 'ACTIVE'"
            );
            $retire->execute([$instituteId, $structure['cts_trade_id']]);
            $activate = $pdo->prepare(
                "UPDATE fee_structures SET status = 'ACTIVE', activated_by = ?, activated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND institute_id = ? AND status = 'DRAFT'"
            );
            $activate->execute([$session['user_id'], $structureId, $instituteId]);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => 'ACTIVE']);
    }

    public function feeAccount(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare(
            'SELECT a.id, a.enrollment_id, a.fee_structure_id, a.account_status, a.next_due_date, a.opening_reason,
                    COALESCE(SUM(l.debit_amount - l.credit_amount),0) AS balance
             FROM student_fee_accounts a
             LEFT JOIN student_fee_ledger_entries l ON l.institute_id = a.institute_id AND l.student_fee_account_id = a.id
             WHERE a.institute_id = ? AND a.enrollment_id = ?
             GROUP BY a.id'
        );
        $stmt->execute([$instituteId, $enrollmentId]);
        $account = $stmt->fetch();
        if (!$account) ApiResponse::error('FEE_ACCOUNT_NOT_FOUND', 'Fee account was not found.', 404);
        $charges = $this->db->prepare(
            'SELECT c.id, h.head_name, c.description, c.amount, c.charged_at
             FROM student_fee_charges c JOIN fee_heads h ON h.id = c.fee_head_id AND h.institute_id = c.institute_id
             WHERE c.institute_id = ? AND c.student_fee_account_id = ? ORDER BY c.id'
        );
        $charges->execute([$instituteId, $account['id']]);
        $ledger = $this->db->prepare(
            'SELECT entry_type, source_type, source_id, debit_amount, credit_amount, posted_at
             FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ? ORDER BY id'
        );
        $ledger->execute([$instituteId, $account['id']]);
        $due = $this->db->prepare('SELECT previous_due_date,next_due_date,change_source,reason,(SELECT username FROM users WHERE users.id=fee_due_updates.updated_by) AS updated_by,created_at FROM fee_due_updates WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $due->execute([$instituteId,$account['id']]);
        $adjustments = $this->db->prepare('SELECT id,student_fee_charge_id,adjustment_number,adjustment_type,amount,reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,approved_at,created_at FROM student_fee_charge_adjustments WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $adjustments->execute([$instituteId,$account['id']]);
        $waivers = $this->db->prepare('SELECT id,waiver_number,amount,reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,approved_at,created_at FROM fee_waivers WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $waivers->execute([$instituteId,$account['id']]);
        $refunds = $this->db->prepare('SELECT id,refund_number,amount,refund_method,reference_number,reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,(SELECT username FROM users WHERE users.id=paid_by) AS paid_by,approved_at,refunded_at,created_at FROM fee_refunds WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $refunds->execute([$instituteId,$account['id']]);
        $reversals=$this->db->prepare('SELECT r.id,r.original_payment_id,r.reversal_number,r.reason,r.status,(SELECT username FROM users WHERE users.id=r.requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=r.approved_by) AS approved_by,r.reversed_at,r.created_at FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id WHERE r.institute_id=? AND p.student_fee_account_id=? ORDER BY r.id DESC');
        $reversals->execute([$instituteId,$account['id']]);
        ApiResponse::json(['account' => $account, 'charges' => $charges->fetchAll(), 'ledger' => $ledger->fetchAll(),
            'due_updates'=>$due->fetchAll(),'adjustments'=>$adjustments->fetchAll(),
            'waivers'=>$waivers->fetchAll(),'refunds'=>$refunds->fetchAll(),'reversals'=>$reversals->fetchAll()]);
    }

    /**
     * Opens a fee account and posts the structure charges. Call inside the caller's transaction.
     * Used by the manual "open account" route and by admission approval (automatic opening).
     */
    public static function postFeeAccount(PDO $pdo, int $instituteId, int $enrollmentId, int $structureId, int $userId): int
    {
        $insert = $pdo->prepare('INSERT INTO student_fee_accounts (institute_id, enrollment_id, fee_structure_id) VALUES (?, ?, ?)');
        $insert->execute([$instituteId, $enrollmentId, $structureId]);
        $accountId = (int) $pdo->lastInsertId();
        $items = $pdo->prepare(
            'SELECT i.id, i.fee_head_id, i.amount, h.head_name FROM fee_structure_items i
             JOIN fee_heads h ON h.id = i.fee_head_id AND h.institute_id = i.institute_id
             WHERE i.institute_id = ? AND i.fee_structure_id = ? ORDER BY i.id'
        );
        // The activated structure is the charge snapshot: every item is posted even if its fee head
        // was later deactivated (deactivation only stops the head being used in new structures).
        $items->execute([$instituteId, $structureId]);
        $charge = $pdo->prepare(
            'INSERT INTO student_fee_charges (institute_id, student_fee_account_id, fee_head_id, source_structure_item_id, fee_structure_id, description, amount, charged_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)'
        );
        $ledger = $pdo->prepare(
            "INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
             VALUES (?, ?, 'CHARGE', 'CHARGE', ?, ?, 0, UTC_TIMESTAMP(), ?)"
        );
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
            if (Money::parseCents((string) $item['amount']) === 0) continue;
            $charge->execute([$instituteId, $accountId, $item['fee_head_id'], $item['id'], $structureId, $item['head_name'], $item['amount'], $userId]);
            $chargeId = (int) $pdo->lastInsertId();
            $ledger->execute([$instituteId, $accountId, $chargeId, $item['amount'], $userId]);
        }
        return $accountId;
    }

    /**
     * Fee structure that applies to an enrollment: the trade's activated structure (current or superseded) in force on
     * the admission date, so an account opened late still charges the rate that applied when the trainee joined.
     * The latest effective_from wins, then the higher version. Null when none covers the admission date.
     */
    public static function structureForEnrollment(PDO $pdo, int $instituteId, int $enrollmentId): ?int
    {
        $stmt = $pdo->prepare(
            "SELECT f.id FROM enrollments e
             JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN fee_structures f ON f.institute_id = e.institute_id AND f.cts_trade_id = u.cts_trade_id
             WHERE e.id = ? AND e.institute_id = ? AND f.status IN ('ACTIVE', 'INACTIVE') AND f.activated_at IS NOT NULL
               AND f.effective_from <= a.admitted_on AND (f.effective_to IS NULL OR f.effective_to >= a.admitted_on)
             ORDER BY f.effective_from DESC, f.version_no DESC, f.id DESC LIMIT 1"
        );
        $stmt->execute([$enrollmentId, $instituteId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function openFeeAccount(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
        $body = $this->validatedBody();
        // Optional: the server applies the structure in force on the admission date; a given id must be that one.
        $requestedStructure = $body['fee_structure_id'] ?? null;
        $requestedStructure = $requestedStructure === null || $requestedStructure === '' ? null : filter_var($requestedStructure, FILTER_VALIDATE_INT);
        if ($requestedStructure === false) ApiResponse::error('VALIDATION_FAILED', 'Fee structure is invalid.', 422);
        $reasonValue = $body['recovery_reason'] ?? null;
        $reason = is_string($reasonValue) ? trim($reasonValue) : null;
        if ($reasonValue !== null && (!is_string($reasonValue) || Text::length($reason) === false || Text::length($reason) > 255)) {
            ApiResponse::error('VALIDATION_FAILED', 'Recovery reason must be text of at most 255 characters.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $eligible = $pdo->prepare(
                "SELECT 1 FROM enrollments e
                 JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                 WHERE e.id = ? AND e.institute_id = ? AND a.admission_status = 'APPROVED' FOR UPDATE"
            );
            $eligible->execute([$enrollmentId, $instituteId]);
            $structureId = $eligible->fetchColumn() ? self::structureForEnrollment($pdo, $instituteId, $enrollmentId) : null;
            if ($structureId === null) {
                $pdo->rollBack();
                ApiResponse::error('FEE_ACCOUNT_NOT_ELIGIBLE', 'Approved enrollment and an activated fee structure of its trade in force on the admission date are required.', 422);
            }
            if ($requestedStructure !== null && $requestedStructure !== $structureId) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_NOT_APPLICABLE', "Fee structure #{$structureId} applies: it was in force on the admission date.", 422);
            }
            $status = $pdo->prepare('SELECT status FROM enrollments WHERE id = ? AND institute_id = ? FOR UPDATE');
            $status->execute([$enrollmentId, $instituteId]);
            $ended = $status->fetchColumn() !== 'ACTIVE';
            // Recovery: an enrollment that ended before its account was opened (no fee structure at approval) can
            // still get one, so its dues are recorded and settled. Principal-only (fees.sensitive), reason required.
            if ($ended && ($reason === null || $reason === '')) {
                $pdo->rollBack();
                ApiResponse::error('FEE_ACCOUNT_RECOVERY_REASON_REQUIRED', 'This enrollment has ended. Give the reason for opening its fee account now.', 422);
            }
            $accountId = self::postFeeAccount($pdo, $instituteId, $enrollmentId, (int) $structureId, (int) $session['user_id']);
            if ($ended) {
                $pdo->prepare('UPDATE student_fee_accounts SET opening_reason = ? WHERE id = ? AND institute_id = ?')->execute([$reason, $accountId, $instituteId]);
            }
            $this->audit((int) $session['user_id'], null, $instituteId, $ended ? 'FEE_ACCOUNT_RECOVERY_OPENED' : 'FEE_ACCOUNT_OPENED', 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_ACCOUNT_EXISTS', 'A fee account already exists for this enrollment.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $accountId, 'message' => "Fee account #{$accountId} opened" . ($ended ? ' (recovery for an ended enrollment).' : '.')], 201);
    }

    public function feePayment(array $session, int $instituteId, int $accountId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        // The payment number is issued by the server (PAY-000001); a value sent by an older screen is ignored.
        $idempotency = trim((string) ($body['idempotency_key'] ?? ''));
        $amount = Money::parseCents($body['amount'] ?? null);
        $method = $body['payment_method'] ?? '';
        $reference = isset($body['reference_number']) ? trim((string) $body['reference_number']) : null;
        $dueDate = $body['next_due_date'] ?? null;
        $reason = isset($body['due_reason']) ? trim((string) $body['due_reason']) : null;
        $allocations = $body['allocations'] ?? null;
        if ($idempotency === '' || strlen($idempotency) > 100
            || $amount === false || $amount < 1 || !in_array($method, ['CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER'], true)
            || ($reference !== null && strlen($reference) > 100) || ($dueDate !== null && !DateValue::isValid($dueDate))
            || ($reason !== null && Text::length($reason) > 500)
            || !is_array($allocations) || count($allocations) < 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Payment details are invalid.', 422);
        }
        if ($method === 'CASH' && $dueDate !== null) {
            // Cash collection follows the same due-date policy as other payment methods.
        }

        // Normalize the financial request, including allocation ordering, before checking an idempotency key.
        // Matching keys are replayable only when the original canonical payload matches exactly.
        $fingerprintAllocations = [];
        foreach ($allocations as $allocation) {
            if (!is_array($allocation)) {
                ApiResponse::error('VALIDATION_FAILED', 'Payment allocation is invalid.', 422);
            }
            $chargeId = filter_var($allocation['charge_id'] ?? null, FILTER_VALIDATE_INT);
            $chargeAmount = Money::parseCents($allocation['amount'] ?? null);
            if (!$chargeId || $chargeAmount === false || $chargeAmount < 1 || isset($fingerprintAllocations[$chargeId])) {
                ApiResponse::error('VALIDATION_FAILED', 'Payment allocation is invalid or duplicated.', 422);
            }
            $fingerprintAllocations[$chargeId] = $chargeAmount;
        }
        ksort($fingerprintAllocations, SORT_NUMERIC);
        // The ERP receipt number is issued by the server after the idempotency check. The printed receipt-book
        // number stays an optional cross-reference and is part of the request fingerprint instead.
        $receiptBookNumber = trim((string) ($body['receipt_book_number'] ?? ''));
        if ($receiptBookNumber === '') {
            $receiptBookNumber = null;
        } elseif (strlen($receiptBookNumber) > 60) {
            ApiResponse::error('VALIDATION_FAILED', 'Receipt book number must be 60 characters or fewer.', 422);
        }
        $fingerprint = hash('sha256', json_encode([
            'account_id' => $accountId,
            'amount_cents' => $amount,
            'payment_method' => $method,
            'reference_number' => $reference,
            'next_due_date' => $dueDate,
            'due_reason' => $reason,
            'receipt_book_number' => $receiptBookNumber,
            'allocations' => $fingerprintAllocations,
        ], JSON_THROW_ON_ERROR));

        $pdo = $this->db;
        $resolveRetry = static function () use ($pdo, $instituteId, $idempotency, $fingerprint, $accountId): ?array {
            $stmt = $pdo->prepare(
                'SELECT p.id, p.payment_number, p.student_fee_account_id, p.request_fingerprint, p.posting_balance,
                        r.receipt_number, r.receipt_book_number
                 FROM fee_payments p
                 LEFT JOIN fee_receipts r ON r.payment_id = p.id AND r.institute_id = p.institute_id
                 WHERE p.institute_id = ? AND p.idempotency_key = ? LIMIT 1'
            );
            $stmt->execute([$instituteId, $idempotency]);
            $existing = $stmt->fetch();
            if (!$existing) return null;
            if ((int) $existing['student_fee_account_id'] !== $accountId
                || !is_string($existing['request_fingerprint'])
                || !hash_equals($existing['request_fingerprint'], $fingerprint)) {
                ApiResponse::error('IDEMPOTENCY_CONFLICT', 'Idempotency key was already used for a different payment request.', 409);
            }
            if ($existing['posting_balance'] === null || $existing['receipt_number'] === null) {
                ApiResponse::error('IDEMPOTENCY_LEGACY_CONFLICT', 'The original payment result cannot be safely replayed.', 409);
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
            $account = $pdo->prepare("SELECT id, account_status, next_due_date FROM student_fee_accounts WHERE id = ? AND institute_id = ? FOR UPDATE");
            $account->execute([$accountId, $instituteId]);
            $accountRow = $account->fetch();
            $retry = $resolveRetry();
            if ($retry !== null) {
                $pdo->rollBack();
                ApiResponse::json($retry);
            }
            if (!$accountRow || $accountRow['account_status'] !== 'OPEN') {
                $pdo->rollBack();
                ApiResponse::error('FEE_ACCOUNT_CLOSED', 'Fee account is unavailable or closed.', 409);
            }

            $drawerId = null;
            if ($method === 'CASH') {
                $drawer = $pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id = ? AND opened_by = ? AND status = 'OPEN' FOR UPDATE");
                $drawer->execute([$instituteId, $session['user_id']]);
                $drawerId = $drawer->fetchColumn();
                if (!$drawerId) {
                    $pdo->rollBack();
                    ApiResponse::error('CASH_DRAWER_REQUIRED', 'Open a cash drawer before accepting cash.', 409);
                }
            }

            $normalized = [];
            $sum = 0;
            foreach ($allocations as $allocation) {
                if (!is_array($allocation)) throw new DomainException('Invalid payment allocation.');
                $chargeId = filter_var($allocation['charge_id'] ?? null, FILTER_VALIDATE_INT);
                $cents = Money::parseCents($allocation['amount'] ?? null);
                if (!$chargeId || $cents === false || $cents < 1 || isset($normalized[$chargeId])) {
                    throw new DomainException('Invalid payment allocation.');
                }
                $q = $pdo->prepare(
                    'SELECT c.amount, c.fee_head_id, c.fee_structure_id,
                        COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p
                            ON p.id = pa.fee_payment_id AND p.institute_id = pa.institute_id AND p.status = \'POSTED\'
                            WHERE pa.institute_id = c.institute_id AND pa.student_fee_charge_id = c.id), 0) AS paid,
                        COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w
                            ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = \'APPROVED\'
                            WHERE wa.institute_id = c.institute_id AND wa.student_fee_charge_id = c.id), 0) AS waived,
                        COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type = \'DEBIT\' THEN ad.amount ELSE -ad.amount END)
                            FROM student_fee_charge_adjustments ad
                            WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id
                              AND ad.status = \'APPROVED\'), 0) AS adjusted
                     FROM student_fee_charges c
                     WHERE c.id = ? AND c.institute_id = ? AND c.student_fee_account_id = ? FOR UPDATE'
                );
                $q->execute([$chargeId, $instituteId, $accountId]);
                $charge = $q->fetch();
                if (!$charge) throw new DomainException('Allocation charge does not belong to this account.');
                $outstanding = Money::parseCents((string) $charge['amount'])
                    - Money::parseCents((string) $charge['paid'])
                    - Money::parseCents((string) $charge['waived']) + Money::parseSignedCents((string) $charge['adjusted']);
                if ($cents > $outstanding) throw new DomainException('Allocation exceeds the unpaid charge balance.');
                $normalized[$chargeId] = [$cents, $charge];
                $sum += $cents;
            }
            if ($sum !== $amount) throw new DomainException('Payment allocations must equal the payment amount.');
            // Per-charge limits alone allow over-collection when another charge carries a credit: the payment may not
            // exceed the account's total outstanding (ledger balance before this payment).
            $owed = $pdo->prepare('SELECT COALESCE(SUM(debit_amount - credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?');
            $owed->execute([$instituteId, $accountId]);
            $owedCents = Money::parseSignedCents((string) $owed->fetchColumn());
            if ($amount > $owedCents) {
                throw new DomainException('Payment exceeds the account total outstanding of ' . Money::formatCents(max(0, $owedCents)) . '.');
            }

            $number = DocumentNumber::next($pdo, $instituteId, 'PAY');
            // The ERP receipt number is issued only now, after the idempotency check decided this is a new payment.
            $paymentDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $receiptNumber = DocumentNumber::nextReceipt($pdo, $instituteId, $paymentDate);
            $insert = $pdo->prepare(
                "INSERT INTO fee_payments (institute_id, student_fee_account_id, payment_number, idempotency_key, request_fingerprint, amount, payment_method, reference_number, payment_date, status, collected_by, cash_drawer_session_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), 'POSTED', ?, ?)"
            );
            $insert->execute([$instituteId, $accountId, $number, $idempotency, $fingerprint, Money::formatCents($amount), $method, $reference, $session['user_id'], $drawerId]);
            $paymentId = (int) $pdo->lastInsertId();
            $alloc = $pdo->prepare('INSERT INTO fee_payment_allocations (institute_id, fee_payment_id, student_fee_charge_id, student_fee_account_id, allocated_amount) VALUES (?, ?, ?, ?, ?)');
            $ledger = $pdo->prepare(
                "INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                 VALUES (?, ?, 'PAYMENT', 'PAYMENT', ?, 0, ?, UTC_TIMESTAMP(), ?)"
            );
            foreach ($normalized as $chargeId => [$cents, $charge]) {
                $alloc->execute([$instituteId, $paymentId, $chargeId, $accountId, Money::formatCents($cents)]);
            }
            $ledger->execute([$instituteId, $accountId, $paymentId, Money::formatCents($amount), $session['user_id']]);

            $receipt = $pdo->prepare(
                "INSERT INTO fee_receipts (institute_id, payment_id, student_fee_account_id, receipt_number, receipt_book_number, received_amount, payment_method, payment_reference, issued_at, issued_by, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, 'ISSUED')"
            );
            $receipt->execute([$instituteId, $paymentId, $accountId, $receiptNumber, $receiptBookNumber, Money::formatCents($amount), $method, $reference, $session['user_id']]);

            if ($drawerId) {
                $movement = $pdo->prepare(
                    "INSERT INTO cash_drawer_movements (institute_id, cash_drawer_session_id, movement_type, source_type, source_id, amount, created_by)
                     VALUES (?, ?, 'PAYMENT_IN', 'PAYMENT', ?, ?, ?)"
                );
                $movement->execute([$instituteId, $drawerId, $paymentId, Money::formatCents($amount), $session['user_id']]);
            }

            $balanceQuery = $pdo->prepare('SELECT COALESCE(SUM(debit_amount - credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ?');
            $balanceQuery->execute([$instituteId, $accountId]);
            $balance = Money::parseSignedCents((string) $balanceQuery->fetchColumn());
            $oldDue = $accountRow['next_due_date'];
            // A part payment keeps the current due date unless one is given. Moving an existing due date is the
            // Principal's standalone due-date change (fees.sensitive), so a payment cannot be used to postpone it.
            $nextDue = $balance <= 0 ? null : ($dueDate ?? $oldDue);
            if ($balance > 0 && $nextDue === null) {
                $pdo->rollBack();
                ApiResponse::error('NEXT_DUE_DATE_REQUIRED', 'Set the next due date for the remaining balance.', 422);
            }
            if ($balance > 0 && $oldDue !== null && $nextDue !== $oldDue
                && !$this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, 'fees.sensitive')) {
                $pdo->rollBack();
                ApiResponse::error('DUE_DATE_CHANGE_FORBIDDEN', "Only the Principal can change the due date. Leave it as {$oldDue} to record this payment.", 403);
            }
            if ($oldDue !== $nextDue) {
                $pdo->prepare('UPDATE student_fee_accounts SET next_due_date = ? WHERE id = ? AND institute_id = ?')->execute([$nextDue, $accountId, $instituteId]);
                $source = $balance <= 0 ? 'SETTLEMENT' : 'PAYMENT';
                $updateDue = $pdo->prepare('INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $updateDue->execute([$instituteId, $accountId, $paymentId, $oldDue, $nextDue, $source, $reason, $session['user_id']]);
            }
            $pdo->prepare('UPDATE fee_payments SET posting_balance = ? WHERE id = ? AND institute_id = ?')
                ->execute([Money::formatCents($balance), $paymentId, $instituteId]);
            $pdo->commit();
        } catch (DomainException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error('PAYMENT_VALIDATION_FAILED', $error->getMessage(), 422);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                // A same-key request on another account may race past its account lock.
                // The unique key resolves that race; read the winner after rolling back.
                $retry = $resolveRetry();
                if ($retry !== null) ApiResponse::json($retry);
                ApiResponse::error('PAYMENT_CONFLICT', 'Payment or receipt number already exists.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $paymentId, 'payment_number' => $number, 'receipt_number' => $receiptNumber, 'receipt_book_number' => $receiptBookNumber, 'balance' => Money::formatCents(max(0, $balance))], 201);
    }

    public function drawer(array $session, int $instituteId, string $action): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $pdo = $this->db;
        if ($action === 'open') {
            $body = $this->validatedBody();
            $opening = Money::parseCents($body['opening_balance'] ?? null);
            if ($opening === false) ApiResponse::error('VALIDATION_FAILED', 'Opening balance is invalid.', 422);
            $stmt = $pdo->prepare("INSERT INTO cash_drawer_sessions (institute_id, opened_by, opened_at, opening_balance, status) VALUES (?, ?, UTC_TIMESTAMP(), ?, 'OPEN')");
            try { $stmt->execute([$instituteId, $session['user_id'], Money::formatCents($opening)]); }
            catch (PDOException $error) {
                if ((string) $error->getCode() === '23000') ApiResponse::error('DRAWER_ALREADY_OPEN', 'A cash drawer is already open for this collector.', 409);
                throw $error;
            }
            ApiResponse::json(['id' => (int) $pdo->lastInsertId(), 'status' => 'OPEN'], 201);
        }

        $body = $this->validatedBody();
        $drawerId = filter_var($body['drawer_id'] ?? null, FILTER_VALIDATE_INT);
        $actual = Money::parseCents($body['actual_closing_balance'] ?? null);
        $note = isset($body['closing_note']) ? trim((string) $body['closing_note']) : null;
        if (!$drawerId || $actual === false || ($note !== null && strlen($note) > 65535)) {
            ApiResponse::error('VALIDATION_FAILED', 'Drawer closing details are invalid.', 422);
        }
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare("SELECT opening_balance FROM cash_drawer_sessions WHERE id = ? AND institute_id = ? AND opened_by = ? AND status = 'OPEN' FOR UPDATE");
            $query->execute([$drawerId, $instituteId, $session['user_id']]);
            $drawer = $query->fetch();
            if (!$drawer) {
                $pdo->rollBack();
                ApiResponse::error('DRAWER_NOT_OPEN', 'Open drawer was not found for this collector.', 404);
            }
            $movements = $pdo->prepare(
                "SELECT COALESCE(SUM(CASE WHEN movement_type IN ('PAYMENT_IN','ADJUSTMENT_IN') THEN amount ELSE -amount END),0)
                 FROM cash_drawer_movements WHERE institute_id = ? AND cash_drawer_session_id = ?"
            );
            $movements->execute([$instituteId, $drawerId]);
            $openingCents = Money::parseCents((string) $drawer['opening_balance']);
            $movementCents = Money::parseSignedCents((string) $movements->fetchColumn());
            if ($openingCents === false || $movementCents === false) {
                throw new RuntimeException('Invalid cash drawer balance.');
            }
            $expected = $openingCents + $movementCents;
            $difference = $actual - $expected;
            $close = $pdo->prepare(
                "UPDATE cash_drawer_sessions SET closed_by = ?, closed_at = UTC_TIMESTAMP(),
                 expected_closing_balance = ?, actual_closing_balance = ?, difference_amount = ?, closing_note = ?, status = 'CLOSED'
                 WHERE id = ? AND institute_id = ? AND status = 'OPEN'"
            );
            $close->execute([$session['user_id'], Money::formatCents($expected), Money::formatCents($actual), Money::formatCents($difference), $note, $drawerId, $instituteId]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'expected_closing_balance' => Money::formatCents($expected), 'difference_amount' => Money::formatCents($difference)]);
    }

    public function feeRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(fee-heads|fee-structures)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $id = (int) $m[1];
            if ($m[2] === 'fee-heads') {
                if ($method === 'GET') $this->feeHeads($session, $id);
                if ($method === 'POST') $this->createFeeHead($session, $id);
            }
            if ($m[2] === 'fee-structures') {
                if ($method === 'GET') $this->feeStructures($session, $id);
                if ($method === 'POST') $this->createFeeStructure($session, $id);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-structures/([1-9][0-9]*)/activate$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->activateFeeStructure($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/fee-account$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->feeAccount($session, (int) $m[1], (int) $m[2]);
            if ($method === 'POST') $this->openFeeAccount($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/payments$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->feePayment($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/cash-drawers/(open|close)$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->drawer($session, (int) $m[1], $m[2]);
        }
        return false;
    }
}
