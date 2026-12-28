<?php
declare(strict_types=1);

require_once __DIR__ . '/FeeApi.php';
require_once __DIR__ . '/LeaverFee.php';

final class FeeWorkflowApi extends ApiModule
{



    /**
     * All charge-changing workflows lock the account before assessing balances.
     * Payment posting uses the same account-row lock, serializing concurrent writes.
     */
    private function lockPostingAccount(int $instituteId, int $accountId, bool $allowClosed = false): array
    {
        $query = $this->db->prepare(
            'SELECT id, account_status, next_due_date, fee_structure_id FROM student_fee_accounts
             WHERE id = ? AND institute_id = ? FOR UPDATE'
        );
        $query->execute([$accountId, $instituteId]);
        $account = $query->fetch();
        if (!$account || (!$allowClosed && $account['account_status'] !== 'OPEN')) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error('FEE_ACCOUNT_UNAVAILABLE', 'The fee account is missing or closed.', 409);
        }
        return $account;
    }

    /** The Principal's reason for a decision: required to reject, optional to approve. */
    private function decisionReason(array $body, string $decision): ?string
    {
        $reason = trim((string) ($body['decision_reason'] ?? ''));
        if ($decision === 'REJECTED' && $reason === '') {
            ApiResponse::error('VALIDATION_FAILED', 'Give the reason for rejecting this request.', 422);
        }
        if (Text::length($reason) > 1000) {
            ApiResponse::error('VALIDATION_FAILED', 'The decision reason must be 1000 characters or fewer.', 422);
        }
        return $reason === '' ? null : $reason;
    }

    /** Locks an OPEN account row for a new request (adjustment, waiver) before its number is issued. */
    private function lockOpenAccountForRequest(int $instituteId, int $accountId, string $message): void
    {
        $query = $this->db->prepare("SELECT id FROM student_fee_accounts WHERE id = ? AND institute_id = ? AND account_status = 'OPEN' FOR UPDATE");
        $query->execute([$accountId, $instituteId]);
        if (!$query->fetchColumn()) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error('FEE_ACCOUNT_UNAVAILABLE', $message, 409);
        }
    }

    /**
     * Allocate a paid refund to the account's charge balances. A refund allocation adds back to a
     * charge's remaining amount (amount - posted paid - approved waived + approved adjusted + refunded),
     * so a payment reversed after a refund is still collectable against the charge. Paid refunds are
     * applied to overpaid (negative-remaining) charges oldest-first. Any residual goes to the oldest
     * charge, keeping the sum of charge remaining equal to the ledger balance.
     * Call inside the paying transaction after locking the fee-account row.
     */
    private function allocateRefundToCharges(int $instituteId, int $accountId, int $refundId, int $amountCents): void
    {
        $query = $this->db->prepare(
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
        $query->execute([$instituteId, $accountId]);
        $charges = $query->fetchAll();
        if ($charges === []) {
            throw new FeePostingException('REFUND_NOT_ALLOCATABLE', 'The refund cannot be allocated because the fee account has no charges.', 409);
        }
        $rows = [];
        $left = $amountCents;
        foreach ($charges as $charge) {
            if ($left <= 0) break;
            $remaining = Money::parseCents((string) $charge['amount'])
                - Money::parseCents((string) $charge['paid'])
                - Money::parseCents((string) $charge['waived'])
                + Money::parseSignedCents((string) $charge['adjusted'])
                + Money::parseCents((string) $charge['refunded']);
            if ($remaining < 0) {
                $take = min($left, -$remaining);
                $chargeId = (int) $charge['id'];
                $rows[$chargeId] = ($rows[$chargeId] ?? 0) + $take;
                $left -= $take;
            }
        }
        if ($left > 0) {
            $chargeId = (int) $charges[0]['id'];
            $rows[$chargeId] = ($rows[$chargeId] ?? 0) + $left;
        }
        $insert = $this->db->prepare(
            'INSERT INTO fee_refund_allocations
             (institute_id, fee_refund_id, student_fee_charge_id, student_fee_account_id, allocated_amount)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($rows as $chargeId => $cents) {
            $insert->execute([$instituteId, $refundId, $chargeId, $accountId, Money::formatCents($cents)]);
        }
    }

    /**
     * Call inside the posting transaction, after locking the fee-account row.
     * A new due date is required only when the resulting debit has no existing date.
     */
    private function reconcilePostingDue(
        int $instituteId,
        int $accountId,
        array $account,
        string $source,
        int $actorId,
        ?string $requestedDueDate = null,
        ?string $reason = null
    ): void {
        if ($requestedDueDate !== null && !DateValue::isValid($requestedDueDate)) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error('VALIDATION_FAILED', 'Next due date must be a valid YYYY-MM-DD date.', 422);
        }
        try {
            FeePosting::assertDueDateAllowed($this->db, $instituteId, $accountId, $requestedDueDate, $account['next_due_date']);
        } catch (FeePostingException $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), $error->status);
        }
        $statement = $this->db->prepare(
            'SELECT COALESCE(SUM(debit_amount-credit_amount),0) FROM student_fee_ledger_entries
             WHERE institute_id = ? AND student_fee_account_id = ?'
        );
        $statement->execute([$instituteId, $accountId]);
        $net = Money::parseSignedCents((string) $statement->fetchColumn());
        if ($net === false) {
            throw new RuntimeException('Invalid fee ledger balance.');
        }

        // Only the Principal (fees.sensitive) moves an existing due date; other postings keep it.
        if ($net > 0 && $account['next_due_date'] !== null && $requestedDueDate !== null && $requestedDueDate !== $account['next_due_date']
            && !$this->instituteAuthorizer->allows($actorId, $instituteId, 'fees.sensitive')) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error('DUE_DATE_CHANGE_FORBIDDEN', 'Only the Principal can change the due date. Leave it as ' . DateValue::display($account['next_due_date']) . '.', 403);
        }
        $nextDue = FeePosting::dueDateAfter($this->db, $instituteId, $accountId, $net, $requestedDueDate, $account['next_due_date']);
        if ($net > 0 && $nextDue === null) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error('NEXT_DUE_DATE_REQUIRED', 'Set a next due date for the outstanding balance.', 422);
        }

        // A reversed settlement can reopen a closed account without losing history.
        $status = $account['account_status'];
        if ($status === 'CLOSED' && $net > 0) {
            if ($source !== 'REVERSAL') {
                if ($this->db->inTransaction()) $this->db->rollBack();
                ApiResponse::error('FEE_ACCOUNT_CLOSED', 'The fee account must be open for this operation.', 409);
            }
            $status = 'OPEN';
        }
        // The full reason remains on the source record; keep the due history column within 500 characters.
        if ($reason !== null && Text::length($reason) > 500) {
            $reason = 'See original ' . strtolower($source) . ' record for the full reason.';
        }
        if ($nextDue !== $account['next_due_date'] || $status !== $account['account_status']) {
            $this->db->prepare(
                'UPDATE student_fee_accounts SET next_due_date = ?, account_status = ?
                 WHERE id = ? AND institute_id = ?'
            )->execute([$nextDue, $status, $accountId, $instituteId]);
            if ($nextDue !== $account['next_due_date']) {
                $this->db->prepare(
                    'INSERT INTO fee_due_updates
                     (institute_id, student_fee_account_id, previous_due_date, next_due_date, change_source, reason, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([$instituteId, $accountId, $account['next_due_date'], $nextDue, $source, $reason, $actorId]);
            }
        }
    }

    public function feeAdjustment(array $session, int $instituteId, string $action, ?int $adjustmentId = null): never
    {
        $this->security->csrfGuard($session);
        // Staff with daily fee duties request; the Principal (fees.approve) decides, as for waivers and refunds.
        $this->authorizeInstitute($session, $instituteId, $action === 'approve' ? 'fees.approve' : 'fees.manage');
        if ($action !== 'request') {
            $this->security->requireStepUp($session);
        }
        $pdo = $this->db;

        if ($action === 'request') {
            $body = $this->validatedBody();
            $accountId = filter_var($body['fee_account_id'] ?? null, FILTER_VALIDATE_INT);
            $chargeId = filter_var($body['charge_id'] ?? null, FILTER_VALIDATE_INT);
            $kind = $body['adjustment_type'] ?? '';
            $amount = Money::parseCents($body['amount'] ?? null);
            $reason = trim((string) ($body['reason'] ?? ''));
            if (!$accountId || !$chargeId
                || !in_array($kind, ['DEBIT','CREDIT'], true) || $amount === false || $amount < 1 || $reason === '' || Text::length($reason) > Text::MAX_REASON) {
                ApiResponse::error('VALIDATION_FAILED', 'Adjustment request is invalid.', 422);
            }
            $pdo->beginTransaction();
            try {
                $this->lockOpenAccountForRequest($instituteId, (int) $accountId, 'Only an open fee account can request an adjustment.');
                $number = DocumentNumber::next($pdo, $instituteId, 'ADJ');
                $stmt=$pdo->prepare('INSERT INTO student_fee_charge_adjustments (institute_id, student_fee_account_id, student_fee_charge_id, adjustment_number, adjustment_type, amount, reason, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$instituteId,$accountId,$chargeId,$number,$kind,Money::formatCents($amount),$reason,$session['user_id']]);
                $id = (int) $pdo->lastInsertId();
                $pdo->commit();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ((string)$e->getCode()==='23000') ApiResponse::error('ADJUSTMENT_CONFLICT','The charge does not belong to this fee account.',409);
                throw $e;
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            ApiResponse::json(['id'=>$id,'adjustment_number'=>$number,'status'=>'PENDING'],201);
        }

        $body=$this->validatedBody(); $decision=$body['decision']??'';
        $requestedDueDate = $body['next_due_date'] ?? null;
        if ($requestedDueDate !== null && !DateValue::isValid($requestedDueDate)) {
            ApiResponse::error('VALIDATION_FAILED', 'Next due date must be a valid YYYY-MM-DD date.', 422);
        }
        if(!in_array($decision,['APPROVED','REJECTED'],true)) ApiResponse::error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
        $decisionReason=$this->decisionReason($body,$decision);
        // Resolve the immutable account ID before starting the transaction. A plain
        // SELECT inside it would establish a repeatable-read snapshot before the
        // account lock, hiding postings committed while we wait for that lock.
        $lookup = $pdo->prepare(
            'SELECT student_fee_account_id FROM student_fee_charge_adjustments
             WHERE id = ? AND institute_id = ?'
        );
        $lookup->execute([$adjustmentId, $instituteId]);
        $accountId = $lookup->fetchColumn();
        if (!$accountId) {
            ApiResponse::error('ADJUSTMENT_NOT_PENDING', 'Adjustment was not found.', 409);
        }
        $pdo->beginTransaction();
        try{
            // Acquire the account lock first, matching payment posting lock order.
            $postingAccount = $decision === 'APPROVED'
                ? $this->lockPostingAccount($instituteId, (int)$accountId)
                : null;
            $q = $pdo->prepare(
                'SELECT * FROM student_fee_charge_adjustments
                 WHERE id = ? AND institute_id = ? AND student_fee_account_id = ? FOR UPDATE'
            );
            $q->execute([$adjustmentId, $instituteId, $accountId]);
            $a = $q->fetch();
            if (!$a || $a['status'] !== 'PENDING') {
                $pdo->rollBack();
                ApiResponse::error('ADJUSTMENT_NOT_PENDING', 'Adjustment was not found or is not pending.', 409);
            }
            if ($decision === 'APPROVED' && $a['not_started_fee']) {
                $result = $this->creditNotStartedFee($instituteId, (int) $accountId, $postingAccount, $a, $a['reason'], (int) $session['user_id'], $requestedDueDate);
                $pdo->commit();
                ApiResponse::json($result);
            }
            if($decision==='APPROVED' && $a['adjustment_type']==='CREDIT'){
                $balance=$pdo->prepare(
                    'SELECT c.amount,
                     COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w ON w.id=wa.fee_waiver_id AND w.institute_id=wa.institute_id AND w.status=\'APPROVED\' WHERE wa.institute_id=c.institute_id AND wa.student_fee_charge_id=c.id),0) AS waived,
                     COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type=\'DEBIT\' THEN ad.amount ELSE -ad.amount END) FROM student_fee_charge_adjustments ad WHERE ad.institute_id=c.institute_id AND ad.student_fee_charge_id=c.id AND ad.status=\'APPROVED\'),0) AS adjusted
                     FROM student_fee_charges c WHERE c.id=? AND c.institute_id=? AND c.student_fee_account_id=? FOR UPDATE'
                );
                $balance->execute([$a['student_fee_charge_id'],$instituteId,$a['student_fee_account_id']]);$charge=$balance->fetch();
                // A credit adjustment corrects the assessed charge. Validate it against
                // the charge liability before payments so a correction after collection
                // can create refundable account credit for any amount already paid above
                // the corrected liability.
                // Refund allocations are deliberately not added to this cap: a refund returns
                // the trainee's own overpayment and must not raise the amount a credit
                // adjustment may forgive (otherwise repeated credit/refund cycles over-credit).
                $correctableLiability=Money::parseCents($charge['amount'])-Money::parseCents($charge['waived'])+Money::parseSignedCents((string)$charge['adjusted']);
                if(Money::parseCents($a['amount'])>$correctableLiability){$pdo->rollBack();ApiResponse::error('ADJUSTMENT_EXCEEDS_BALANCE','Credit adjustment exceeds the remaining assessed charge amount.',409);}
            }
            $approvedBy=(int)$session['user_id'];
            $upd=$pdo->prepare('UPDATE student_fee_charge_adjustments SET status=?, decision_reason=?, approved_by=?, approved_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?');
            $upd->execute([$decision,$decisionReason,$approvedBy,$adjustmentId,$instituteId]);
            if($decision==='APPROVED'){
                $this->feeLedgerWriter->post($instituteId,(int)$a['student_fee_account_id'],'ADJUSTMENT','ADJUSTMENT',$adjustmentId,
                    $a['adjustment_type']==='DEBIT'?Money::parseCents($a['amount']):0,
                    $a['adjustment_type']==='CREDIT'?Money::parseCents($a['amount']):0,
                    (int)$session['user_id']);
                $this->reconcilePostingDue(
                    $instituteId, (int)$a['student_fee_account_id'], $postingAccount,
                    'ADJUSTMENT', (int)$session['user_id'],
                    // A credit correction can leave an outstanding balance just like a new debit. When the
                    // account has no due date yet (a freshly opened account), the approval must be able to
                    // supply one; reconcilePostingDue still requires it only when a balance remains.
                    $requestedDueDate,
                    $a['reason']
                );
            }
            $this->audit((int) $session['user_id'], null, $instituteId, "FEE_ADJUSTMENT_{$decision}", 'SUCCESS', 'fee_adjustment', $adjustmentId);
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        ApiResponse::json(['ok'=>true,'status'=>$decision]);
    }

    /** A one-off charge outside the fee structure: staff request it, the Principal approves or rejects it. */
    public function extraCharge(array $session, int $instituteId, string $action, ?int $extraChargeId = null): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, $action === 'approve' ? 'fees.approve' : 'fees.manage');
        if ($action !== 'request') {
            $this->security->requireStepUp($session);
        }
        $pdo = $this->db;

        if ($action === 'request') {
            $body = $this->validatedBody();
            $accountId = filter_var($body['fee_account_id'] ?? null, FILTER_VALIDATE_INT);
            $headId = filter_var($body['fee_head_id'] ?? null, FILTER_VALIDATE_INT);
            $amount = Money::parseCents($body['amount'] ?? null);
            $description = is_scalar($body['description'] ?? null) ? trim((string) $body['description']) : '';
            $reason = is_scalar($body['reason'] ?? null) ? trim((string) $body['reason']) : '';
            if (!$accountId || !$headId || $amount === false || $amount < 1
                || $description === '' || Text::length($description) > 255
                || $reason === '' || Text::length($reason) > Text::MAX_REASON) {
                ApiResponse::error('VALIDATION_FAILED', 'Extra charge request is invalid.', 422);
            }
            $pdo->beginTransaction();
            try {
                $this->lockOpenAccountForRequest($instituteId, (int) $accountId, 'Only an open fee account can request an extra charge.');
                $head = $pdo->prepare("SELECT id FROM fee_heads WHERE id = ? AND institute_id = ? AND global_fee_head_id IS NULL AND status = 'ACTIVE'");
                $head->execute([$headId, $instituteId]);
                if (!$head->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('VALIDATION_FAILED', 'Choose an active additional fee head of this institute for the extra charge.', 422);
                }
                $number = DocumentNumber::next($pdo, $instituteId, 'EXT');
                $pdo->prepare(
                    'INSERT INTO fee_extra_charges (institute_id, student_fee_account_id, fee_head_id, extra_charge_number, description, amount, reason, requested_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$instituteId, $accountId, $headId, $number, $description, Money::formatCents($amount), $reason, $session['user_id']]);
                $id = (int) $pdo->lastInsertId();
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            ApiResponse::json(['id' => $id, 'extra_charge_number' => $number, 'status' => 'PENDING',
                'message' => "Extra charge {$number} sent to the Principal. The account is charged only after approval."], 201);
        }

        $body = $this->validatedBody();
        $decision = $body['decision'] ?? '';
        if (!in_array($decision, ['APPROVED', 'REJECTED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Decision must be APPROVED or REJECTED.', 422);
        }
        $requestedDueDate = $body['next_due_date'] ?? null;
        if ($requestedDueDate === '') $requestedDueDate = null;
        if ($requestedDueDate !== null && !DateValue::isValid($requestedDueDate)) {
            ApiResponse::error('VALIDATION_FAILED', 'Next due date must be a valid YYYY-MM-DD date.', 422);
        }
        $decisionReason = $this->decisionReason($body, $decision);
        // Resolve the immutable account ID before starting the transaction. A plain SELECT inside it would
        // establish a repeatable-read snapshot before the account lock, hiding postings committed while we wait.
        $lookup = $pdo->prepare('SELECT student_fee_account_id FROM fee_extra_charges WHERE id = ? AND institute_id = ?');
        $lookup->execute([$extraChargeId, $instituteId]);
        $accountId = $lookup->fetchColumn();
        if (!$accountId) {
            ApiResponse::error('EXTRA_CHARGE_NOT_PENDING', 'Extra charge was not found.', 409);
        }
        $pdo->beginTransaction();
        try {
            $postingAccount = $decision === 'APPROVED'
                ? $this->lockPostingAccount($instituteId, (int) $accountId)
                : null;
            $q = $pdo->prepare(
                'SELECT * FROM fee_extra_charges
                 WHERE id = ? AND institute_id = ? AND student_fee_account_id = ? FOR UPDATE'
            );
            $q->execute([$extraChargeId, $instituteId, $accountId]);
            $request = $q->fetch();
            if (!$request || $request['status'] !== 'PENDING') {
                $pdo->rollBack();
                ApiResponse::error('EXTRA_CHARGE_NOT_PENDING', 'Extra charge was not found or is not pending.', 409);
            }
            $actor = (int) $session['user_id'];
            $chargeId = null;
            if ($decision === 'APPROVED') {
                // The head was active when requested; it must still be an active additional head when posted.
                $head = $pdo->prepare("SELECT id FROM fee_heads WHERE id = ? AND institute_id = ? AND global_fee_head_id IS NULL AND status = 'ACTIVE'");
                $head->execute([$request['fee_head_id'], $instituteId]);
                if (!$head->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('FEE_HEAD_UNAVAILABLE', 'The fee head is no longer an active additional fee head. Reject this request and create a new one.', 409);
                }
                $cents = Money::parseCents((string) $request['amount']);
                $insert = $pdo->prepare(
                    'INSERT INTO student_fee_charges (institute_id, student_fee_account_id, fee_head_id, source_structure_item_id, fee_structure_id, description, amount, charged_at, created_by)
                     VALUES (?, ?, ?, NULL, ?, ?, ?, UTC_TIMESTAMP(), ?)'
                );
                $insert->execute([$instituteId, $accountId, $request['fee_head_id'], $postingAccount['fee_structure_id'], $request['description'], Money::formatCents($cents), $actor]);
                $chargeId = (int) $pdo->lastInsertId();
                $pdo->prepare(
                    "UPDATE fee_extra_charges
                     SET status = 'APPROVED', decision_reason = ?, approved_by = ?, approved_at = UTC_TIMESTAMP(), student_fee_charge_id = ?
                     WHERE id = ? AND institute_id = ?"
                )->execute([$decisionReason, $actor, $chargeId, $extraChargeId, $instituteId]);
                $this->feeLedgerWriter->post($instituteId, (int) $accountId, 'CHARGE', 'CHARGE', $chargeId, $cents, 0, $actor);
                $this->reconcilePostingDue($instituteId, (int) $accountId, $postingAccount, 'EXTRA_CHARGE', $actor, $requestedDueDate, $request['reason']);
            } else {
                $pdo->prepare(
                    "UPDATE fee_extra_charges
                     SET status = 'REJECTED', decision_reason = ?, approved_by = ?, approved_at = UTC_TIMESTAMP()
                     WHERE id = ? AND institute_id = ?"
                )->execute([$decisionReason, $actor, $extraChargeId, $instituteId]);
            }
            $this->audit($actor, null, $instituteId, "FEE_EXTRA_CHARGE_{$decision}", 'SUCCESS', 'fee_extra_charge', $extraChargeId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => $decision, 'student_fee_charge_id' => $chargeId]);
    }

    /** The Principal removes the fee of the course years that had not started when the trainee left; a waiting request is settled with it. */
    public function removeNotStartedFee(array $session, int $instituteId, int $accountId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.approve');
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        $reason = $this->leaverReason($body);
        $actor = (int) $session['user_id'];
        $this->db->beginTransaction();
        try {
            $account = $this->lockPostingAccount($instituteId, $accountId);
            $request = $this->waitingLeaverRequest($instituteId, $accountId);
            $result = $this->creditNotStartedFee($instituteId, $accountId, $account, $request, $reason, $actor, $body['next_due_date'] ?? null);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        ApiResponse::json($result);
    }

    /** Staff ask for the same; the request waits in Charge adjustments and changes no balance until the Principal approves it. */
    public function requestNotStartedFeeRemoval(array $session, int $instituteId, int $accountId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $reason = $this->leaverReason($this->validatedBody());
        $pdo = $this->db;
        $actor = (int) $session['user_id'];
        $pdo->beginTransaction();
        try {
            $this->lockOpenAccountForRequest($instituteId, $accountId, 'Only an open fee account can request this.');
            if ($this->waitingLeaverRequest($instituteId, $accountId)) {
                $pdo->rollBack();
                ApiResponse::error('FEE_REMOVAL_ALREADY_REQUESTED', 'A request for this trainee is already waiting for the Principal.', 409);
            }
            $charges = $this->leaverCharges($instituteId, $accountId);
            $number = DocumentNumber::next($pdo, $instituteId, 'ADJ');
            $amount = Money::formatCents(array_sum($charges));
            $pdo->prepare(
                "INSERT INTO student_fee_charge_adjustments (institute_id, student_fee_account_id, student_fee_charge_id, adjustment_number, adjustment_type, amount, not_started_fee, reason, requested_by)
                 VALUES (?, ?, ?, ?, 'CREDIT', ?, 1, ?, ?)"
            )->execute([$instituteId, $accountId, array_key_first($charges), $number, $amount, $reason, $actor]);
            $id = (int) $pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $id, 'adjustment_number' => $number, 'amount' => $amount, 'status' => 'PENDING',
            'message' => "Request {$number} sent to the Principal. The fee stays until it is approved."], 201);
    }

    private function leaverReason(array $body): string
    {
        $reason = is_scalar($body['reason'] ?? null) ? trim((string) $body['reason']) : '';
        if ($reason === '' || Text::length($reason) > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Give a reason of up to 500 characters.', 422);
        }
        return $reason;
    }

    /** Call after locking the fee-account row. */
    private function waitingLeaverRequest(int $instituteId, int $accountId): ?array
    {
        $query = $this->db->prepare(
            "SELECT * FROM student_fee_charge_adjustments
             WHERE institute_id = ? AND student_fee_account_id = ? AND not_started_fee = 1 AND status = 'PENDING' FOR UPDATE"
        );
        $query->execute([$instituteId, $accountId]);
        return $query->fetch() ?: null;
    }

    /** Charge id => cents to remove; refuses the call when there are none. @return array<int, int> */
    private function leaverCharges(int $instituteId, int $accountId): array
    {
        $charges = LeaverFee::charges($this->db, $instituteId, $accountId);
        if ($charges) return $charges;
        $this->db->rollBack();
        if ($charges === null) {
            ApiResponse::error('TRAINEE_NOT_LEFT', 'This is only for a trainee whose enrollment is withdrawn or cancelled.', 409);
        }
        ApiResponse::error('NO_FEE_TO_REMOVE', 'There is no fee of a course year that had not started.', 409);
    }

    /**
     * An approved credit adjustment per charge, at the amounts of this moment. What was already paid for them becomes credit,
     * returned by the usual refund. A request ($request) becomes the first of these rows, the others keep its requester.
     * Call inside the posting transaction, after locking the fee-account row.
     */
    private function creditNotStartedFee(int $instituteId, int $accountId, array $account, ?array $request, string $reason, int $actor, mixed $nextDueDate): array
    {
        $pdo = $this->db;
        $charges = $this->leaverCharges($instituteId, $accountId);
        // A waiver still waiting was worked out on the fee of the whole course.
        $waiting = $pdo->prepare("SELECT id FROM fee_waivers WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'PENDING' FOR UPDATE");
        $waiting->execute([$instituteId, $accountId]);
        $waivers = $waiting->fetchAll(PDO::FETCH_COLUMN);
        $reject = $pdo->prepare("UPDATE fee_waivers SET status = 'REJECTED', decision_reason = ?, approved_by = ?, approved_at = UTC_TIMESTAMP() WHERE id = ? AND institute_id = ?");
        foreach ($waivers as $waiverId) {
            $reject->execute(['The trainee has left the course.', $actor, $waiverId, $instituteId]);
            $this->audit($actor, null, $instituteId, 'FEE_WAIVER_REJECTED', 'SUCCESS', 'fee_waiver', (int) $waiverId);
        }
        $insert = $pdo->prepare(
            "INSERT INTO student_fee_charge_adjustments (institute_id, student_fee_account_id, student_fee_charge_id, adjustment_number, adjustment_type, amount, not_started_fee, reason, status, requested_by, approved_by, approved_at)
             VALUES (?, ?, ?, ?, 'CREDIT', ?, 1, ?, 'APPROVED', ?, ?, UTC_TIMESTAMP())"
        );
        $approve = $pdo->prepare(
            "UPDATE student_fee_charge_adjustments SET status = 'APPROVED', student_fee_charge_id = ?, amount = ?, approved_by = ?, approved_at = UTC_TIMESTAMP()
             WHERE id = ? AND institute_id = ?"
        );
        $requestedBy = (int) ($request['requested_by'] ?? $actor);
        foreach ($charges as $chargeId => $cents) {
            if ($request) {
                $adjustmentId = (int) $request['id'];
                $approve->execute([$chargeId, Money::formatCents($cents), $actor, $adjustmentId, $instituteId]);
                $reason = $request['reason'];
                $request = null;
            } else {
                $insert->execute([$instituteId, $accountId, $chargeId, DocumentNumber::next($pdo, $instituteId, 'ADJ'), Money::formatCents($cents), $reason, $requestedBy, $actor]);
                $adjustmentId = (int) $pdo->lastInsertId();
            }
            $this->feeLedgerWriter->post($instituteId, $accountId, 'ADJUSTMENT', 'ADJUSTMENT', $adjustmentId, 0, $cents, $actor);
            $this->audit($actor, null, $instituteId, 'FEE_ADJUSTMENT_APPROVED', 'SUCCESS', 'fee_adjustment', $adjustmentId);
        }
        $this->reconcilePostingDue($instituteId, $accountId, $account, 'ADJUSTMENT', $actor, $nextDueDate, $reason);
        $removed = Money::formatCents(array_sum($charges));
        $shown = Money::display(array_sum($charges));
        return ['status' => 'APPROVED', 'removed' => $removed, 'rejected_waivers' => count($waivers),
            'message' => "{$shown} removed: the fee of the course year that had not started." . ($waivers ? ' The waiting waiver request is rejected.' : '')];
    }

    public function waiver(array $session, int $instituteId, string $action, ?int $waiverId=null): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session,$instituteId,$action==='approve'?'fees.approve':'fees.manage');
        if($action!=='request'){
            $this->security->requireStepUp($session);
        }
        $pdo=$this->db;
        if($action==='request'){
            $body=$this->validatedBody();$accountId=filter_var($body['fee_account_id']??null,FILTER_VALIDATE_INT);
            if(!$accountId)ApiResponse::error('VALIDATION_FAILED','Waiver request is invalid.',422);
            try {
                $result=(new FeePosting($this->db,$this->auditLogger))->requestWaiver(
                    $instituteId,(int)$session['user_id'],(int)$accountId,$body['amount']??null,
                    is_scalar($body['reason']??'')?(string)($body['reason']??''):'',
                    array_intersect_key($body,['percent'=>1,'charge_scope'=>1,'course_year'=>1,'fee_concession_id'=>1])
                );
            } catch (FeePostingException $error) {
                ApiResponse::error($error->errorCode,$error->getMessage(),$error->status);
            }
            ApiResponse::json($result,201);
        }
        $body=$this->validatedBody();$decision=$body['decision']??'';
        if(!in_array($decision,['APPROVED','REJECTED'],true))ApiResponse::error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
        if(($body['next_due_date']??null)!==null&&!DateValue::isValid($body['next_due_date']))ApiResponse::error('VALIDATION_FAILED','Next due date must be a valid YYYY-MM-DD date.',422);
        $decisionReason=$this->decisionReason($body,$decision);
        // Find the account before the transaction. A plain read inside it would fix the REPEATABLE READ snapshot before
        // the account lock is granted, and a payment saved while this approval waits would be missing from the balance.
        $lookup=$pdo->prepare('SELECT student_fee_account_id FROM fee_waivers WHERE id=? AND institute_id=?');
        $lookup->execute([$waiverId,$instituteId]);$accountId=(int)$lookup->fetchColumn();
        if($accountId<1)ApiResponse::error('WAIVER_NOT_PENDING','Waiver was not found or is not pending.',409);
        $pdo->beginTransaction();
        try{
            // Lock ordering: always take the fee account before the waiver, matching payment/adjustment
            // and reversal workflows so concurrent approval and payment cannot deadlock.
            $postingAccount = $decision === 'APPROVED'
                ? $this->lockPostingAccount($instituteId, $accountId)
                : null;
            $q=$pdo->prepare('SELECT * FROM fee_waivers WHERE id=? AND institute_id=? FOR UPDATE');$q->execute([$waiverId,$instituteId]);$w=$q->fetch();
            if(!$w||$w['status']!=='PENDING'||(int)$w['student_fee_account_id']!==$accountId){ $pdo->rollBack();ApiResponse::error('WAIVER_NOT_PENDING','Waiver was not found or is not pending.',409);}
            $waiveCents=Money::parseCents($w['amount']);
            if($decision==='APPROVED'){
                // Earlier requests keep the part they reserved when they were accepted. Passing those still waiting
                // makes approval order immaterial: a later request cannot consume the earlier request's fee first.
                $earlier = $pdo->prepare(
                    "SELECT amount, charge_scope, course_year FROM fee_waivers
                     WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'PENDING' AND id < ? ORDER BY id"
                );
                $earlier->execute([$instituteId, (int)$w['student_fee_account_id'], $waiverId]);
                try { $items=FeePosting::waiverSplit($pdo,$instituteId,(int)$w['student_fee_account_id'],$waiveCents,$earlier->fetchAll(),$w['charge_scope'],$w['course_year']===null?null:(int)$w['course_year'],true); }
                catch(FeePostingException $error){ throw new DomainException($error->getMessage()); }
                $pdo->prepare("UPDATE fee_waivers SET status='APPROVED',decision_reason=?,approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?")->execute([$decisionReason,$session['user_id'],$waiverId,$instituteId]);
                $insert=$pdo->prepare('INSERT INTO fee_waiver_allocations (institute_id,fee_waiver_id,student_fee_charge_id,student_fee_account_id,allocated_amount) VALUES (?,?,?,?,?)');
                foreach($items as $cid=>$money)$insert->execute([$instituteId,$waiverId,$cid,$w['student_fee_account_id'],Money::formatCents($money)]);
                $this->feeLedgerWriter->post($instituteId,(int)$w['student_fee_account_id'],'WAIVER','WAIVER',$waiverId,0,$waiveCents,(int)$session['user_id']);
                $this->reconcilePostingDue(
                    $instituteId, (int)$w['student_fee_account_id'], $postingAccount,
                    'WAIVER', (int)$session['user_id'], $body['next_due_date'] ?? null, $w['reason']
                );
            }else $pdo->prepare("UPDATE fee_waivers SET status='REJECTED',decision_reason=?,approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?")->execute([$decisionReason,$session['user_id'],$waiverId,$instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, "FEE_WAIVER_{$decision}", 'SUCCESS', 'fee_waiver', $waiverId);
            $pdo->commit();
        }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();ApiResponse::error('WAIVER_VALIDATION_FAILED',$e->getMessage(),422);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        ApiResponse::json(['ok'=>true,'status'=>$decision]);
    }

    public function refund(array $session,int $instituteId,string $action,?int $refundId=null):never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session,$instituteId,in_array($action,['approve','cancel'],true)?'fees.approve':'fees.manage');
        if($action!=='request'&&$action!=='cancel'){
            $this->security->requireStepUp($session);
        }
        $pdo=$this->db;
        if($action==='request'){
            $body=$this->validatedBody();$accountId=filter_var($body['fee_account_id']??null,FILTER_VALIDATE_INT);
            if(!$accountId)ApiResponse::error('VALIDATION_FAILED','Refund request is invalid.',422);
            try {
                $result=(new FeePosting($this->db,$this->auditLogger))->requestRefund(
                    $instituteId,(int)$session['user_id'],(int)$accountId,$body['amount']??null,
                    (string)($body['refund_method']??''),
                    isset($body['reference_number'])?(string)$body['reference_number']:null,
                    (string)($body['reason']??'')
                );
            } catch (FeePostingException $error) {
                ApiResponse::error($error->errorCode,$error->getMessage(),$error->status);
            }
            ApiResponse::json($result,201);
        }
        if($action==='cancel'){
            $body=$this->validatedBody();$reason=trim((string)($body['reason']??''));
            if($reason===''||Text::length($reason)>Text::MAX_REASON)ApiResponse::error('VALIDATION_FAILED','A cancellation reason of up to 2000 characters is required.',422);
            $pdo->beginTransaction();
            try{
                $q=$pdo->prepare('SELECT status FROM fee_refunds WHERE id=? AND institute_id=? FOR UPDATE');$q->execute([$refundId,$instituteId]);$status=$q->fetchColumn();
                if(!$status||!in_array($status,['PENDING','APPROVED'],true)){$pdo->rollBack();ApiResponse::error('REFUND_NOT_CANCELLABLE','Refund was not found in a cancellable state.',409);}
                $upd=$pdo->prepare("UPDATE fee_refunds SET status='CANCELLED',cancelled_reason=?,cancelled_by=?,cancelled_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=? AND status IN ('PENDING','APPROVED')");
                $upd->execute([$reason,$session['user_id'],$refundId,$instituteId]);
                if($upd->rowCount()!==1){$pdo->rollBack();ApiResponse::error('REFUND_NOT_CANCELLABLE','Refund changed before cancellation.',409);}
                $this->audit((int)$session['user_id'],null,$instituteId,'FEE_REFUND_CANCELLED','SUCCESS', 'fee_refund', $refundId);
                $pdo->commit();
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            ApiResponse::json(['ok'=>true,'status'=>'CANCELLED']);
        }
        $body=$this->validatedBody();$decision=$body['decision']??'';
        if($action==='approve'&&!in_array($decision,['APPROVED','REJECTED'],true))ApiResponse::error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
        $decisionReason=$action==='approve'?$this->decisionReason($body,$decision):null;
        $reference=is_scalar($body['reference_number']??null)?trim((string)$body['reference_number']):'';
        if(Text::length($reference)>100)ApiResponse::error('VALIDATION_FAILED','The transaction number can have up to 100 characters.',422);
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT * FROM fee_refunds WHERE id=? AND institute_id=? FOR UPDATE');$q->execute([$refundId,$instituteId]);$r=$q->fetch();
            $expected=$action==='approve'?'PENDING':'APPROVED';
            if(!$r||$r['status']!==$expected){$pdo->rollBack();ApiResponse::error('REFUND_STATE_INVALID','Refund was not found in the expected state.',409);}
            if($action==='approve'){
                $pdo->prepare('UPDATE fee_refunds SET status=?,decision_reason=?,approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?')->execute([$decision,$decisionReason,$session['user_id'],$refundId,$instituteId]);
            }else{
                $account=$pdo->prepare('SELECT id FROM student_fee_accounts WHERE id=? AND institute_id=? FOR UPDATE');$account->execute([$r['student_fee_account_id'],$instituteId]);
                $balance=$pdo->prepare('SELECT SUM(debit_amount-credit_amount) FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=?');$balance->execute([$instituteId,$r['student_fee_account_id']]);$net=Money::parseSignedCents((string)$balance->fetchColumn());
                $reserved=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM fee_refunds WHERE institute_id=? AND student_fee_account_id=? AND id<>? AND status IN ('PENDING','APPROVED')");$reserved->execute([$instituteId,$r['student_fee_account_id'],$refundId]);
                if(Money::parseCents($r['amount']) > max(0,-$net-Money::parseCents((string)$reserved->fetchColumn()))){$pdo->rollBack();ApiResponse::error('REFUND_CREDIT_CHANGED','Available credit changed before payout.',409);}
                // The transaction number exists only once the money is sent, so a request without one gives it here.
                $reference=$reference!==''?$reference:trim((string)$r['reference_number']);
                if($reference===''&&in_array($r['refund_method'],['UPI','BANK_TRANSFER'],true)){$pdo->rollBack();ApiResponse::error('REFUND_REFERENCE_REQUIRED','Enter the transaction number of the refund.',422);}
                $drawerId=null;
                if($r['refund_method']==='CASH'){
                    $d=$pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id=? AND opened_by=? AND status='OPEN' FOR UPDATE");$d->execute([$instituteId,$session['user_id']]);$drawerId=$d->fetchColumn();
                    if(!$drawerId){$pdo->rollBack();ApiResponse::error('CASH_DRAWER_REQUIRED','Open a cash drawer before paying a cash refund.',409);}
                    CashDrawer::requirePayoutCapacity($pdo, $instituteId, (int) $drawerId, Money::parseCents($r['amount']),
                        'Cash drawer balance is too low to pay this refund.');
                }
                $pdo->prepare("UPDATE fee_refunds SET status='PAID',paid_by=?,refunded_at=UTC_TIMESTAMP(),cash_drawer_session_id=?,reference_number=? WHERE id=? AND institute_id=?")->execute([$session['user_id'],$drawerId,$reference===''?null:$reference,$refundId,$instituteId]);
                $amountCents=Money::parseCents($r['amount']);
                $this->feeLedgerWriter->post($instituteId,(int)$r['student_fee_account_id'],'REFUND','REFUND',$refundId,$amountCents,0,(int)$session['user_id']);
                $this->allocateRefundToCharges($instituteId, (int)$r['student_fee_account_id'], $refundId, $amountCents);
                if($drawerId){$movement=$pdo->prepare("INSERT INTO cash_drawer_movements (institute_id,cash_drawer_session_id,movement_type,source_type,source_id,amount,created_by) VALUES (?,?,'REFUND_OUT','REFUND',?,?,?)");$movement->execute([$instituteId,$drawerId,$refundId,$r['amount'],$session['user_id']]);}
            }
            $this->audit((int) $session['user_id'], null, $instituteId, $action === 'approve' ? "FEE_REFUND_{$decision}" : 'FEE_REFUND_PAID', 'SUCCESS', 'fee_refund', $refundId);
            $pdo->commit();
        }catch(FeePostingException $e){if($pdo->inTransaction())$pdo->rollBack();ApiResponse::error($e->errorCode,$e->getMessage(),$e->status);}
        catch(CashDrawerException $e){if($pdo->inTransaction())$pdo->rollBack();ApiResponse::error($e->errorCode,$e->getMessage(),$e->status);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        ApiResponse::json(['ok'=>true,'status'=>$action==='approve'?$decision:'PAID']);
    }

    public function reversal(array $session,int $instituteId,string $action,?int $reversalId=null):never
    {
        $this->security->csrfGuard($session);$this->authorizeInstitute($session,$instituteId,in_array($action,['approve','cancel'],true)?'fees.approve':'fees.manage');if(in_array($action,['approve','execute'],true)){$this->security->requireStepUp($session);}$pdo=$this->db;
        if($action==='request'){
            $body=$this->validatedBody();$paymentId=filter_var($body['payment_id']??null,FILTER_VALIDATE_INT);$reason=trim((string)($body['reason']??''));
            if(!$paymentId||$reason===''||Text::length($reason)>Text::MAX_REASON)ApiResponse::error('VALIDATION_FAILED','Reversal request is invalid.',422);
            $pdo->beginTransaction();
            try {
                $payment=$pdo->prepare("SELECT student_fee_account_id FROM fee_payments WHERE id=? AND institute_id=? AND status='POSTED'");
                $payment->execute([$paymentId,$instituteId]);$accountId=$payment->fetchColumn();
                if(!$accountId){$pdo->rollBack();ApiResponse::error('PAYMENT_NOT_REVERSIBLE','Posted payment was not found.',404);}
                // Same lock order as payment posting: the account row, then the number series.
                $this->lockPostingAccount($instituteId,(int)$accountId,true);
                $number = DocumentNumber::next($pdo, $instituteId, 'REV');
                // Locking read after the institute lock, so it sees a request committed while this one waited.
                $open=$pdo->prepare("SELECT reversal_number FROM fee_payment_reversals WHERE institute_id=? AND original_payment_id=? AND status IN ('PENDING','APPROVED') LIMIT 1 FOR UPDATE");
                $open->execute([$instituteId,$paymentId]);$openNumber=$open->fetchColumn();
                if($openNumber){$pdo->rollBack();ApiResponse::error('REVERSAL_ALREADY_REQUESTED',"Reversal {$openNumber} is already open for this payment. Execute or cancel it first.",409);}
                $stmt=$pdo->prepare("INSERT INTO fee_payment_reversals (institute_id,original_payment_id,reversal_number,reason,requested_by) SELECT ?,id,?,?,? FROM fee_payments WHERE id=? AND institute_id=? AND status='POSTED'");
                $stmt->execute([$instituteId,$number,$reason,$session['user_id'],$paymentId,$instituteId]);
                if($stmt->rowCount()!==1){$pdo->rollBack();ApiResponse::error('PAYMENT_NOT_REVERSIBLE','Posted payment was not found.',404);}
                $id=(int)$pdo->lastInsertId();
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            ApiResponse::json(['id'=>$id,'reversal_number'=>$number,'status'=>'PENDING'],201);
        }
        if($action==='cancel'){
            $body=$this->validatedBody();$reason=trim((string)($body['reason']??''));
            if($reason===''||Text::length($reason)>Text::MAX_REASON)ApiResponse::error('VALIDATION_FAILED','A cancellation reason of up to 2000 characters is required.',422);
            $pdo->beginTransaction();
            try{
                $q=$pdo->prepare('SELECT status FROM fee_payment_reversals WHERE id=? AND institute_id=? FOR UPDATE');$q->execute([$reversalId,$instituteId]);$status=$q->fetchColumn();
                if(!$status||!in_array($status,['PENDING','APPROVED'],true)){$pdo->rollBack();ApiResponse::error('REVERSAL_NOT_CANCELLABLE','Reversal was not found in a cancellable state.',409);}
                $upd=$pdo->prepare("UPDATE fee_payment_reversals SET status='CANCELLED',cancelled_reason=?,cancelled_by=?,cancelled_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=? AND status IN ('PENDING','APPROVED')");
                $upd->execute([$reason,$session['user_id'],$reversalId,$instituteId]);
                if($upd->rowCount()!==1){$pdo->rollBack();ApiResponse::error('REVERSAL_NOT_CANCELLABLE','Reversal changed before cancellation.',409);}
                $this->audit((int)$session['user_id'],null,$instituteId,'FEE_REVERSAL_CANCELLED','SUCCESS', 'fee_reversal', $reversalId);
                $pdo->commit();
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            ApiResponse::json(['ok'=>true,'status'=>'CANCELLED']);
        }
        $body=$this->validatedBody();$decision=$body['decision']??'';
        $requestedDueDate = $body['next_due_date'] ?? null;
        if ($requestedDueDate !== null && !DateValue::isValid($requestedDueDate)) {
            ApiResponse::error('VALIDATION_FAILED', 'Next due date must be a valid YYYY-MM-DD date.', 422);
        }
        if($action==='approve'&&!in_array($decision,['APPROVED','REJECTED'],true))ApiResponse::error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
        $decisionReason=$action==='approve'?$this->decisionReason($body,$decision):null;
        // Resolve the immutable account ID before the transaction. A plain SELECT inside it would
        // establish a repeatable-read snapshot before the account lock, hiding postings committed
        // while we wait for that lock. Execution then locks the account FIRST, matching payment
        // posting; locking reversal/payment rows first can deadlock with the duplicate-reference
        // scan or with a concurrent reversal request that holds the account.
        $lookup = $pdo->prepare(
            'SELECT p.student_fee_account_id FROM fee_payment_reversals r
             JOIN fee_payments p ON p.id = r.original_payment_id AND p.institute_id = r.institute_id
             WHERE r.id = ? AND r.institute_id = ?'
        );
        $lookup->execute([$reversalId, $instituteId]);
        $knownAccountId = $lookup->fetchColumn();
        $pdo->beginTransaction();
        try{
            $postingAccount = null;
            if ($action === 'execute' && $knownAccountId !== false) {
                $postingAccount = $this->lockPostingAccount($instituteId, (int) $knownAccountId, true);
            }
            $q=$pdo->prepare('SELECT r.*,p.student_fee_account_id,p.amount,p.payment_method,p.cash_drawer_session_id,p.status AS payment_status FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id WHERE r.id=? AND r.institute_id=? FOR UPDATE');$q->execute([$reversalId,$instituteId]);$r=$q->fetch();
            $expected=$action==='approve'?'PENDING':'APPROVED';
            if(!$r||$r['status']!==$expected){$pdo->rollBack();ApiResponse::error('REVERSAL_STATE_INVALID','Reversal was not found in the expected state.',409);}
            if($action==='approve'){
                $pdo->prepare('UPDATE fee_payment_reversals SET status=?,decision_reason=?,approved_by=?,reversed_at=NULL WHERE id=? AND institute_id=?')->execute([$decision,$decisionReason,$session['user_id'],$reversalId,$instituteId]);
            }else{
                if ($r['payment_status'] !== 'POSTED') {
                    $pdo->rollBack();
                    ApiResponse::error('PAYMENT_NOT_REVERSIBLE', 'The original payment is no longer posted.', 409);
                }
                // A paid refund does not stop the reversal (a cheque can bounce after the refund was paid): the
                // ledger makes the amount due from the trainee again, with the usual next due date rule below.
                $drawerId=null;
                if($r['payment_method']==='CASH'){
                    $drawer=$pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id=? AND opened_by=? AND status='OPEN' FOR UPDATE");$drawer->execute([$instituteId,$session['user_id']]);$drawerId=$drawer->fetchColumn();
                    if(!$drawerId){$pdo->rollBack();ApiResponse::error('CASH_DRAWER_REQUIRED','Open a cash drawer before reversing cash.',409);}
                    CashDrawer::requirePayoutCapacity($pdo, $instituteId, (int) $drawerId, Money::parseCents($r['amount']),
                        'Cash drawer balance is too low to reverse this cash payment.');
                }
                $paymentUpdate = $pdo->prepare("UPDATE fee_payments SET status='REVERSED' WHERE id=? AND institute_id=? AND status='POSTED'");
                $paymentUpdate->execute([$r['original_payment_id'],$instituteId]);
                if ($paymentUpdate->rowCount() !== 1) {
                    $pdo->rollBack();
                    ApiResponse::error('PAYMENT_NOT_REVERSIBLE', 'The original payment changed before reversal execution.', 409);
                }
                // Reversal reasons are TEXT; receipt summaries are limited to 500 characters.
                // Retain the complete reason on the immutable reversal request.
                $voidReason = Text::length($r['reason']) > 500
                    ? 'See payment reversal #' . $reversalId . ' for the full reason.'
                    : $r['reason'];
                $pdo->prepare("UPDATE fee_receipts SET status='VOID',voided_at=UTC_TIMESTAMP(),void_reason=? WHERE payment_id=? AND institute_id=? AND status='ISSUED'")->execute([$voidReason,$r['original_payment_id'],$instituteId]);
                $amount=Money::parseCents($r['amount']);
                $this->feeLedgerWriter->post($instituteId,(int)$r['student_fee_account_id'],'REVERSAL','REVERSAL',$reversalId,$amount,0,(int)$session['user_id']);
                $this->reconcilePostingDue(
                    $instituteId, (int)$r['student_fee_account_id'], $postingAccount,
                    'REVERSAL', (int)$session['user_id'],
                    $requestedDueDate, $r['reason']
                );
                if($drawerId){$movement=$pdo->prepare("INSERT INTO cash_drawer_movements (institute_id,cash_drawer_session_id,movement_type,source_type,source_id,amount,created_by) VALUES (?,?,'PAYMENT_REVERSAL_OUT','REVERSAL',?,?,?)");$movement->execute([$instituteId,$drawerId,$reversalId,$r['amount'],$session['user_id']]);}
                $pdo->prepare("UPDATE fee_payment_reversals SET status='EXECUTED',reversed_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?")->execute([$reversalId,$instituteId]);
            }
            $this->audit((int) $session['user_id'], null, $instituteId, $action === 'approve' ? "FEE_REVERSAL_{$decision}" : 'FEE_REVERSAL_EXECUTED', 'SUCCESS', 'fee_reversal', $reversalId);
            $pdo->commit();
        }catch(CashDrawerException $e){if($pdo->inTransaction())$pdo->rollBack();ApiResponse::error($e->errorCode,$e->getMessage(),$e->status);}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        ApiResponse::json(['ok'=>true,'status'=>$action==='approve'?$decision:'EXECUTED']);
    }

    public function feeWorkflowRegistry(array $session, int $instituteId, string $kind): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $trainee = 'JOIN student_fee_accounts fa ON fa.id=%1$s AND fa.institute_id=%2$s.institute_id
             JOIN enrollments e ON e.id=fa.enrollment_id AND e.institute_id=fa.institute_id
             JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id';
        // [select, from, alias, number column]; one page with ?limit=&offset=&q= (search) and ?status=, or the whole list without limit.
        [$select, $from, $alias, $number] = match ($kind) {
            'fee-adjustments' => ['SELECT a.id,a.student_fee_account_id,a.student_fee_charge_id,a.adjustment_number,a.adjustment_type,a.amount,a.not_started_fee,fa.next_due_date,(SELECT COALESCE(SUM(l.debit_amount-l.credit_amount),0) FROM student_fee_ledger_entries l WHERE l.institute_id=a.institute_id AND l.student_fee_account_id=a.student_fee_account_id) AS balance,a.reason,a.decision_reason,a.status,(SELECT username FROM users WHERE users.id=a.requested_by) AS requested_by_name,(SELECT username FROM users WHERE users.id=a.approved_by) AS decided_by_name,a.created_at,st.full_name',
                'FROM student_fee_charge_adjustments a ' . sprintf($trainee, 'a.student_fee_account_id', 'a'), 'a', 'a.adjustment_number'],
            'fee-waivers' => ['SELECT w.id,w.student_fee_account_id,w.waiver_number,w.amount,w.percent,w.charge_scope,w.course_year,fa.next_due_date,(SELECT COALESCE(SUM(l.debit_amount-l.credit_amount),0) FROM student_fee_ledger_entries l WHERE l.institute_id=w.institute_id AND l.student_fee_account_id=w.student_fee_account_id) AS balance,(SELECT concession_name FROM fee_concessions WHERE fee_concessions.id=w.fee_concession_id) AS concession_name,w.reason,w.decision_reason,w.status,(SELECT username FROM users WHERE users.id=w.requested_by) AS requested_by_name,(SELECT username FROM users WHERE users.id=w.approved_by) AS decided_by_name,w.created_at,st.full_name',
                'FROM fee_waivers w ' . sprintf($trainee, 'w.student_fee_account_id', 'w'), 'w', 'w.waiver_number'],
            'fee-extra-charges' => ['SELECT ec.id,ec.student_fee_account_id,ec.fee_head_id,h.head_name,ec.description,ec.extra_charge_number,ec.amount,fa.next_due_date,(SELECT COALESCE(SUM(l.debit_amount-l.credit_amount),0) FROM student_fee_ledger_entries l WHERE l.institute_id=ec.institute_id AND l.student_fee_account_id=ec.student_fee_account_id) AS balance,ec.reason,ec.decision_reason,ec.status,(SELECT username FROM users WHERE users.id=ec.requested_by) AS requested_by_name,(SELECT username FROM users WHERE users.id=ec.approved_by) AS decided_by_name,ec.created_at,st.full_name',
                'FROM fee_extra_charges ec JOIN fee_heads h ON h.id=ec.fee_head_id AND h.institute_id=ec.institute_id ' . sprintf($trainee, 'ec.student_fee_account_id', 'ec'), 'ec', 'ec.extra_charge_number'],
            'fee-refunds' => ['SELECT r.id,r.student_fee_account_id,r.refund_number,r.amount,r.refund_method,r.reference_number,r.reason,r.cancelled_reason,r.decision_reason,r.status,(SELECT username FROM users WHERE users.id=r.requested_by) AS requested_by_name,(SELECT username FROM users WHERE users.id=r.approved_by) AS decided_by_name,r.created_at,st.full_name',
                'FROM fee_refunds r ' . sprintf($trainee, 'r.student_fee_account_id', 'r'), 'r', 'r.refund_number'],
            'payment-reversals' => ['SELECT r.id,r.original_payment_id,p.student_fee_account_id,r.reversal_number,p.amount,fa.next_due_date,(SELECT COALESCE(SUM(l.debit_amount-l.credit_amount),0) FROM student_fee_ledger_entries l WHERE l.institute_id=p.institute_id AND l.student_fee_account_id=p.student_fee_account_id) AS balance,r.reason,r.cancelled_reason,r.decision_reason,r.status,(SELECT username FROM users WHERE users.id=r.requested_by) AS requested_by_name,(SELECT username FROM users WHERE users.id=r.approved_by) AS decided_by_name,r.created_at,st.full_name',
                'FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id ' . sprintf($trainee, 'p.student_fee_account_id', 'p'), 'r', 'r.reversal_number'],
            default => throw new LogicException('Unsupported fee workflow registry.'),
        };
        $searchColumns = ['st.full_name', $number, "{$alias}.status", "{$alias}.reason"];
        if ($kind === 'fee-extra-charges') {
            $searchColumns[] = 'h.head_name';
            $searchColumns[] = 'ec.description';
        }
        $this->respondList($select, $from, "{$alias}.institute_id=?", [$instituteId], "{$alias}.created_at DESC, {$alias}.id DESC",
            $searchColumns, ['status' => "{$alias}.status"]);
    }

    public function feeWorkflowRoutes(string $method,string $path,?array $session):bool
    {
        if(!$session && preg_match('#^/api/institutes/[1-9][0-9]*/(fee-adjustments|fee-waivers|fee-refunds|payment-reversals|fee-extra-charges|fee-accounts/[1-9][0-9]*/remove-not-started-fee(?:/request)?)(/|$)#',$path))ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
        if($method==='GET'&&preg_match('#^/api/institutes/([1-9][0-9]*)/(fee-adjustments|fee-waivers|fee-refunds|payment-reversals|fee-extra-charges)$#',$path,$m)===1){
            $this->feeWorkflowRegistry($session,(int)$m[1],$m[2]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-adjustments$#',$path,$m)===1&&$method==='POST')$this->feeAdjustment($session,(int)$m[1],'request');
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-adjustments/([1-9][0-9]*)/decision$#',$path,$m)===1&&$method==='POST')$this->feeAdjustment($session,(int)$m[1],'approve',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-extra-charges$#',$path,$m)===1&&$method==='POST')$this->extraCharge($session,(int)$m[1],'request');
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-extra-charges/([1-9][0-9]*)/decision$#',$path,$m)===1&&$method==='POST')$this->extraCharge($session,(int)$m[1],'approve',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/remove-not-started-fee$#',$path,$m)===1&&$method==='POST')$this->removeNotStartedFee($session,(int)$m[1],(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/remove-not-started-fee/request$#',$path,$m)===1&&$method==='POST')$this->requestNotStartedFeeRemoval($session,(int)$m[1],(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-waivers$#',$path,$m)===1&&$method==='POST')$this->waiver($session,(int)$m[1],'request');
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-waivers/([1-9][0-9]*)/decision$#',$path,$m)===1&&$method==='POST')$this->waiver($session,(int)$m[1],'approve',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-refunds$#',$path,$m)===1&&$method==='POST')$this->refund($session,(int)$m[1],'request');
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-refunds/([1-9][0-9]*)/approve$#',$path,$m)===1&&$method==='POST')$this->refund($session,(int)$m[1],'approve',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-refunds/([1-9][0-9]*)/pay$#',$path,$m)===1&&$method==='POST')$this->refund($session,(int)$m[1],'pay',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-refunds/([1-9][0-9]*)/cancel$#',$path,$m)===1&&$method==='POST')$this->refund($session,(int)$m[1],'cancel',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/payment-reversals$#',$path,$m)===1&&$method==='POST')$this->reversal($session,(int)$m[1],'request');
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/payment-reversals/([1-9][0-9]*)/decision$#',$path,$m)===1&&$method==='POST')$this->reversal($session,(int)$m[1],'approve',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/payment-reversals/([1-9][0-9]*)/execute$#',$path,$m)===1&&$method==='POST')$this->reversal($session,(int)$m[1],'execute',(int)$m[2]);
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/payment-reversals/([1-9][0-9]*)/cancel$#',$path,$m)===1&&$method==='POST')$this->reversal($session,(int)$m[1],'cancel',(int)$m[2]);
        return false;
    }
}
