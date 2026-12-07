<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class BulkOperationsApi extends ApiModule
{
    // --- Admission CSV Import ---
    public function importAdmissions(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        
        $body = $this->validatedBody();
        $csvContent = $body['csv_content'] ?? null;
        $batchId = $body['batch_id'] ?? null;
        $skipHeader = (bool) ($body['skip_header'] ?? true);
        
        if (!$csvContent || !is_string($csvContent)) {
            ApiResponse::error('VALIDATION_FAILED', 'CSV content is required.', 422);
        }
        if (!$batchId || !filter_var($batchId, FILTER_VALIDATE_INT)) {
            ApiResponse::error('VALIDATION_FAILED', 'Valid batch_id is required.', 422);
        }
        
        // Validate batch exists and is active
        $batchCheck = $this->db->prepare("SELECT id FROM batches WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'");
        $batchCheck->execute([$batchId, $instituteId]);
        if (!$batchCheck->fetchColumn()) {
            ApiResponse::error('BATCH_NOT_FOUND', 'Active batch not found.', 404);
        }
        
        // Parse CSV
        $lines = array_filter(array_map('trim', explode("\n", $csvContent)));
        if ($skipHeader && count($lines) > 0) {
            array_shift($lines);
        }
        $totalRecords = count($lines);
        
        if ($totalRecords === 0) {
            ApiResponse::error('VALIDATION_FAILED', 'No data rows found in CSV.', 422);
        }
        if ($totalRecords > 5000) {
            ApiResponse::error('VALIDATION_FAILED', 'Maximum 5000 records per import.', 422);
        }
        
        // Create bulk operation record
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, source_filename, total_records, created_by) 
                 VALUES (?, 'ADMISSION_IMPORT', 'admissions_import.csv', ?, ?)"
            );
            $stmt->execute([$instituteId, $totalRecords, $session['user_id']]);
            $operationId = (int) $this->db->lastInsertId();
            
            // Insert items
            $itemStmt = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, row_number, input_data, status) VALUES (?, ?, ?, 'PENDING')"
            );
            foreach ($lines as $index => $line) {
                $fields = str_getcsv($line);
                $inputData = [
                    'full_name' => $fields[0] ?? '',
                    'mobile_number' => $fields[1] ?? '',
                    'gender' => $fields[2] ?? '',
                    'date_of_birth' => $fields[3] ?? '',
                    'father_guardian_name' => $fields[4] ?? '',
                    'mother_name' => $fields[5] ?? '',
                    'email' => $fields[6] ?? '',
                    'category' => $fields[7] ?? '',
                    'highest_qualification' => $fields[8] ?? '',
                    'has_disability' => $fields[9] ?? '',
                    'economically_weaker_section' => $fields[10] ?? '',
                    'state_reservation_category' => $fields[11] ?? '',
                    'bihar_domicile' => $fields[12] ?? '',
                    'admitted_on' => $fields[13] ?? '',
                    'trainee_type' => $fields[14] ?? '',
                    // ... more fields as needed
                ];
                $itemStmt->execute([$operationId, $index + 1, json_encode($inputData)]);
            }
            
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_ADMISSION_IMPORT_STARTED', 'SUCCESS');
        ApiResponse::json(['id' => $operationId, 'total_records' => $totalRecords, 'status' => 'PENDING'], 201);
    }
    
    public function processBulkOperation(array $session, int $instituteId, int $operationId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        
        // Get operation
        $opStmt = $this->db->prepare("SELECT * FROM bulk_operations WHERE id = ? AND institute_id = ? FOR UPDATE");
        $opStmt->execute([$operationId, $instituteId]);
        $operation = $opStmt->fetch();
        if (!$operation) {
            ApiResponse::error('OPERATION_NOT_FOUND', 'Bulk operation not found.', 404);
        }
        if ($operation['status'] !== 'PENDING') {
            ApiResponse::error('INVALID_OPERATION_STATE', 'Operation already processed.', 409);
        }
        
        // Update to processing
        $this->db->prepare("UPDATE bulk_operations SET status = 'PROCESSING', started_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$operationId]);
        
        // Get pending items
        $itemsStmt = $this->db->prepare("SELECT * FROM bulk_operation_items WHERE bulk_operation_id = ? AND status = 'PENDING' ORDER BY row_number");
        $itemsStmt->execute([$operationId]);
        $items = $itemsStmt->fetchAll();
        
        $successful = 0;
        $failed = 0;
        $errors = [];
        
        foreach ($items as $item) {
            $this->db->prepare("UPDATE bulk_operation_items SET status = 'PROCESSING', processed_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$item['id']]);
            
            try {
                $input = json_decode($item['input_data'], true);
                
                // Validate and create admission (simplified - use existing logic)
                $result = $this->createAdmissionFromBulk($instituteId, $session['user_id'], $input);
                
                if ($result['success']) {
                    $this->db->prepare("UPDATE bulk_operation_items SET status = 'SUCCESS', result_data = ?, created_record_id = ?, created_record_type = ?, processed_at = UTC_TIMESTAMP() WHERE id = ?")
                        ->execute([json_encode(['admission_id' => $result['admission_id']]), $result['admission_id'], 'admission', $item['id']]);
                    $successful++;
                } else {
                    throw new Exception($result['error']);
                }
            } catch (Throwable $e) {
                $this->db->prepare("UPDATE bulk_operation_items SET status = 'FAILED', error_message = ?, processed_at = UTC_TIMESTAMP() WHERE id = ?")
                    ->execute([$e->getMessage(), $item['id']]);
                $failed++;
                $errors[] = "Row {$item['row_number']}: " . $e->getMessage();
            }
        }
        
        // Update operation
        $finalStatus = $failed === 0 ? 'COMPLETED' : ($successful > 0 ? 'PARTIAL' : 'FAILED');
        $this->db->prepare("UPDATE bulk_operations SET status = ?, completed_at = UTC_TIMESTAMP(), processed_records = ?, successful_records = ?, failed_records = ?, error_summary = ? WHERE id = ?")
            ->execute([$finalStatus, $successful + $failed, $successful, $failed, $errors ? implode('; ', $errors) : null, $operationId]);
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_OPERATION_PROCESSED', 'SUCCESS');
        ApiResponse::json(['status' => $finalStatus, 'successful' => $successful, 'failed' => $failed]);
    }
    
    private function createAdmissionFromBulk(int $instituteId, int $userId, array $input): array
    {
        // Simplified - would use the full validation logic from AcademicAdmissionApi
        // For now, return mock success
        // In production, this would call the actual admission creation logic
        return ['success' => false, 'error' => 'Not fully implemented - requires full validation pipeline'];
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
        
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, source_filename, total_records, created_by) 
                 VALUES (?, 'PAYMENT_POSTING', 'batch_payments.json', ?, ?)"
            );
            $stmt->execute([$instituteId, count($payments), $session['user_id']]);
            $operationId = (int) $this->db->lastInsertId();
            
            $itemStmt = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, row_number, input_data, status) VALUES (?, ?, ?, 'PENDING')"
            );
            foreach ($payments as $index => $payment) {
                $itemStmt->execute([$operationId, $index + 1, json_encode($payment)]);
            }
            
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_PAYMENT_POSTING_STARTED', 'SUCCESS');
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
        
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, source_filename, total_records, created_by) 
                 VALUES (?, ?, 'batch_{$type}s.json', ?, ?)"
            );
            $stmt->execute([$instituteId, $operationType, count($requests), $session['user_id']]);
            $operationId = (int) $this->db->lastInsertId();
            
            $itemStmt = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, row_number, input_data, status) VALUES (?, ?, ?, 'PENDING')"
            );
            foreach ($requests as $index => $request) {
                $itemStmt->execute([$operationId, $index + 1, json_encode($request)]);
            }
            
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, "BULK_{$operationType}_STARTED", 'SUCCESS');
        ApiResponse::json(['id' => $operationId, 'total_records' => count($requests), 'status' => 'PENDING'], 201);
    }
    
    // --- Status & History ---
    public function getBulkOperation(array $session, int $instituteId, int $operationId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view'); // or fees.view
        
        $stmt = $this->db->prepare("SELECT * FROM bulk_operations WHERE id = ? AND institute_id = ?");
        $stmt->execute([$operationId, $instituteId]);
        $op = $stmt->fetch();
        if (!$op) ApiResponse::error('OPERATION_NOT_FOUND', 'Bulk operation not found.', 404);
        
        // Get items summary
        $itemStmt = $this->db->prepare("SELECT status, COUNT(*) as count FROM bulk_operation_items WHERE bulk_operation_id = ? GROUP BY status");
        $itemStmt->execute([$operationId]);
        $itemsSummary = $itemStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        
        $op['items_summary'] = $itemsSummary;
        ApiResponse::json(['data' => $op]);
    }
    
    public function getBulkOperationItems(array $session, int $instituteId, int $operationId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        
        $status = $this->request->query('status');
        $where = ['bulk_operation_id = ?'];
        $params = [$operationId];
        if ($status) { $where[] = 'status = ?'; $params[] = $status; }
        
        $sql = "SELECT * FROM bulk_operation_items WHERE " . implode(' AND ', $where) . " ORDER BY row_number";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }
    
    public function listBulkOperations(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        
        $type = $this->request->query('type');
        $status = $this->request->query('status');
        $where = ['institute_id = ?'];
        $params = [$instituteId];
        if ($type) { $where[] = 'operation_type = ?'; $params[] = $type; }
        if ($status) { $where[] = 'status = ?'; $params[] = $status; }
        
        $sql = "SELECT * FROM bulk_operations WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC LIMIT 100";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }
    
    public function bulkRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/import$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->importAdmissions($session, (int) $m[1]);
            return true;
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/([1-9][0-9]*)/process$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->processBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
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
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/([1-9][0-9]*)/process$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->processBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
        return false;
    }
}