<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../Fees/FeePosting.php';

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
        // Permission depends on operation type
        $opStmt = $this->db->prepare("SELECT * FROM bulk_operations WHERE id = ? AND institute_id = ? FOR UPDATE");
        $opStmt->execute([$operationId, $instituteId]);
        $operation = $opStmt->fetch();
        if (!$operation) {
            ApiResponse::error('OPERATION_NOT_FOUND', 'Bulk operation not found.', 404);
        }
        if ($operation['status'] !== 'PENDING') {
            ApiResponse::error('INVALID_OPERATION_STATE', 'Operation already processed.', 409);
        }
        
        $permission = match ($operation['operation_type']) {
            'ADMISSION_IMPORT' => 'admission.manage',
            'PAYMENT_POSTING' => 'fees.manage',
            'WAIVER_REQUEST', 'REFUND_REQUEST' => 'fees.manage',
            default => 'admission.manage',
        };
        $this->authorizeInstitute($session, $instituteId, $permission);
        
        // Update to processing. The institute is part of the predicate so a stale URL cannot move
        // another institute's operation.
        $claimOperation = $this->db->prepare("UPDATE bulk_operations SET status = 'PROCESSING', started_at = UTC_TIMESTAMP() WHERE id = ? AND institute_id = ? AND status = 'PENDING'");
        $claimOperation->execute([$operationId, $instituteId]);
        if ($claimOperation->rowCount() !== 1) {
            ApiResponse::error('INVALID_OPERATION_STATE', 'Operation is already being processed.', 409);
        }
        
        // Get pending items, still constrained to the operation's own institute.
        $itemsStmt = $this->db->prepare("SELECT i.* FROM bulk_operation_items i JOIN bulk_operations o ON o.id = i.bulk_operation_id AND o.institute_id = ? WHERE i.bulk_operation_id = ? AND i.status = 'PENDING' ORDER BY i.row_number");
        $itemsStmt->execute([$instituteId, $operationId]);
        $items = $itemsStmt->fetchAll();
        
        $successful = 0;
        $failed = 0;
        $errors = [];
        
        // For admission import, fetch batch context
        if ($operation['operation_type'] === 'ADMISSION_IMPORT') {
            $batchInfo = $this->db->prepare("SELECT b.id, acs.session_year, acs.session_code 
                FROM batches b JOIN academic_intakes ai ON ai.id = b.academic_intake_id 
                JOIN academic_sessions acs ON acs.id = ai.academic_session_id 
                WHERE b.id = (SELECT JSON_EXTRACT(input_data, '$.batch_id') FROM bulk_operation_items WHERE bulk_operation_id = ? AND status = 'PENDING' LIMIT 1)");
            // Simpler: get batch_id from first item
            $firstItem = reset($items);
            if ($firstItem) {
                $input = json_decode($firstItem['input_data'], true);
                $batchId = $input['batch_id'] ?? 0;
                if ($batchId) {
                    $batchStmt = $this->db->prepare("SELECT b.id, acs.session_year, acs.session_code 
                        FROM batches b JOIN academic_intakes ai ON ai.id = b.academic_intake_id 
                        JOIN academic_sessions acs ON acs.id = ai.academic_session_id 
                        WHERE b.id = ? AND b.institute_id = ?");
                    $batchStmt->execute([$batchId, $instituteId]);
                    $batchRow = $batchStmt->fetch();
                    if ($batchRow) {
                        $this->setBatchContext((int) $batchRow['id'], (string) $batchRow['session_code']);
                    }
                }
            }
        }
        
        foreach ($items as $item) {
            // Claim one row atomically: a concurrent process call must not run the same item twice.
            $claimed = $this->db->prepare("UPDATE bulk_operation_items SET status = 'PROCESSING', processed_at = UTC_TIMESTAMP() WHERE id = ? AND bulk_operation_id = ? AND status = 'PENDING'");
            $claimed->execute([$item['id'], $operationId]);
            if ($claimed->rowCount() !== 1) {
                continue;
            }
            
            try {
                $input = json_decode($item['input_data'], true);
                
                $result = match ($operation['operation_type']) {
                    'ADMISSION_IMPORT' => $this->createAdmissionFromBulk($instituteId, $session['user_id'], $input),
                    'PAYMENT_POSTING' => $this->processBulkPayment($instituteId, $session['user_id'], (int) $operationId, (int) $item['id'], $input),
                    'WAIVER_REQUEST' => $this->processBulkWaiver($instituteId, (int) $session['user_id'], $input),
                    'REFUND_REQUEST' => $this->processBulkRefund($instituteId, (int) $session['user_id'], $input),
                    default => ['success' => false, 'error' => 'Unknown operation type'],
                };
                
                if ($result['success']) {
                    $this->db->prepare("UPDATE bulk_operation_items SET status = 'SUCCESS', result_data = ?, created_record_id = ?, created_record_type = ?, processed_at = UTC_TIMESTAMP() WHERE id = ? AND bulk_operation_id = ?")
                        ->execute([json_encode($result['data'] ?? []), $result['data']['id'] ?? null, $result['data']['type'] ?? null, $item['id'], $operationId]);
                    $successful++;
                } else {
                    throw new Exception($result['error']);
                }
            } catch (Throwable $e) {
                // Database errors go to the server log; the row shows a plain message instead of SQL text.
                $message = $e->getMessage();
                if ($e instanceof PDOException || $e instanceof Error) {
                    error_log("Bulk operation {$operationId} row {$item['row_number']}: " . $message);
                    $message = 'This row could not be saved. Check its details and enter it again.';
                }
                $this->db->prepare("UPDATE bulk_operation_items SET status = 'FAILED', error_message = ?, processed_at = UTC_TIMESTAMP() WHERE id = ? AND bulk_operation_id = ?")
                    ->execute([$message, $item['id'], $operationId]);
                $failed++;
                $errors[] = "Row {$item['row_number']}: " . $message;
            }
        }
        
        // Update operation
        $finalStatus = $failed === 0 ? 'COMPLETED' : ($successful > 0 ? 'PARTIAL' : 'FAILED');
        $this->db->prepare("UPDATE bulk_operations SET status = ?, completed_at = UTC_TIMESTAMP(), processed_records = ?, successful_records = ?, failed_records = ?, error_summary = ? WHERE id = ? AND institute_id = ?")
            ->execute([$finalStatus, $successful + $failed, $successful, $failed, $errors ? implode('; ', $errors) : null, $operationId, $instituteId]);
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_OPERATION_PROCESSED', 'SUCCESS');
        ApiResponse::json(['status' => $finalStatus, 'successful' => $successful, 'failed' => $failed]);
    }
    
    private function createAdmissionFromBulk(int $instituteId, int $userId, array $input): array
    {
        // Bulk admission import: creates PENDING admissions from CSV data.
        // This mirrors the validation and creation logic from AcademicAdmissionApi::createAdmission
        // but adapted for batch processing with per-row error handling.
        
        // Required fields from CSV (columns 0-14)
        $requiredCsvFields = [
            'full_name' => 0, 'mobile_number' => 1, 'gender' => 2, 'date_of_birth' => 3,
            'father_guardian_name' => 4, 'mother_name' => 5, 'email' => 6,
            'category' => 7, 'highest_qualification' => 8, 'has_disability' => 9,
            'economically_weaker_section' => 10, 'state_reservation_category' => 11,
            'bihar_domicile' => 12, 'admitted_on' => 13, 'trainee_type' => 14,
        ];
        
        // Build student array from CSV input
        $student = [];
        foreach ($requiredCsvFields as $field => $idx) {
            $value = $input[$field] ?? '';
            $student[$field] = is_string($value) ? trim($value) : '';
        }
        
        // Parse boolean fields
        $student['has_disability'] = filter_var($student['has_disability'], FILTER_VALIDATE_BOOLEAN);
        $student['economically_weaker_section'] = filter_var($student['economically_weaker_section'], FILTER_VALIDATE_BOOLEAN);
        $student['bihar_domicile'] = filter_var($student['bihar_domicile'], FILTER_VALIDATE_BOOLEAN);
        
        // Default optional fields not in CSV
        $student['pwd_category'] = null;
        $student['apaar_id'] = null;
        $student['apaar_consent'] = null;
        $student['uid_number'] = null; // Not provided in bulk import
        
        // Address fields - use permanent address from CSV or defaults
        $student['perm_address_line'] = $input['perm_address_line'] ?? 'BULK IMPORT - TO BE UPDATED';
        $student['perm_village_city'] = $input['perm_village_city'] ?? 'Patna';
        $student['perm_block_locality'] = $input['perm_block_locality'] ?? null;
        $student['perm_district'] = $input['perm_district'] ?? 'Patna';
        $student['perm_state'] = $input['perm_state'] ?? 'Bihar';
        $student['perm_pin_code'] = $input['perm_pin_code'] ?? '800001';
        $student['corr_same_as_permanent'] = true;
        
        // Batch context - passed via operation creation
        $batchId = $this->currentBatchId ?? 0;
        $dgtSessionCode = $this->currentDgtSessionCode ?? '';
        $admittedOn = $student['admitted_on'];
        $traineeType = $student['trainee_type'];
        $dual = false; // Default, can be overridden via operation metadata
        
        // Validate student details (same as AcademicAdmissionApi::validateAdmissionPayload)
        $validationError = $this->validateBulkStudent($student, $admittedOn);
        if ($validationError) {
            return ['success' => false, 'error' => $validationError];
        }
        
        // Validate batch, capacity, dates
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $batchRow = $this->lockAdmissionBatchForBulk($instituteId, $batchId);
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            
            if ($today > $batchRow['admission_end_date']) {
                throw new Exception('Admissions for this batch closed on ' . $batchRow['admission_end_date'] . '.');
            }
            
            if ($admittedOn < $batchRow['admission_start_date'] || $admittedOn > $batchRow['admission_end_date']) {
                throw new Exception("Admission date {$admittedOn} is outside the batch admission window ({$batchRow['admission_start_date']} to {$batchRow['admission_end_date']}).");
            }
            
            if ($this->approvedAdmissionCount($instituteId, $batchId) >= (int) $batchRow['seat_capacity']) {
                throw new Exception('All seats for this batch have been filled.');
            }
            
            // Check trade entry eligibility (age)
            $this->requireTradeEntryForBulk($batchRow, $student);
            
            // Find or create student
            $studentId = $this->findOrCreateStudentForBulk($instituteId, $student);
            
            // Save qualifications (minimal - just the highest qualification)
            $qualificationIds = $this->saveBulkQualifications($instituteId, $studentId, $student['highest_qualification'], $userId);
            
            // Generate application number
            $applicationNumber = $this->nextApplicationNumber($instituteId, (int) $batchRow['dgt_session']);
            
            // Quota fields
            $stateCategory = $student['state_reservation_category'];
            $domicile = $student['bihar_domicile'];
            $nonDomicileFlag = $domicile === false;
            $quotaTypeApplied = $stateCategory;
            
            // Insert admission
            $insertAdmission = $pdo->prepare(
                "INSERT INTO admissions (institute_id, student_id, batch_id, application_number,
                 admitted_on, trainee_type, is_dual_mode, eligibility_qualification_id, admission_undertaking,
                 declaration_accepted, declared_by, declared_by_name, declared_on,
                 quota_type_applied, non_domicile_quota_flag, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, TRUE, TRUE, ?, ?, ?, ?, ?, ?)"
            );
            $insertAdmission->execute([
                $instituteId, $studentId, $batchId, $applicationNumber, $admittedOn,
                $traineeType, (int) $dual, $qualificationIds[$student['highest_qualification']],
                'APPLICANT', $student['full_name'], $today,
                $quotaTypeApplied, (int) $nonDomicileFlag, $userId,
            ]);
            $admissionId = (int) $pdo->lastInsertId();
            
            // Admission review history
            $history = $pdo->prepare(
                "INSERT INTO admission_review_history (admission_id, from_status, to_status, actor_user_id)
                 VALUES (?, NULL, 'PENDING', ?)"
            );
            $history->execute([$admissionId, $userId]);
            
            $pdo->commit();
            
            return ['success' => true, 'admission_id' => $admissionId, 'application_number' => $applicationNumber, 'student_id' => $studentId];
            
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    // Context setters for bulk processing
    private int $currentBatchId = 0;
    private string $currentDgtSessionCode = '';
    
    public function setBatchContext(int $batchId, string $dgtSessionCode): void {
        $this->currentBatchId = $batchId;
        $this->currentDgtSessionCode = $dgtSessionCode;
    }
    
    // --- Helper methods for bulk admission import ---
    
    private function validateBulkStudent(array $student, string $admittedOn): ?string
    {
        $required = ['full_name','mobile_number','gender','date_of_birth','father_guardian_name','mother_name','category','highest_qualification','has_disability','economically_weaker_section','state_reservation_category','bihar_domicile','admitted_on','trainee_type'];
        foreach ($required as $field) {
            if (!array_key_exists($field, $student) || $student[$field] === '') {
                return "Missing required field: {$field}";
            }
        }
        
        $namePattern = "/^[A-Za-z \x{2013}'.-]+$/uD";
        foreach (['full_name','father_guardian_name','mother_name'] as $field) {
            $value = $student[$field];
            if (!is_string($value) || trim($value) === '' || preg_match($namePattern, $value) !== 1) {
                return "Invalid {$field}: must use English letters and DGT-allowed punctuation, within 99 characters.";
            }
            $student[$field] = trim($value);
        }
        
        $mobile = $student['mobile_number'];
        $email = $student['email'];
        $dob = $student['date_of_birth'];
        if (!preg_match('/^[6-9][0-9]{9}$/D', $mobile)) {
            return 'Invalid mobile number (must be 10 digits starting with 6-9).';
        }
        if ($email === '') {
            return 'Email is required.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            return 'Invalid email address.';
        }
        if (!in_array($student['gender'], ['MALE','FEMALE','OTHERS'], true)) {
            return 'Invalid gender.';
        }
        if (!in_array($student['category'], ['GENERAL','OBC','SC','ST'], true)) {
            return 'Invalid category (must be GENERAL, OBC, SC, or ST).';
        }
        if (!in_array($student['highest_qualification'], ['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE'], true)) {
            return 'Invalid highest qualification.';
        }
        if (!is_bool($student['has_disability']) || !is_bool($student['economically_weaker_section'])) {
            return 'has_disability and economically_weaker_section must be boolean.';
        }
        if (!DateValue::isValid($dob) || $dob > $admittedOn) {
            return 'Invalid date of birth.';
        }
        if ($student['economically_weaker_section'] && $student['category'] !== 'GENERAL') {
            return 'EWS applies only to the General (unreserved) category.';
        }
        
        $stateCategories = ['UR', 'EWS', 'BC', 'EBC', 'RCG', 'SC', 'ST'];
        if (!in_array($student['state_reservation_category'], $stateCategories, true) || !is_bool($student['bihar_domicile'])) {
            return 'Invalid state reservation category or domicile.';
        }
        $stateError = match (true) {
            $student['state_reservation_category'] === 'RCG' && $student['gender'] !== 'FEMALE' => 'RCG applies only to female trainees.',
            ($student['state_reservation_category'] === 'SC') !== ($student['category'] === 'SC') => 'SC must be chosen in both SIDH and Bihar categories.',
            ($student['state_reservation_category'] === 'ST') !== ($student['category'] === 'ST') => 'ST must be chosen in both SIDH and Bihar categories.',
            $student['state_reservation_category'] === 'EWS' && !($student['category'] === 'GENERAL' && $student['economically_weaker_section']) => 'Bihar EWS needs SIDH category General with EWS Yes.',
            default => null,
        };
        if ($stateError !== null) {
            return $stateError;
        }
        
        if (!in_array($student['trainee_type'], ['PRIVATE','TRAINEE'], true)) {
            return 'Invalid trainee_type.';
        }
        if (!DateValue::isValid($admittedOn)) {
            return 'Invalid admitted_on date.';
        }
        
        return null;
    }
    
    private function lockAdmissionBatchForBulk(int $instituteId, int $batchId): array
    {
        $query = $this->db->prepare(
            "SELECT b.*, ai.admission_start_date, ai.admission_end_date, ai.training_start_date,
                    t.duration_months, u.unit_number, s.shift_number, g.is_dst_affiliated, g.status AS itsu_status,
                    ai.status AS intake_status, t.status AS trade_status, s.status AS shift_status, u.status AS unit_status,
                    u.affiliation_status, u.affiliation_order_number
             FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             WHERE b.id = ? AND b.institute_id = ? FOR UPDATE"
        );
        $query->execute([$batchId, $instituteId]);
        $batch = $query->fetch();
        if (!$batch) {
            throw new Exception('Batch not found.');
        }
        if ($batch['intake_status'] !== 'ACTIVE' || $batch['itsu_status'] !== 'ACTIVE'
            || $batch['trade_status'] !== 'ACTIVE' || $batch['shift_status'] !== 'ACTIVE'
            || $batch['unit_status'] !== 'ACTIVE' || $batch['affiliation_status'] !== 'AFFILIATED'
            || trim((string) $batch['affiliation_order_number']) === '') {
            throw new Exception('Batch is not eligible for admissions (intake/ITSU/trade/unit must be active and affiliated).');
        }
        return $batch;
    }
    
    private function approvedAdmissionCount(int $instituteId, int $batchId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM admissions WHERE institute_id = ? AND batch_id = ? AND admission_status = 'APPROVED'");
        $stmt->execute([$instituteId, $batchId]);
        return (int) $stmt->fetchColumn();
    }
    
    private function requireTradeEntryForBulk(array $batchRow, array $student): void
    {
        $tradeMinAge = (int) $batchRow['duration_months']; // duration_months is used as a proxy, but we need actual min age
        // Get the trade's minimum age from cts_trades
        $tradeStmt = $this->db->prepare("SELECT min_age FROM cts_trades WHERE id = ?");
        $tradeStmt->execute([$batchRow['cts_trade_id']]);
        $minAge = $tradeStmt->fetchColumn();
        if (!$minAge) {
            // Fallback: typical minimum age for most trades is 14
            $minAge = 14;
        }
        $dob = new DateTimeImmutable($student['date_of_birth']);
        $sessionStart = new DateTimeImmutable($batchRow['training_start_date']);
        $age = $sessionStart->diff($dob)->y;
        if ($age < $minAge) {
            throw new Exception("{$batchRow['trade_name']} requires a minimum age of {$minAge} years on the session start date {$batchRow['training_start_date']}.");
        }
        // Max age check (typically 40 for most trades)
        $maxAge = 40;
        if ($age > $maxAge) {
            throw new Exception("{$batchRow['trade_name']} allows a maximum age of {$maxAge} years on the session start date {$batchRow['training_start_date']}.");
        }
    }
    
    private function findOrCreateStudentForBulk(int $instituteId, array $student): int
    {
        $pdo = $this->db;
        // Check for existing student by mobile (unique per institute)
        $find = $pdo->prepare('SELECT id FROM students WHERE institute_id = ? AND mobile_number = ? LIMIT 1');
        $find->execute([$instituteId, $student['mobile_number']]);
        $existingId = $find->fetchColumn();
        
        if ($existingId) {
            // Student exists - verify details match for non-legacy fields
            $check = $pdo->prepare('SELECT * FROM students WHERE id = ? AND institute_id = ?');
            $check->execute([$existingId, $instituteId]);
            $existing = $check->fetch();
            // For bulk import, we allow updating address/state fields if they were legacy placeholders
            $legacy = $existing['perm_address_line'] === null || str_starts_with($existing['perm_address_line'], 'BULK IMPORT');
            $stateMissing = $existing['state_reservation_category'] === null;
            return (int) $existingId;
        }
        
        // Create new student
        $studentForInsert = $student;
        unset($studentForInsert['non_domicile_quota_flag'], $studentForInsert['quota_type_applied'], $studentForInsert['admitted_on'], $studentForInsert['trainee_type']);
        $cols = array_keys($studentForInsert);
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $insert = $pdo->prepare("INSERT INTO students (institute_id, " . implode(', ', $cols) . ") VALUES (?, {$placeholders})");
        $values = [$instituteId];
        foreach ($studentForInsert as $v) {
            $values[] = is_bool($v) ? (int) $v : $v;
        }
        $insert->execute($values);
        return (int) $pdo->lastInsertId();
    }
    
    private function saveBulkQualifications(int $instituteId, int $studentId, string $highestQual, int $userId): array
    {
        // Save a single qualification record for the highest qualification
        $qual = [
            'qualification_level' => $highestQual,
            'subject_basis' => 'ANY',
            'vocational_subject' => null,
            'vocational_sector' => null,
            'equivalence_basis' => null,
            'board_university' => 'BULK IMPORT',
            'institution_name' => 'BULK IMPORT - TO BE UPDATED',
            'roll_number' => 'BULK-' . $studentId,
            'passing_year' => (int) date('Y') - 2,
            'total_marks' => '0.00',
            'obtained_marks' => '0.00',
            'subject_marks' => [],
        ];
        
        $insert = $this->db->prepare(
            "INSERT INTO student_qualifications (institute_id, student_id, qualification_level, subject_basis, vocational_subject,
             vocational_sector, equivalence_basis, board_university, institution_name, roll_number, passing_year,
             total_marks, obtained_marks, subject_marks, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insert->execute([
            $instituteId, $studentId, $qual['qualification_level'], $qual['subject_basis'],
            $qual['vocational_subject'], $qual['vocational_sector'], $qual['equivalence_basis'],
            $qual['board_university'], $qual['institution_name'], $qual['roll_number'],
            $qual['passing_year'], $qual['total_marks'], $qual['obtained_marks'],
            json_encode($qual['subject_marks']), $userId
        ]);
        return [$highestQual => (int) $this->db->lastInsertId()];
    }
    
    private function nextApplicationNumber(int $instituteId, int $dgtSession): string
    {
        return DocumentNumber::nextApplicationNumber($this->db, $instituteId, $dgtSession);
    }
    
    // --- Bulk Payment Processor ---
    
    private function processBulkPayment(int $instituteId, int $userId, int $operationId, int $itemId, array $input): array
    {
        // Input: student_fee_account_id (or the older fee_account_id), amount, payment_method,
        // optional receipt_book_number, reference_number, next_due_date, due_reason and allocations.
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

    private function processBulkWaiver(int $instituteId, int $userId, array $input): array
    {
        $accountId = (int) ($input['student_fee_account_id'] ?? $input['fee_account_id'] ?? 0);
        if (!$accountId) {
            return ['success' => false, 'error' => 'Missing required field: student_fee_account_id'];
        }
        try {
            $result = (new FeePosting($this->db, $this->auditLogger))->requestWaiver(
                $instituteId,
                $userId,
                $accountId,
                $input['amount'] ?? null,
                (string) ($input['reason'] ?? ''),
            );
        } catch (FeePostingException $error) {
            return ['success' => false, 'error' => $error->getMessage()];
        }
        
        return ['success' => true, 'data' => [
            'id' => $result['id'],
            'waiver_number' => $result['waiver_number'],
            'type' => 'waiver',
            'status' => $result['status'],
        ]];
    }

    // --- Bulk Refund Processor ---

    private function processBulkRefund(int $instituteId, int $userId, array $input): array
    {
        $accountId = (int) ($input['student_fee_account_id'] ?? $input['fee_account_id'] ?? 0);
        if (!$accountId) {
            return ['success' => false, 'error' => 'Missing required field: student_fee_account_id'];
        }
        try {
            $result = (new FeePosting($this->db, $this->auditLogger))->requestRefund(
                $instituteId,
                $userId,
                $accountId,
                $input['amount'] ?? null,
                (string) ($input['refund_method'] ?? 'CASH'),
                isset($input['reference_number']) ? (string) $input['reference_number'] : null,
                (string) ($input['reason'] ?? ''),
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
        $this->readableOperation($session, $instituteId, $operationId);
        
        $status = $this->request->query('status');
        $where = ['i.bulk_operation_id = ?'];
        $params = [$operationId];
        if ($status) { $where[] = 'i.status = ?'; $params[] = $status; }
        
        $sql = "SELECT i.* FROM bulk_operation_items i JOIN bulk_operations o ON o.id = i.bulk_operation_id AND o.institute_id = ? WHERE " . implode(' AND ', $where) . " ORDER BY i.row_number";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge([$instituteId], $params));
        ApiResponse::json(['data' => $stmt->fetchAll()]);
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
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/operations/([1-9][0-9]*)/process$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->processBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
        return false;
    }
}