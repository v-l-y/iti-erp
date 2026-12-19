<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/AcademicAdmissionApi.php';
require_once __DIR__ . '/../Fees/FeePosting.php';

final class BulkOperationsApi extends ApiModule
{
    // --- Admission CSV Import ---

    /**
     * The CSV columns, in template order: name => [required, how to fill it]. "Required" columns must be in the header
     * and filled in every row; the others are needed only in the case their note names. The admission form's own rules
     * (AdmissionApplications::saveNewAdmission) decide whether a row is accepted; nothing is filled in by default.
     */
    private const IMPORT_COLUMNS = [
        'full_name' => [true, 'English letters, as on the certificate'],
        'father_guardian_name' => [true, 'English letters'],
        'mother_name' => [true, 'English letters'],
        'date_of_birth' => [true, 'DD-MM-YYYY or YYYY-MM-DD'],
        'gender' => [true, 'MALE, FEMALE or OTHERS'],
        'mobile_number' => [true, '10 digits, different for every trainee'],
        'email' => [false, 'Different for every trainee; may be left blank and added before DET upload'],
        'nationality' => [false, 'For example Indian'],
        'aadhaar_not_available' => [false, 'Yes only when the trainee has no Aadhaar; blank when awaited'],
        'uid_number' => [false, '12-digit Aadhaar number; needed when aadhaar_not_available is No'],
        'category' => [true, 'SIDH category: GENERAL, OBC, SC or ST'],
        'economically_weaker_section' => [true, 'Yes or No; Yes only with GENERAL'],
        'state_reservation_category' => [false, 'Bihar category: UR, EWS, BC, EBC, RCG, SC or ST; blank when awaited'],
        'bihar_domicile' => [false, 'Yes or No; answer together with the Bihar category, or leave both blank'],
        'has_disability' => [true, 'Yes or No'],
        'perm_address_line' => [false, 'Permanent address: house, street or ward'],
        'perm_village_city' => [false, 'Village or city'],
        'perm_post_office' => [false, 'Post office'],
        'perm_police_station' => [false, 'Police station (thana)'],
        'perm_district' => [false, 'District'],
        'perm_state' => [false, 'State'],
        'perm_pin_code' => [false, '6-digit PIN code'],
        'highest_qualification' => [false, '8TH, 10TH, 12TH, DIPLOMA or GRADUATE_AND_ABOVE; blank takes the examination below'],
        'qualification_level' => [true, 'Examination used for the trade eligibility: 8TH, 10TH, 12TH, DIPLOMA, GRADUATE_AND_ABOVE or OTHER'],
        'qualification_name' => [false, 'For OTHER: the name of the qualification'],
        'subject_basis' => [true, 'SCIENCE_MATHEMATICS, VOCATIONAL_SAME_SECTOR, EQUIVALENT or OTHER'],
        'board_university' => [true, 'Board of that examination'],
        'institution_name' => [false, 'School or institute'],
        'passing_year' => [true, 'Four digits'],
        'qualification_roll_code' => [false, 'Roll code, for example of BSEB'],
        'qualification_roll_number' => [false, 'Roll number or certificate number: one of the two is needed'],
        'qualification_certificate_number' => [false, 'Roll number or certificate number: one of the two is needed'],
        'mathematics_passed' => [false, 'Yes or No; needed with SCIENCE_MATHEMATICS'],
        'science_passed' => [false, 'Yes or No; needed with SCIENCE_MATHEMATICS'],
        'vocational_subject' => [false, 'For VOCATIONAL_SAME_SECTOR: the subject'],
        'vocational_sector' => [false, 'For VOCATIONAL_SAME_SECTOR: its sector'],
        'equivalence_basis' => [false, 'For EQUIVALENT: the order or authority it is based on'],
        'result_type' => [false, 'MARKS, CGPA, GRADE or APPEARING (result awaited); blank takes it from the marks or CGPA'],
        'grade' => [false, 'For GRADE'],
        'total_marks' => [false, 'Total and obtained marks together, or the CGPA'],
        'obtained_marks' => [false, 'Total and obtained marks together, or the CGPA'],
        'cgpa' => [false, 'Out of 10, instead of marks'],
        'science_obtained_marks' => [false, 'Science marks on the 10th marksheet, obtained; needed with MARKS when the trade needs Science and Mathematics'],
        'science_total_marks' => [false, 'Science marks on the 10th marksheet, total; needed with MARKS when the trade needs Science and Mathematics'],
        'mathematics_obtained_marks' => [false, 'Mathematics marks on the 10th marksheet, obtained; needed with MARKS when the trade needs Science and Mathematics'],
        'mathematics_total_marks' => [false, 'Mathematics marks on the 10th marksheet, total; needed with MARKS when the trade needs Science and Mathematics'],
        'admitted_on' => [true, 'Admission date, DD-MM-YYYY or YYYY-MM-DD'],
        'trainee_type' => [false, 'REGULAR, DST or PRIVATE; blank follows the batch (DST batch: DST, otherwise Regular)'],
        'admission_source' => [false, 'MANAGEMENT, ITICAT_COUNSELLING or SPOT_MOPUP; blank when not known yet'],
        'medical_fitness_certified' => [false, 'Yes or No; recorded, not required for Principal approval'],
        'medical_certificate_number' => [false, 'Medical certificate number, when received'],
        'medical_certificate_issue_date' => [false, 'Medical certificate date: DD-MM-YYYY or YYYY-MM-DD'],
        'medical_certificate_issuer' => [false, 'Doctor / issuer of the medical certificate'],
        'admission_undertaking' => [false, 'Signed undertaking on file: Yes or No; can be recorded later'],
        'anti_ragging_undertaking' => [false, 'Signed undertaking on file: Yes or No; can be recorded later'],
        'declaration_accepted' => [false, 'Yes when the applicant or guardian has accepted the declaration'],
        'declared_by' => [false, 'APPLICANT or GUARDIAN; needed when the declaration is accepted'],
        'declared_by_name' => [false, 'Name of the person who signed; needed when the declaration is accepted'],
        'declared_place' => [false, 'Place of signing; needed when the declaration is accepted'],
        'perm_block_locality' => [false, 'Block or locality'],
        'guardian_name' => [false, 'When different from the father'],
        'alternate_mobile' => [false, '10 digits'],
        'marital_status' => [false, 'UNMARRIED, MARRIED, WIDOWED or DIVORCED'],
        'blood_group' => [false, 'For example B+'],
        'religion' => [false, 'HINDU, MUSLIM, CHRISTIAN, SIKH, BUDDHIST, JAIN or OTHER'],
        'pwd_category' => [false, 'With disability Yes: BLIND, DEAF, MOTOR_DISABILITY or MENTAL_DISABILITY'],
        'pwd_percentage' => [false, 'With disability Yes: 1 to 100'],
        'udid_number' => [false, 'With disability Yes: UDID or certificate number'],
        'bc_ebc_certificate_number' => [false, 'Caste certificate number, for SC, ST, BC, EBC and RCG'],
        'bc_ebc_certificate_issue_date' => [false, 'Caste certificate date, for SC, ST, BC, EBC and RCG'],
        'caste_certificate_authority' => [false, 'Issuing authority, for SC, ST, BC, EBC and RCG'],
        'ews_certificate_number' => [false, 'For EWS Yes'],
        'ews_certificate_issue_date' => [false, 'EWS certificate date: DD-MM-YYYY or YYYY-MM-DD'],
        'ews_certificate_authority' => [false, 'Authority that issued the EWS certificate'],
        'residential_certificate_number' => [false, 'Bihar residential certificate, may be added later'],
        'residential_certificate_issue_date' => [false, 'Residential certificate date: DD-MM-YYYY or YYYY-MM-DD'],
        'residential_certificate_authority' => [false, 'Authority that issued the residential certificate'],
        'other_quota' => [false, 'NONE, EX_SERVICEMAN_WARD, FREEDOM_FIGHTER_WARD, SPORTS or OTHER'],
        'other_quota_detail' => [false, 'Certificate number or details of that quota'],
        'iticat_roll_number' => [false, 'For ITICAT_COUNSELLING'],
        'iticat_rank' => [false, 'ITICAT rank'],
        'iticat_registration_number' => [false, 'ITICAT registration number'],
        'allotment_letter_number' => [false, 'For ITICAT_COUNSELLING'],
        'allotment_round' => [false, 'For ITICAT_COUNSELLING: ROUND_1, ROUND_2, ROUND_3, MOP_UP or SPOT'],
        'tc_certificate_number' => [false, 'TC / character certificate number'],
        'tc_certificate_issue_date' => [false, 'TC / character certificate date: DD-MM-YYYY or YYYY-MM-DD'],
        'tc_certificate_issuing_school' => [false, 'School that issued the TC / character certificate'],
        'previous_iti_training' => [false, 'Yes or No: previous ITI / CTS training taken'],
        'previous_iti_name' => [false, 'Previous ITI name, when previous training is Yes'],
        'previous_iti_trade' => [false, 'Previous trade'],
        'previous_iti_session' => [false, 'Previous session / year'],
        'previous_iti_enrolment_number' => [false, 'Previous enrolment / roll / certificate number'],
        'hostel_required' => [false, 'Yes or No'],
    ];

