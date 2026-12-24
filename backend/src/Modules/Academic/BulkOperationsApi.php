<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/BulkAdmissionImportApi.php';
require_once __DIR__ . '/BulkFeeOperationsApi.php';

final class BulkOperationsApi extends ApiModule
{
    /** A worker that has not touched an operation/item for this long is treated as crashed. */
    private const BULK_STALE_MINUTES = 30;

    public function processBulkOperation(array $session, int $instituteId, int $operationId): never
    {
        $this->security->csrfGuard($session);
        // Pre-auth: the caller must hold at least one bulk permission before an operation is looked up,
        // so a non-member cannot probe operation IDs through OPERATION_NOT_FOUND.
        $this->authorizeInstituteAny($session, $instituteId, ['admission.manage', 'fees.manage']);
        // Permission depends on operation type. The conditional claim below is the atomic gate.
        $opStmt = $this->db->prepare("SELECT * FROM bulk_operations WHERE id = ? AND institute_id = ?");
        $opStmt->execute([$operationId, $instituteId]);
        $operation = $opStmt->fetch();
        if (!$operation) {
            ApiResponse::error('OPERATION_NOT_FOUND', 'Bulk operation not found.', 404);
        }

        $permission = match ($operation['operation_type']) {
            'ADMISSION_IMPORT' => 'admission.manage',
            'PAYMENT_POSTING' => 'fees.manage',
            'WAIVER_REQUEST', 'REFUND_REQUEST' => 'fees.manage',
            default => 'admission.manage',
        };
        $this->authorizeInstitute($session, $instituteId, $permission);
        if ($operation['operation_type'] === 'ADMISSION_IMPORT') {
            // Saving an old admission file also approves its trainees, which only the Principal may do.
            $old = $this->db->prepare("SELECT 1 FROM bulk_operation_items WHERE bulk_operation_id = ? AND JSON_EXTRACT(input_data, '$.old_data') IS NOT NULL LIMIT 1");
            $old->execute([$operationId]);
            if ($old->fetchColumn()) $this->authorizeInstitute($session, $instituteId, 'admission.review');
        }

        // One conditional UPDATE claims the operation. A PROCESSING row whose worker died becomes
        // reclaimable after the stale interval; a fresh PROCESSING claim stays with its live worker.
        // Each claim gets a random token; every later status write must present the same token, so
        // a slow worker whose claim was taken over cannot overwrite the new worker's rows.
        // No SELECT ... FOR UPDATE here: there is no surrounding transaction, so it would not hold a lock.
        $claimToken = bin2hex(random_bytes(16));
        $claimOperation = $this->db->prepare(
            "UPDATE bulk_operations SET status = 'PROCESSING', started_at = UTC_TIMESTAMP(), claim_token = ?
             WHERE id = ? AND institute_id = ? AND (status = 'PENDING'
               OR (status = 'PROCESSING' AND started_at IS NOT NULL
                   AND started_at < UTC_TIMESTAMP() - INTERVAL " . self::BULK_STALE_MINUTES . " MINUTE))"
        );
        $claimOperation->execute([$claimToken, $operationId, $instituteId]);
        if ($claimOperation->rowCount() !== 1) {
            $stateStmt = $this->db->prepare('SELECT status FROM bulk_operations WHERE id = ? AND institute_id = ?');
            $stateStmt->execute([$operationId, $instituteId]);
            $state = (string) $stateStmt->fetchColumn();
            if ($state === 'PROCESSING') {
                ApiResponse::error('INVALID_OPERATION_STATE', 'Operation is already being processed. If its worker stopped, retry after ' . self::BULK_STALE_MINUTES . ' minutes.', 409);
            }
            ApiResponse::error('INVALID_OPERATION_STATE', 'Operation already processed.', 409);
        }
        $claimHeld = function () use ($operationId, $instituteId, $claimToken): bool {
            $check = $this->db->prepare(
                "SELECT 1 FROM bulk_operations WHERE id = ? AND institute_id = ? AND status = 'PROCESSING' AND claim_token = ?"
            );
            $check->execute([$operationId, $instituteId, $claimToken]);
            return (bool) $check->fetchColumn();
        };
        $claimLost = function (): never {
            ApiResponse::error('BULK_CLAIM_LOST', 'Another worker took over this operation. Its results are reported by that worker.', 409);
        };

        // Pending items plus stale PROCESSING items left by an interrupted worker. Fresh PROCESSING
        // items belong to another live worker and are left alone.
        $itemsStmt = $this->db->prepare(
            "SELECT i.* FROM bulk_operation_items i
             JOIN bulk_operations o ON o.id = i.bulk_operation_id AND o.institute_id = ?
             WHERE i.bulk_operation_id = ?
               AND (i.status = 'PENDING' OR (i.status = 'PROCESSING'
                 AND (i.processed_at IS NULL OR i.processed_at < UTC_TIMESTAMP() - INTERVAL " . self::BULK_STALE_MINUTES . " MINUTE)))
             ORDER BY i.`row_number`"
        );
        $itemsStmt->execute([$instituteId, $operationId]);
        $items = $itemsStmt->fetchAll();
        $admissionImport = new BulkAdmissionImportApi($this->db, $this->request);
        $feeOperations = new BulkFeeOperationsApi($this->db, $this->request);
        
        
        foreach ($items as $item) {
            // A worker that lost its operation claim stops before touching another row.
            if (!$claimHeld()) {
                $claimLost();
            }
            // Claim one row atomically with its own fencing token. A stale PROCESSING row can be
            // reclaimed; a live one cannot.
            $itemClaim = bin2hex(random_bytes(16));
            $claimed = $this->db->prepare(
                "UPDATE bulk_operation_items
                 SET status = 'PROCESSING', processed_at = UTC_TIMESTAMP(), claim_token = ?
                 WHERE id = ? AND bulk_operation_id = ? AND (status = 'PENDING'
                   OR (status = 'PROCESSING' AND (processed_at IS NULL
                       OR processed_at < UTC_TIMESTAMP() - INTERVAL " . self::BULK_STALE_MINUTES . " MINUTE)))"
            );
            $claimed->execute([$itemClaim, $item['id'], $operationId]);
            if ($claimed->rowCount() !== 1) {
                continue;
            }
            $interrupted = ($item['status'] ?? '') === 'PROCESSING';
            
            try {
                $input = json_decode($item['input_data'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($input)) throw new InvalidArgumentException('The stored row data is not valid JSON.');

                $createdId = null;
                if (($item['created_record_type'] ?? null) === 'admission' && !empty($item['created_record_id'])) {
                    // A previous worker committed this admission and marked the item in the same
                    // transaction, then stopped before the item status update. Reconcile it below.
                    $createdId = (int) $item['created_record_id'];
                }
                
                $result = match ($operation['operation_type']) {
                    'ADMISSION_IMPORT' => $admissionImport->createAdmissionFromBulk($instituteId, (int) $session['user_id'], (int) $operationId, (int) $item['id'], $input, $createdId, $itemClaim),
                    'PAYMENT_POSTING', 'WAIVER_REQUEST', 'REFUND_REQUEST' => $feeOperations->processItem($operation['operation_type'], $instituteId, (int) $session['user_id'], (int) $operationId, (int) $item['id'], $input, $interrupted),
                    default => ['success' => false, 'error' => 'Unknown operation type'],
                };
                
                if ($result['success']) {
                    $updated = $this->db->prepare("UPDATE bulk_operation_items SET status = 'SUCCESS', result_data = ?, created_record_id = ?, created_record_type = ?, processed_at = UTC_TIMESTAMP() WHERE id = ? AND bulk_operation_id = ? AND status = 'PROCESSING' AND claim_token = ?");
                    $updated->execute([json_encode($result['data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $result['data']['id'] ?? null, $result['data']['type'] ?? null, $item['id'], $operationId, $itemClaim]);
                    if ($updated->rowCount() !== 1) {
                        $claimLost();
                    }
                } else {
                    throw new Exception($result['error']);
                }
            } catch (ApiResponseException $lost) {
                if ($lost->errorCode === 'BULK_CLAIM_LOST') {
                    throw $lost;
                }
                throw $lost;
            } catch (Throwable $e) {
                // Database errors go to the server log; the row shows a plain message instead of SQL text.
                $message = $e->getMessage();
                if ($e instanceof PDOException || $e instanceof Error) {
                    error_log("Bulk operation {$operationId} row {$item['row_number']}: " . $message);
                    $message = 'This row could not be saved. Check its details and enter it again.';
                }
                $this->db->prepare("UPDATE bulk_operation_items SET status = 'FAILED', error_message = ?, processed_at = UTC_TIMESTAMP() WHERE id = ? AND bulk_operation_id = ? AND status = 'PROCESSING' AND claim_token = ?")
                    ->execute([$message, $item['id'], $operationId, $itemClaim]);
            }
        }
        if (!$claimHeld()) {
            $claimLost();
        }
        
        // Count from the rows themselves, so a resumed operation includes successes/failures
        // committed by the worker that crashed.
        $countStmt = $this->db->prepare('SELECT status, COUNT(*) AS count FROM bulk_operation_items WHERE bulk_operation_id = ? GROUP BY status');
        $countStmt->execute([$operationId]);
        $counts = ['PENDING' => 0, 'PROCESSING' => 0, 'SUCCESS' => 0, 'FAILED' => 0, 'SKIPPED' => 0];
        foreach ($countStmt->fetchAll(PDO::FETCH_KEY_PAIR) as $status => $count) {
            if (array_key_exists((string) $status, $counts)) $counts[(string) $status] = (int) $count;
        }
        $successful = $counts['SUCCESS'];
        $failed = $counts['FAILED'];

        // Another live worker still owns fresh PROCESSING rows. Do not finalize or steal its rows.
        if ($counts['PENDING'] + $counts['PROCESSING'] > 0) {
            ApiResponse::json(['status' => 'PROCESSING', 'successful' => $successful, 'failed' => $failed], 202);
        }

        $errors = [];
        $errorStmt = $this->db->prepare("SELECT `row_number`, error_message FROM bulk_operation_items WHERE bulk_operation_id = ? AND status = 'FAILED' ORDER BY `row_number`");
        $errorStmt->execute([$operationId]);
        foreach ($errorStmt->fetchAll() as $row) {
            $errors[] = "Row {$row['row_number']}: " . (string) $row['error_message'];
        }
        $summary = $errors === [] ? null : substr(implode('; ', $errors), 0, 60000);

        $finalStatus = $failed === 0 ? 'COMPLETED' : ($successful > 0 ? 'PARTIAL' : 'FAILED');
        // Only the worker holding this claim finalizes. A newer claim has a different claim_token.
        $finalize = $this->db->prepare(
            "UPDATE bulk_operations SET status = ?, completed_at = UTC_TIMESTAMP(), processed_records = ?,
                    successful_records = ?, failed_records = ?, error_summary = ?
             WHERE id = ? AND institute_id = ? AND status = 'PROCESSING' AND claim_token = ?"
        );
        $finalize->execute([
            $finalStatus, $successful + $failed + $counts['SKIPPED'], $successful, $failed, $summary,
            $operationId, $instituteId, $claimToken,
        ]);
        if ($finalize->rowCount() !== 1) {
            $claimLost();
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_OPERATION_PROCESSED', 'SUCCESS', 'bulk_operation', $operationId);
        ApiResponse::json(['status' => $finalStatus, 'successful' => $successful, 'failed' => $failed]);
    }
    
    /** Cancel a queued operation before any row is processed. The rows stay in the history as skipped. */
    public function cancelBulkOperation(array $session, int $instituteId, int $operationId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstituteAny($session, $instituteId, ['admission.manage', 'fees.manage']);
        $find = $this->db->prepare('SELECT operation_type FROM bulk_operations WHERE id = ? AND institute_id = ?');
        $find->execute([$operationId, $instituteId]);
        $type = $find->fetchColumn();
        if ($type === false) ApiResponse::error('OPERATION_NOT_FOUND', 'Bulk operation not found.', 404);
        $this->authorizeInstitute($session, $instituteId, $type === 'ADMISSION_IMPORT' ? 'admission.manage' : 'fees.manage');

        $this->db->beginTransaction();
        try {
            // Processing claims the same PENDING row with one conditional update, so only one of the two can win.
            $cancel = $this->db->prepare(
                "UPDATE bulk_operations SET status = 'CANCELLED', completed_at = UTC_TIMESTAMP()
                 WHERE id = ? AND institute_id = ? AND status = 'PENDING'"
            );
            $cancel->execute([$operationId, $instituteId]);
            $cancelled = $cancel->rowCount() === 1;
            if ($cancelled) {
                $this->db->prepare(
                    "UPDATE bulk_operation_items SET status = 'SKIPPED', processed_at = UTC_TIMESTAMP(),
                            input_data = JSON_REMOVE(input_data, '$.uid_cipher')
                     WHERE bulk_operation_id = ? AND status = 'PENDING'"
                )->execute([$operationId]);
                $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_OPERATION_CANCELLED', 'SUCCESS', 'bulk_operation', $operationId);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        if (!$cancelled) ApiResponse::error('INVALID_OPERATION_STATE', 'Only an operation that has not started can be cancelled.', 409);
        ApiResponse::json(['status' => 'CANCELLED']);
    }

    // --- Status & History ---

    /**
     * One bulk operation of this institute that the user may read: fee operations need fees.view, admission
     * imports need admission.view. An operation of another institute is reported as not found.
     */
    private function readableOperation(array $session, int $instituteId, int $operationId): array
    {
        $this->authorizeInstituteAny($session, $instituteId, ['admission.view', 'fees.view']);
        $stmt = $this->db->prepare('SELECT * FROM bulk_operations WHERE id = ? AND institute_id = ?');
        $stmt->execute([$operationId, $instituteId]);
        $operation = $stmt->fetch();
        if (!$operation) {
            ApiResponse::error('OPERATION_NOT_FOUND', 'Bulk operation not found.', 404);
        }
        $this->authorizeInstitute($session, $instituteId,
            $operation['operation_type'] === 'ADMISSION_IMPORT' ? 'admission.view' : 'fees.view');
        return $operation;
    }

    public function getBulkOperation(array $session, int $instituteId, int $operationId): never
    {
        $op = $this->readableOperation($session, $instituteId, $operationId);
        
        // Get items summary
        $itemStmt = $this->db->prepare("SELECT i.status, COUNT(*) as count FROM bulk_operation_items i JOIN bulk_operations o ON o.id = i.bulk_operation_id AND o.institute_id = ? WHERE i.bulk_operation_id = ? GROUP BY i.status");
        $itemStmt->execute([$instituteId, $operationId]);
        $itemsSummary = $itemStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        
        $op['items_summary'] = $itemsSummary;
        ApiResponse::json(['data' => $op]);
    }
    
    public function getBulkOperationItems(array $session, int $instituteId, int $operationId): never
    {
        $operation = $this->readableOperation($session, $instituteId, $operationId);
        
        $status = $this->request->query('status');
        $where = ['i.bulk_operation_id = ?'];
        $params = [$operationId];
        if ($status) { $where[] = 'i.status = ?'; $params[] = $status; }
        
        $sql = "SELECT i.* FROM bulk_operation_items i JOIN bulk_operations o ON o.id = i.bulk_operation_id AND o.institute_id = ? WHERE " . implode(' AND ', $where) . " ORDER BY i.`row_number`";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge([$instituteId], $params));
        $rows = array_map(static function (array $row): array {
            $row['input_data'] = json_decode((string) $row['input_data'], true, 512, JSON_THROW_ON_ERROR);
            $row['result_data'] = $row['result_data'] === null ? null : json_decode((string) $row['result_data'], true);
            unset($row['input_data']['uid_cipher'], $row['claim_token']);
            return $row;
        }, $stmt->fetchAll());
        if ($operation['operation_type'] !== 'ADMISSION_IMPORT') {
            $accountOf = static fn(array $row): int => (int) ($row['input_data']['student_fee_account_id'] ?? $row['input_data']['fee_account_id'] ?? 0);
            $accounts = BulkFeeOperationsApi::feeAccountsById($this->db, $instituteId, array_map($accountOf, $rows));
            foreach ($rows as &$row) {
                $row['full_name'] = $accounts[$accountOf($row)]['full_name'] ?? null;
                $row['application_number'] = $accounts[$accountOf($row)]['application_number'] ?? null;
            }
            unset($row);
        }
        ApiResponse::json(['data' => $rows]);
    }
    
    public function listBulkOperations(array $session, int $instituteId): never
    {
        $this->authorizeInstituteAny($session, $instituteId, ['admission.view', 'fees.view']);
        
        $type = $this->request->query('type');
        $status = $this->request->query('status');
        $where = ['institute_id = ?'];
        $params = [$instituteId];
        $userId = (int) $session['user_id'];
        if (!$this->instituteAuthorizer->allows($userId, $instituteId, 'admission.view')) $where[] = "operation_type <> 'ADMISSION_IMPORT'";
        if (!$this->instituteAuthorizer->allows($userId, $instituteId, 'fees.view')) $where[] = "operation_type = 'ADMISSION_IMPORT'";
        if ($type) { $where[] = 'operation_type = ?'; $params[] = $type; }
        if ($status) { $where[] = 'status = ?'; $params[] = $status; }
        
        $sql = "SELECT * FROM bulk_operations WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC LIMIT 100";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }
    
    public function bulkRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/([1-9][0-9]*)/process$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->processBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/operations$#', $path, $m) === 1 && $method === 'GET') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->listBulkOperations($session, (int) $m[1]);
            return true;
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/operations/([1-9][0-9]*)$#', $path, $m) === 1 && $method === 'GET') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->getBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/operations/([1-9][0-9]*)/items$#', $path, $m) === 1 && $method === 'GET') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->getBulkOperationItems($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/operations/([1-9][0-9]*)/process$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->processBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/operations/([1-9][0-9]*)/cancel$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->cancelBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
        return false;
    }
}

