<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/AcademicAdmissionApi.php';
require_once __DIR__ . '/OldAdmissionImportApi.php';

final class BulkAdmissionImportApi extends ApiModule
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
                "INSERT INTO bulk_operation_items (bulk_operation_id, `row_number`, input_data, status) VALUES (?, ?, ?, 'PENDING')"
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

        $this->audit((int) $session['user_id'], null, $instituteId, 'BULK_ADMISSION_IMPORT_STARTED', 'SUCCESS', 'bulk_operation', $operationId);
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

    /** One CSV row becomes one PENDING application, saved by the same code as the admission form. */
    public function createAdmissionFromBulk(int $instituteId, int $userId, int $operationId, int $itemId, array $input, ?int $existingAdmissionId = null, string $itemClaim = ''): array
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

        // Rows of an old admission file carry fewer details and are approved at once by the Principal.
        $old = !empty($input['old_data']);
        try {
            $markItem = fn(int $admissionId, int $studentId, string $applicationNumber) => $this->markItem($operationId, $itemId, $itemClaim, $admissionId, $studentId, $applicationNumber);
            $payload = $old ? $input : $this->admissionPayload($instituteId, $input);
            $saved = ApiResponse::capture(
                fn(): array => $old
                    ? (new OldAdmissionImportApi($this->db, $this->request))->saveOldAdmission($instituteId, $userId, $payload, $markItem)
                    : (new AdmissionApplications($this->db, $this->request))->saveNewAdmission($instituteId, $userId, $payload, $markItem)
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

    /**
     * Mark the item inside the admission's own transaction. A crash after commit therefore
     * leaves the created admission id on the PROCESSING item, allowing an exact reconcile.
     */
    private function markItem(int $operationId, int $itemId, string $itemClaim, int $admissionId, int $studentId, string $applicationNumber): void
    {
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

    /** Remove an import row's encrypted Aadhaar after a definitive row failure (never after a crash). */
    private function forgetBulkUid(int $itemId, string $itemClaim = ''): void
    {
        $this->db->prepare("UPDATE bulk_operation_items SET input_data = JSON_REMOVE(input_data, '$.uid_cipher') WHERE id = ? AND (claim_token = ? OR ? = '')")->execute([$itemId, $itemClaim, $itemClaim]);
    }

    public function admissionImportRoutes(string $method, string $path, ?array $session): bool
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

        return false;
    }
}