    private const IMPORT_YES_NO = ['aadhaar_not_available', 'economically_weaker_section', 'bihar_domicile', 'has_disability', 'mathematics_passed',
        'science_passed', 'medical_fitness_certified', 'admission_undertaking', 'anti_ragging_undertaking', 'declaration_accepted', 'hostel_required',
        'previous_iti_training'];

    private const IMPORT_DATES = ['date_of_birth', 'admitted_on', 'bc_ebc_certificate_issue_date',
        'medical_certificate_issue_date', 'ews_certificate_issue_date', 'residential_certificate_issue_date', 'tc_certificate_issue_date'];

    /** Columns that take a value from a fixed list, checked here only so that the message names the column. */
    private const IMPORT_CHOICES = [
        'gender' => ['MALE', 'FEMALE', 'OTHERS'],
        'category' => ['GENERAL', 'OBC', 'SC', 'ST'],
        'state_reservation_category' => ['UR', 'EWS', 'BC', 'EBC', 'RCG', 'SC', 'ST'],
        'highest_qualification' => ['8TH', '10TH', '12TH', 'DIPLOMA', 'GRADUATE_AND_ABOVE'],
        'qualification_level' => ['8TH', '10TH', '12TH', 'DIPLOMA', 'GRADUATE_AND_ABOVE', 'OTHER'],
        'result_type' => ['MARKS', 'CGPA', 'GRADE', 'APPEARING'],
        'subject_basis' => ['SCIENCE_MATHEMATICS', 'VOCATIONAL_SAME_SECTOR', 'EQUIVALENT', 'OTHER'],
        // TRAINEE is the SIDH name for Regular and DST; files made before 12.12.2026 use it.
        'trainee_type' => ['REGULAR', 'DST', 'PRIVATE', 'TRAINEE'],
        'admission_source' => ['MANAGEMENT', 'ITICAT_COUNSELLING', 'SPOT_MOPUP'],
        'declared_by' => ['APPLICANT', 'GUARDIAN'],
        'marital_status' => ['UNMARRIED', 'MARRIED', 'WIDOWED', 'DIVORCED'],
        'blood_group' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'],
        'religion' => ['HINDU', 'MUSLIM', 'CHRISTIAN', 'SIKH', 'BUDDHIST', 'JAIN', 'OTHER'],
        'pwd_category' => ['BLIND', 'DEAF', 'MOTOR_DISABILITY', 'MENTAL_DISABILITY'],
        'other_quota' => ['NONE', 'EX_SERVICEMAN_WARD', 'FREEDOM_FIGHTER_WARD', 'SPORTS', 'OTHER'],
        'allotment_round' => ['ROUND_1', 'ROUND_2', 'ROUND_3', 'MOP_UP', 'SPOT'],
    ];

    private const IMPORT_MAX_ROWS = 500;

    /** A worker that has not touched an operation/item for this long is treated as crashed. */
    private const BULK_STALE_MINUTES = 30;

    /** The column list shown on the screen and used for the downloadable template. */
    public function importColumns(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $columns = [];
        foreach (self::IMPORT_COLUMNS as $name => [$required, $note]) {
            $columns[] = ['name' => $name, 'required' => $required, 'note' => $note];
        }
        ApiResponse::json(['data' => $columns]);
    }

    public function importAdmissions(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');

        // A full file of 500 trainees is longer than an ordinary text field may be.
        $body = $this->validatedBody(1000000);
        $csvContent = $body['csv_content'] ?? null;
        $batchId = filter_var($body['batch_id'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($csvContent) || trim($csvContent) === '') {
            ApiResponse::error('VALIDATION_FAILED', 'CSV content is required.', 422);
        }
        if (!$batchId) {
            ApiResponse::error('VALIDATION_FAILED', 'Valid batch_id is required.', 422);
        }
        $batchCheck = $this->db->prepare("SELECT id FROM batches WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'");
        $batchCheck->execute([$batchId, $instituteId]);
        if (!$batchCheck->fetchColumn()) {
            ApiResponse::error('BATCH_NOT_FOUND', 'Active batch not found.', 404);
        }
        $rows = $this->parseAdmissionCsv($csvContent);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, source_filename, total_records, created_by)
                 VALUES (?, 'ADMISSION_IMPORT', 'admissions_import.csv', ?, ?)"
            );
            $stmt->execute([$instituteId, count($rows), $session['user_id']]);
            $operationId = (int) $this->db->lastInsertId();
            $itemStmt = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, row_number, input_data, status) VALUES (?, ?, ?, 'PENDING')"
            );
            foreach ($rows as $number => $row) {
                // The Aadhaar number waits for processing encrypted, like the one on the trainee record.
                $uid = (string) preg_replace('/\s+/', '', $row['uid_number'] ?? '');
                unset($row['uid_number']);
                if ($uid !== '') {
                    $row['uid_cipher'] = AadhaarVault::protect($uid)['uid_cipher'];
                }
                $itemStmt->execute([$operationId, $number, json_encode(['batch_id' => $batchId] + $row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }

        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_ADMISSION_IMPORT_STARTED', 'SUCCESS');
        ApiResponse::json(['id' => $operationId, 'total_records' => count($rows), 'status' => 'PENDING'], 201);
    }

    /**
     * Reads the CSV by its header row, in any column order. The whole file is refused when a required column is
     * missing or a column is not known, so a shifted or misspelt column can never be saved under another field.
     *
     * @return array<int, array<string, string>> rows keyed by their row number in the file (the header is row 1)
     */
    private function parseAdmissionCsv(string $content): array
    {
        $content = preg_replace('/^\x{FEFF}/u', '', $content);
        if ($content === null) {
            ApiResponse::error('VALIDATION_FAILED', 'The CSV file must be saved as UTF-8 text (in Excel: CSV UTF-8).', 422);
        }
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $content);
        rewind($stream);
        $header = array_map(static fn($name): string => strtolower(trim((string) $name)), fgetcsv($stream, null, ',', '"', '') ?: []);
        while ($header !== [] && end($header) === '') array_pop($header);
        $required = array_keys(array_filter(self::IMPORT_COLUMNS, static fn(array $column): bool => $column[0]));
        $list = static fn(array $names): string => implode(', ', array_map(static fn(string $name): string => $name === '' ? '(blank)' : mb_substr($name, 0, 60), $names));
        $missing = array_diff($required, $header);
        $unknown = array_diff($header, array_keys(self::IMPORT_COLUMNS));
        $repeated = array_diff(array_keys(array_filter(array_count_values($header), static fn(int $count): bool => $count > 1)), $unknown);
        $problems = array_filter([
            $missing === [] ? null : 'missing: ' . $list($missing),
            $unknown === [] ? null : 'not known: ' . $list($unknown),
            $repeated === [] ? null : 'repeated: ' . $list($repeated),
        ]);
        if ($problems !== []) {
            ApiResponse::error('CSV_COLUMNS_INVALID', 'The first row must hold the column names of the template. Columns ' . implode('; ', $problems) . '.', 422);
        }
        $rows = [];
        for ($number = 2; ($fields = fgetcsv($stream, null, ',', '"', '')) !== false; $number++) {
            $fields = array_map(static fn($value): string => trim((string) $value), $fields);
            if (implode('', $fields) === '') continue;
            if (implode('', array_slice($fields, count($header))) !== '') {
                ApiResponse::error('CSV_COLUMNS_INVALID', "Row {$number} has more values than the header. Put a value that contains a comma in double quotes.", 422);
            }
            $rows[$number] = array_combine($header, array_slice(array_pad($fields, count($header), ''), 0, count($header)));
        }
        fclose($stream);
        if ($rows === []) {
            ApiResponse::error('VALIDATION_FAILED', 'No data rows found in CSV.', 422);
        }
        if (count($rows) > self::IMPORT_MAX_ROWS) {
            ApiResponse::error('VALIDATION_FAILED', 'Maximum ' . self::IMPORT_MAX_ROWS . ' trainees per import.', 422);
        }
        return $rows;
    }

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
             ORDER BY i.row_number"
        );
        $itemsStmt->execute([$instituteId, $operationId]);
        $items = $itemsStmt->fetchAll();
        
        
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
                    'ADMISSION_IMPORT' => $this->createAdmissionFromBulk($instituteId, (int) $session['user_id'], (int) $operationId, (int) $item['id'], $input, $createdId, $itemClaim),
                    'PAYMENT_POSTING' => $this->processBulkPayment($instituteId, $session['user_id'], (int) $operationId, (int) $item['id'], $input),
                    'WAIVER_REQUEST' => $this->processBulkWaiver($instituteId, (int) $session['user_id'], $input, (int) $operationId, (int) $item['id'], $interrupted),
                    'REFUND_REQUEST' => $this->processBulkRefund($instituteId, (int) $session['user_id'], $input, (int) $operationId, (int) $item['id'], $interrupted),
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
        $errorStmt = $this->db->prepare("SELECT row_number, error_message FROM bulk_operation_items WHERE bulk_operation_id = ? AND status = 'FAILED' ORDER BY row_number");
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
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_OPERATION_PROCESSED', 'SUCCESS');
        ApiResponse::json(['status' => $finalStatus, 'successful' => $successful, 'failed' => $failed]);
    }
    
    /** One CSV row becomes one PENDING application, saved by the same code as the admission form. */
    private function createAdmissionFromBulk(int $instituteId, int $userId, int $operationId, int $itemId, array $input, ?int $existingAdmissionId = null, string $itemClaim = ''): array
    {
        // A previous worker may have committed the admission and marked the item in the same transaction.
        if ($existingAdmissionId !== null && $existingAdmissionId > 0) {
            $existing = $this->db->prepare('SELECT id, application_number, student_id FROM admissions WHERE id = ? AND institute_id = ?');
            $existing->execute([$existingAdmissionId, $instituteId]);
            $row = $existing->fetch();
            if ($row) {
                return ['success' => true, 'data' => [
                    'id' => (int) $row['id'],
                    'application_number' => $row['application_number'],
                    'student_id' => (int) $row['student_id'],
                    'type' => 'admission',
                ]];
            }
        }

        try {
            $payload = $this->admissionPayload($instituteId, $input);
            // Mark the item inside the admission's own transaction. A crash after commit therefore
            // leaves the created admission id on the PROCESSING item, allowing an exact reconcile.
            $markItem = function (int $admissionId, int $studentId, string $applicationNumber) use ($operationId, $itemId, $itemClaim): void {
                $result = ['id' => $admissionId, 'application_number' => $applicationNumber, 'student_id' => $studentId, 'type' => 'admission'];
                $mark = $this->db->prepare(
                    "UPDATE bulk_operation_items
                     SET created_record_id = ?, created_record_type = 'admission', result_data = ?,
                         input_data = JSON_REMOVE(input_data, '$.uid_cipher')
                     WHERE id = ? AND bulk_operation_id = ? AND status = 'PROCESSING' AND claim_token = ?"
                );
                $mark->execute([$admissionId, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $itemId, $operationId, $itemClaim]);
                if ($mark->rowCount() !== 1) {
                    throw new RuntimeException('The bulk item is no longer owned by this worker.');
                }
            };
            $saved = ApiResponse::capture(
                fn(): array => (new AdmissionApplications($this->db, $this->request))->saveNewAdmission($instituteId, $userId, $payload, $markItem)
            );
        } catch (ApiResponseException $error) {
            $this->forgetBulkUid($itemId, $itemClaim);
            $details = [];
            foreach ($error->details['fields'] ?? [] as $field => $text) {
                $details[] = $text === $error->getMessage() ? $field : "{$field}: {$text}";
            }
            return ['success' => false, 'error' => $error->getMessage() . ($details === [] ? '' : ' [' . implode('; ', $details) . ']')];
        } catch (InvalidArgumentException $error) {
            $this->forgetBulkUid($itemId, $itemClaim);
            return ['success' => false, 'error' => $error->getMessage()];
        } catch (Throwable $error) {
            $this->forgetBulkUid($itemId, $itemClaim);
            throw $error;
        }
        return ['success' => true, 'data' => [
            'id' => $saved['id'],
            'application_number' => $saved['application_number'],
            'student_id' => $saved['student_id'],
            'type' => 'admission',
        ]];
    }

    /** Turns CSV text into the admission form's request. Throws InvalidArgumentException naming the columns to correct. */
    private function admissionPayload(int $instituteId, array $input): array
    {
        $batch = $this->db->prepare(
            'SELECT acs.session_code, g.is_dst_affiliated
             FROM batches b
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             WHERE b.id = ? AND b.institute_id = ?'
        );
        $batch->execute([(int) ($input['batch_id'] ?? 0), $instituteId]);
        $batchRow = $batch->fetch();
        if (!$batchRow) {
            throw new InvalidArgumentException('Batch not found.');
        }

        $problems = [];
        $row = [];
        foreach (self::IMPORT_COLUMNS as $name => [$required]) {
            $value = trim((string) ($input[$name] ?? ''));
            if ($value === '') {
                if ($required) $problems[] = "{$name} is blank";
                $row[$name] = null;
            } elseif (in_array($name, self::IMPORT_YES_NO, true)) {
                $row[$name] = match (strtoupper($value)) { 'YES', 'Y' => true, 'NO', 'N' => false, default => null };
                if ($row[$name] === null) $problems[] = "{$name} must be Yes or No";
            } elseif (in_array($name, self::IMPORT_DATES, true)) {
                // Spreadsheets in India write 01-08-2026 as day, month, year.
                $row[$name] = preg_match('#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$#', $value, $m) === 1 ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : $value;
                if (!DateValue::isValid($row[$name])) $problems[] = "{$name} must be a date as DD-MM-YYYY or YYYY-MM-DD";
            } elseif (isset(self::IMPORT_CHOICES[$name])) {
                $row[$name] = strtoupper($value);
                if ($name !== 'blood_group') $row[$name] = preg_replace('/[\s-]+/', '_', $row[$name]);
                if (!in_array($row[$name], self::IMPORT_CHOICES[$name], true)) $problems[] = "{$name} must be one of " . implode(', ', self::IMPORT_CHOICES[$name]);
            } else {
                $row[$name] = $value;
            }
        }
        // The form reports these two only as "Student details are invalid"; name them here.
        if ($row['mobile_number'] !== null && !preg_match('/^[6-9][0-9]{9}$/D', $row['mobile_number'])) $problems[] = 'mobile_number must be 10 digits beginning with 6 to 9';
        if ($row['email'] !== null && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) $problems[] = 'email is not a valid address';
        $dst = (bool) $batchRow['is_dst_affiliated'];
        if ($row['trainee_type'] === ($dst ? 'REGULAR' : 'DST')) {
            $problems[] = $dst ? 'trainee_type must be DST for this DST batch' : 'trainee_type cannot be DST: this batch is not affiliated under DST';
        }
        $row['trainee_type'] = $row['trainee_type'] === 'PRIVATE' ? 'PRIVATE' : 'TRAINEE';
        if ($problems !== []) {
            throw new InvalidArgumentException('Correct these columns: ' . implode('; ', $problems) . '.');
        }

        $subjectMarks = [];
        foreach (['Science', 'Mathematics'] as $subject) {
            $marks = [$row[strtolower($subject) . '_total_marks'], $row[strtolower($subject) . '_obtained_marks']];
            if ($marks !== [null, null]) $subjectMarks[] = ['subject' => $subject, 'max_marks' => $marks[0], 'obtained_marks' => $marks[1]];
        }
        $pick = static fn(array $names): array => array_intersect_key($row, array_flip($names));
        return [
            ...$pick(['admitted_on', 'trainee_type', 'admission_source', 'medical_fitness_certified', 'admission_undertaking', 'anti_ragging_undertaking',
                'bc_ebc_certificate_number', 'bc_ebc_certificate_issue_date', 'caste_certificate_authority', 'ews_certificate_number', 'residential_certificate_number',
                'medical_certificate_number', 'medical_certificate_issue_date', 'medical_certificate_issuer',
                'ews_certificate_issue_date', 'ews_certificate_authority', 'residential_certificate_issue_date', 'residential_certificate_authority',
                'tc_certificate_number', 'tc_certificate_issue_date', 'tc_certificate_issuing_school',
                'previous_iti_training', 'previous_iti_name', 'previous_iti_trade', 'previous_iti_session', 'previous_iti_enrolment_number',
                'other_quota', 'other_quota_detail', 'iticat_roll_number', 'iticat_rank', 'iticat_registration_number', 'allotment_letter_number',
                'allotment_round', 'hostel_required']),
            'batch_id' => (int) $input['batch_id'],
            'dgt_session_code' => (string) $batchRow['session_code'],
            'is_dual_mode' => $dst,
            'student' => [
                ...$pick(['full_name', 'father_guardian_name', 'mother_name', 'date_of_birth', 'gender', 'mobile_number', 'email', 'nationality',
                    'aadhaar_not_available', 'category', 'economically_weaker_section', 'state_reservation_category', 'bihar_domicile', 'has_disability',
                    'highest_qualification', 'perm_address_line', 'perm_village_city', 'perm_post_office', 'perm_police_station', 'perm_block_locality',
                    'perm_district', 'perm_state', 'perm_pin_code', 'guardian_name', 'alternate_mobile', 'marital_status', 'blood_group', 'religion',
                    'pwd_category', 'pwd_percentage', 'udid_number']),
                'uid_number' => isset($input['uid_cipher']) ? AadhaarVault::reveal((string) $input['uid_cipher']) : null,
                // The file carries one address; another correspondence address, bank details and APAAR are added through Edit.
                'corr_same_as_permanent' => true,
            ],
            'qualifications' => [[
                ...$pick(['qualification_level', 'qualification_name', 'subject_basis', 'vocational_subject', 'vocational_sector', 'equivalence_basis', 'board_university',
                    'institution_name', 'passing_year', 'result_type', 'grade', 'total_marks', 'obtained_marks', 'cgpa', 'mathematics_passed', 'science_passed']),
                'subject_marks' => $subjectMarks,
                'roll_code' => $row['qualification_roll_code'],
                'roll_number' => $row['qualification_roll_number'],
                'certificate_number' => $row['qualification_certificate_number'],
            ]],
            'eligibility_qualification' => $row['qualification_level'],
            'declaration' => ['accepted' => $row['declaration_accepted'], 'declared_by' => $row['declared_by'],
                'declared_by_name' => $row['declared_by_name'], 'place' => $row['declared_place']],
        ];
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

    /** Remove an import row's encrypted Aadhaar after a definitive row failure (never after a crash). */
    private function forgetBulkUid(int $itemId, string $itemClaim = ''): void
    {
        $this->db->prepare("UPDATE bulk_operation_items SET input_data = JSON_REMOVE(input_data, '$.uid_cipher') WHERE id = ? AND (claim_token = ? OR ? = '')")->execute([$itemId, $itemClaim, $itemClaim]);
    }

    private function bulkStoredReason(string $reason, int $operationId, int $itemId): string
    {
        $reason = trim($reason);
        if ($reason === '' || $operationId <= 0 || $itemId <= 0) return $reason;
        return $reason . "\n\nBulk request " . self::bulkRequestMarker($operationId, $itemId);
    }

    /** @return array{id:int,number:string,status:string}|null */
    private function existingBulkRequest(string $table, string $numberColumn, int $instituteId, int $accountId, string $storedReason): ?array
    {
        // $table and $numberColumn are fixed literals supplied by the two callers, never request input.
        $stmt = $this->db->prepare(
            "SELECT id, {$numberColumn} AS number, status FROM {$table}
             WHERE institute_id = ? AND student_fee_account_id = ? AND reason = ? ORDER BY id LIMIT 1"
        );
        $stmt->execute([$instituteId, $accountId, $storedReason]);
        $row = $stmt->fetch();
        return $row ? ['id' => (int) $row['id'], 'number' => (string) $row['number'], 'status' => (string) $row['status']] : null;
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
    private function feeAccountsById(int $instituteId, array $accountIds): array
    {
        $accountIds = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
        if ($accountIds === []) return [];
        $marks = implode(',', array_fill(0, count($accountIds), '?'));
        $query = $this->db->prepare(
            "SELECT f.id, f.account_status, f.next_due_date, st.full_name, ad.application_number,
                    COALESCE((SELECT SUM(l.debit_amount - l.credit_amount) FROM student_fee_ledger_entries l
                              WHERE l.institute_id = f.institute_id AND l.student_fee_account_id = f.id), 0) AS balance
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
     */
    private function requireUsableFeeRows(int $userId, int $instituteId, string $type, array $rows): void
    {
        $accounts = $this->feeAccountsById($instituteId, array_map(
            static fn($row) => is_array($row) && is_scalar($row['student_fee_account_id'] ?? null) ? $row['student_fee_account_id'] : 0, $rows));
        $canChangeDueDate = $this->instituteAuthorizer->allows($userId, $instituteId, 'fees.sensitive');
        $methods = $type === 'REFUND_REQUEST' ? ['CASH','UPI','BANK_TRANSFER','OTHER'] : ['CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER'];
        $text = static fn($value): string => is_scalar($value) ? trim((string) $value) : '';
        $used = [];
        $needsDrawer = false;
        $problems = [];
        foreach (array_values($rows) as $index => $row) {
            $row = is_array($row) ? $row : [];
            $accountId = (int) $text($row['student_fee_account_id'] ?? '');
            $account = $accounts[$accountId] ?? null;
            $amount = Money::parseCents($row['amount'] ?? null);
            $found = [];
            if ($account === null) $found[] = 'choose the trainee';
            elseif ($account['account_status'] !== 'OPEN' && $type !== 'REFUND_REQUEST') $found[] = 'the fee account is closed';
            if ($amount === false || $amount < 1) $found[] = 'enter the amount';
            if ($type !== 'WAIVER_REQUEST') {
                $method = $text($row[$type === 'REFUND_REQUEST' ? 'refund_method' : 'payment_method'] ?? '');
                $reference = $text($row['reference_number'] ?? '');
                if (!in_array($method, $methods, true)) $found[] = 'choose the method';
                if (strlen($reference) > 100) $found[] = 'the reference number is too long';
                if ($type === 'PAYMENT_POSTING') {
                    if ($reference === '' && in_array($method, ['UPI','BANK_TRANSFER','CARD','CHEQUE'], true)) $found[] = 'enter the transaction or cheque number';
                    if ($method === 'CASH') $needsDrawer = true;
                }
            }
            if ($type !== 'PAYMENT_POSTING' && $text($row['reason'] ?? '') === '') $found[] = 'enter the reason';
            if ($account !== null && $amount !== false && $amount > 0) {
                // Several rows may name one trainee; together they must fit the balance (or the credit, for a refund).
                $used[$accountId] = ($used[$accountId] ?? 0) + $amount;
                $balance = Money::parseSignedCents((string) $account['balance']);
                $limit = max(0, $type === 'REFUND_REQUEST' ? -$balance : $balance);
                if ($used[$accountId] > $limit) {
                    $found[] = 'the amount is more than the ' . ($type === 'REFUND_REQUEST' ? 'available credit' : 'balance') . ' of Rs. ' . Money::formatCents($limit);
                } elseif ($type === 'PAYMENT_POSTING') {
                    $due = $text($row['next_due_date'] ?? '');
                    $recorded = $account['next_due_date'];
                    if ($due !== '' && !DateValue::isValid($due)) {
                        $found[] = 'the next due date is not valid';
                    } elseif ($used[$accountId] < $limit) {
                        if ($due === '' && $recorded === null) $found[] = 'enter the next due date for the remaining balance';
                        if ($due !== '' && $recorded !== null && $due !== $recorded && !$canChangeDueDate) $found[] = "only the Principal can change the due date; leave it empty to keep {$recorded}";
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
                "INSERT INTO bulk_operation_items (bulk_operation_id, row_number, input_data, status) VALUES (?, ?, ?, 'PENDING')"
            );
            foreach ($payments as $index => $payment) {
                $itemStmt->execute([$operationId, $index + 1, json_encode($payment, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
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
        $this->requireUsableFeeRows((int) $session['user_id'], $instituteId, $operationType, $requests);
        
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
                $itemStmt->execute([$operationId, $index + 1, json_encode($request, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }
            
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, "BULK_{$operationType}_STARTED", 'SUCCESS');
        ApiResponse::json(['id' => $operationId, 'total_records' => count($requests), 'status' => 'PENDING'], 201);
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
                $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_OPERATION_CANCELLED', 'SUCCESS');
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
        
        $sql = "SELECT i.* FROM bulk_operation_items i JOIN bulk_operations o ON o.id = i.bulk_operation_id AND o.institute_id = ? WHERE " . implode(' AND ', $where) . " ORDER BY i.row_number";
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
            $accounts = $this->feeAccountsById($instituteId, array_map($accountOf, $rows));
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
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/import$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->importAdmissions($session, (int) $m[1]);
            return true;
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/columns$#', $path, $m) === 1 && $method === 'GET') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->importColumns($session, (int) $m[1]);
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
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/operations/([1-9][0-9]*)/cancel$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->cancelBulkOperation($session, (int) $m[1], (int) $m[2]);
            return true;
        }
        
        return false;
    }
}
