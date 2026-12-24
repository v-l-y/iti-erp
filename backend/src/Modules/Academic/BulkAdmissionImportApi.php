<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/AcademicAdmissionApi.php';

final class BulkAdmissionImportApi extends ApiModule
{
    // --- New admissions from one Excel file ---

    /**
     * The columns of the file: name => [required, how to fill it]. "Required" columns must be filled in every row; the
     * others are needed only in the case their note names. The admission form's own rules
     * (AdmissionApplications::saveNewAdmission) decide whether a row is accepted; nothing is filled in by default.
     */
    private const IMPORT_COLUMNS = [
        'full_name' => [true, 'English letters, as on the certificate'],
        'father_guardian_name' => [true, 'English letters'],
        'mother_name' => [true, 'English letters'],
        'date_of_birth' => [true, 'DD/MM/YYYY'],
        'gender' => [true, 'MALE, FEMALE or OTHERS'],
        'mobile_number' => [true, '10 digits, different for every trainee'],
        'email' => [false, 'Different for every trainee; may be left blank and added before DET upload'],
        'nationality' => [false, 'For example Indian'],
        'aadhaar_not_available' => [false, 'Yes only when the trainee has no Aadhaar; blank when awaited'],
        'uid_number' => [false, '12-digit Aadhaar number; needed when Aadhaar Not Available is No'],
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
        'admitted_on' => [true, 'Admission date, DD/MM/YYYY'],
        'trainee_type' => [false, 'REGULAR, DST or PRIVATE; blank follows the batch (DST batch: DST, otherwise Regular)'],
        'admission_source' => [false, 'MANAGEMENT, ITICAT_COUNSELLING or SPOT_MOPUP; blank when not known yet'],
        'medical_fitness_certified' => [false, 'Yes or No; recorded, not required for Principal approval'],
        'medical_certificate_number' => [false, 'Medical certificate number, when received'],
        'medical_certificate_issue_date' => [false, 'Medical certificate date: DD/MM/YYYY'],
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
        'ews_certificate_issue_date' => [false, 'EWS certificate date: DD/MM/YYYY'],
        'ews_certificate_authority' => [false, 'Authority that issued the EWS certificate'],
        'residential_certificate_number' => [false, 'Bihar residential certificate, may be added later'],
        'residential_certificate_issue_date' => [false, 'Residential certificate date: DD/MM/YYYY'],
        'residential_certificate_authority' => [false, 'Authority that issued the residential certificate'],
        'other_quota' => [false, 'NONE, EX_SERVICEMAN_WARD, FREEDOM_FIGHTER_WARD, SPORTS or OTHER'],
        'other_quota_detail' => [false, 'Certificate number or details of that quota'],
        'iticat_roll_number' => [false, 'For ITICAT_COUNSELLING'],
        'iticat_rank' => [false, 'ITICAT rank'],
        'iticat_registration_number' => [false, 'ITICAT registration number'],
        'allotment_letter_number' => [false, 'For ITICAT_COUNSELLING'],
        'allotment_round' => [false, 'For ITICAT_COUNSELLING: ROUND_1, ROUND_2, ROUND_3, MOP_UP or SPOT'],
        'tc_certificate_number' => [false, 'TC / character certificate number'],
        'tc_certificate_issue_date' => [false, 'TC / character certificate date: DD/MM/YYYY'],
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
    private const IMPORT_CAPITALS = ['full_name', 'father_guardian_name', 'mother_name', 'guardian_name'];
    private const IMPORT_MOBILES = ['mobile_number', 'alternate_mobile'];

    /** Column headings that are not simply the field name in words. */
    private const IMPORT_LABELS = [
        'full_name' => 'Student Name', 'father_guardian_name' => 'Father Name', 'mobile_number' => 'Mobile 1', 'alternate_mobile' => 'Mobile 2',
        'uid_number' => 'Aadhaar Number', 'category' => 'SIDH Category', 'economically_weaker_section' => 'EWS', 'state_reservation_category' => 'Bihar Category',
        'has_disability' => 'Disability', 'pwd_category' => 'Disability Type', 'pwd_percentage' => 'Disability Percentage', 'udid_number' => 'UDID Number',
        'qualification_level' => 'Eligibility Examination', 'qualification_name' => 'Other Qualification Name', 'board_university' => 'Board',
        'institution_name' => 'School Name', 'cgpa' => 'CGPA', 'admitted_on' => 'Admission Date',
        'bc_ebc_certificate_number' => 'Caste Certificate Number', 'bc_ebc_certificate_issue_date' => 'Caste Certificate Issue Date',
        'iticat_roll_number' => 'ITICAT Roll Number', 'iticat_rank' => 'ITICAT Rank', 'iticat_registration_number' => 'ITICAT Registration Number',
        'batch_code' => 'Batch',
    ];

    private static function label(string $name): string
    {
        return self::IMPORT_LABELS[$name]
            ?? str_replace(['Perm ', 'Ews ', 'Tc ', 'Iti ', 'Pin ', ' Of '], ['Permanent ', 'EWS ', 'TC ', 'ITI ', 'PIN ', ' of '], ucwords(str_replace('_', ' ', $name)));
    }

    /** The columns shown on the screen and written in the template: the required ones first, then the batch, then the rest. */
    public function importColumns(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $first = [];
        $rest = [];
        foreach (self::IMPORT_COLUMNS as $name => [$required, $note]) {
            $choices = in_array($name, self::IMPORT_YES_NO, true) ? ['Yes', 'No'] : array_values(array_diff(self::IMPORT_CHOICES[$name] ?? [], $name === 'trainee_type' ? ['TRAINEE'] : []));
            $column = ['name' => $name, 'label' => self::label($name), 'required' => $required, 'note' => $note, 'choices' => $choices,
                'format' => match (true) {
                    in_array($name, self::IMPORT_CAPITALS, true) => 'CAPITAL LETTERS',
                    $name === 'email' => 'small letters',
                    in_array($name, self::IMPORT_MOBILES, true) => '10 digits',
                    in_array($name, self::IMPORT_DATES, true) => 'DD/MM/YYYY',
                    $choices === ['Yes', 'No'] => 'Yes or No',
                    $choices !== [] => 'choose from the list',
                    default => null,
                }];
            if ($required) $first[] = $column;
            else $rest[] = $column;
        }
        $batch = ['name' => 'batch_code', 'label' => self::label('batch_code'), 'required' => true, 'note' => 'Already filled in by the template. Do not change it.', 'choices' => [], 'format' => 'already filled'];
        ApiResponse::json(['data' => [...$first, $batch, ...$rest]]);
    }

    /** Checks the file and saves nothing: each row with its error or null, and each batch with its free seats. */
    public function checkAdmissions(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $rows = $this->importRows();
        $this->db->beginTransaction();
        try {
            $checked = $this->saveRows($instituteId, (int) $session['user_id'], $rows);
        } catch (Throwable $error) {
            $this->importFailed($instituteId, $error, 'The file could not be checked because of a server error. Upload it again.');
        }
        $this->db->rollBack();
        ApiResponse::json(['data' => ['rows' => array_map(static fn(array $row): array => ['row' => $row['row'], 'error' => $row['error']], $checked['rows']), 'batches' => $checked['batches']]]);
    }

    /**
     * Saves every row as a PENDING application in one transaction (owner decision, 25 December 2026): the whole file is
     * saved, or, on any error, nothing. The file is kept in the bulk operation history only when it was saved.
     */
    public function importAdmissions(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $rows = $this->importRows();
        $actorId = (int) $session['user_id'];
        $this->db->beginTransaction();
        try {
            $saved = $this->saveRows($instituteId, $actorId, $rows)['rows'];
            foreach ($saved as $row) {
                if ($row['error'] !== null) ApiResponse::error('VALIDATION_FAILED', "Nothing was saved. Row {$row['row']}: {$row['error']}", 422);
            }
            $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, status, source_filename, total_records, processed_records,
                    successful_records, created_by, started_at, completed_at)
                 VALUES (?, 'ADMISSION_IMPORT', 'COMPLETED', 'new_admissions.xlsx', ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            )->execute([$instituteId, count($rows), count($rows), count($rows), $actorId]);
            $operationId = (int) $this->db->lastInsertId();
            $item = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, `row_number`, input_data, status, result_data, created_record_id, created_record_type, processed_at)
                 VALUES (?, ?, ?, 'SUCCESS', ?, ?, 'admission', UTC_TIMESTAMP())"
            );
            foreach ($rows as $index => $row) {
                // The Aadhaar number is only on the trainee record, encrypted; the history does not keep it.
                unset($row['uid_number']);
                $result = $saved[$index]['saved'];
                $item->execute([$operationId, $row['row'], json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    json_encode(['id' => $result['id'], 'application_number' => $result['application_number'], 'student_id' => $result['student_id'], 'type' => 'admission'], JSON_THROW_ON_ERROR),
                    $result['id']]);
            }
            $this->audit($actorId, null, $instituteId, 'BULK_OPERATION_PROCESSED', 'SUCCESS', 'bulk_operation', $operationId);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->importFailed($instituteId, $error, 'Nothing was saved because of a server error. Upload the file again.');
        }
        ApiResponse::json(['id' => $operationId, 'status' => 'COMPLETED', 'successful' => count($rows)], 201);
    }

    private function importFailed(int $instituteId, Throwable $error, string $message): never
    {
        if ($this->db->inTransaction()) $this->db->rollBack();
        error_log("Admission file of institute {$instituteId}: {$error->getMessage()}");
        ApiResponse::error('IMPORT_FAILED', $message, 500);
    }

    /**
     * The rows of the file, sent as `columns` (names) and `rows` (values in that order, the Excel row number first).
     *
     * @return list<array<string, mixed>>
     */
    private function importRows(): array
    {
        $body = $this->validatedBody();
        $columns = $body['columns'] ?? null;
        $lines = $body['rows'] ?? null;
        $known = [...array_keys(self::IMPORT_COLUMNS), 'batch_code'];
        if (!is_array($columns) || !array_is_list($columns) || array_filter($columns, static fn(mixed $name): bool => !in_array($name, $known, true)) !== []
            || count(array_unique($columns)) !== count($columns)) {
            ApiResponse::error('VALIDATION_FAILED', 'The columns of the file are not those of the template. Download the template again.', 422);
        }
        if (!is_array($lines) || !array_is_list($lines) || $lines === []) ApiResponse::error('VALIDATION_FAILED', 'The file has no trainee row.', 422);
        if (count($lines) > self::IMPORT_MAX_ROWS) ApiResponse::error('VALIDATION_FAILED', 'Maximum ' . self::IMPORT_MAX_ROWS . ' trainees per file.', 422);
        $rows = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !array_is_list($line) || count($line) !== count($columns) + 1) ApiResponse::error('VALIDATION_FAILED', 'A row of the file does not fit its columns.', 422);
            $row = ['row' => (int) array_shift($line)];
            foreach ($columns as $index => $name) {
                $value = is_string($line[$index]) || is_int($line[$index]) ? trim((string) preg_replace('/\s+/u', ' ', (string) $line[$index])) : '';
                if ($value === '') continue;
                if (in_array($name, self::IMPORT_CAPITALS, true) || $name === 'batch_code') $value = mb_strtoupper($value);
                if ($name === 'email') $value = strtolower($value);
                if ($name === 'uid_number' || in_array($name, self::IMPORT_MOBILES, true)) $value = str_replace(' ', '', $value);
                $row[$name] = $value;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Saves each row by the code of the admission form, inside the caller's transaction. A row with an error is undone
     * alone, so the check, which rolls everything back at the end, can name every wrong row by the real rules.
     *
     * @return array{rows: list<array<string, mixed>>, batches: list<array<string, mixed>>}
     */
    private function saveRows(int $instituteId, int $actorId, array $rows): array
    {
        $batches = [];
        $find = $this->db->prepare('SELECT id, batch_code FROM batches WHERE institute_id = ? AND batch_code = ?');
        foreach ($rows as $row) {
            $code = $row['batch_code'] ?? '';
            if ($code === '' || isset($batches[$code])) continue;
            $find->execute([$instituteId, $code]);
            $found = $find->fetch();
            $batches[$code] = ['id' => $found ? (int) $found['id'] : null, 'batch_code' => $found ? $found['batch_code'] : $code, 'free_seats' => 0, 'good' => 0,
                'error' => $found ? null : "Batch {$code} was not found. Download the template again."];
        }
        // Every batch is locked first and in one order, so two files cannot block each other.
        uasort($batches, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        $checks = new AdmissionChecks($this->db);
        foreach ($batches as &$batch) {
            if ($batch['id'] === null) continue;
            try {
                $locked = ApiResponse::capture(fn(): array => $checks->lockAdmissionBatch($instituteId, $batch['id']));
                $batch['free_seats'] = max(0, (int) $locked['seat_capacity'] - $checks->occupiedSeatCount($instituteId, $batch['id']));
                if (DateValue::todayIst() > $locked['admission_end_date']) $batch['error'] = 'Admissions for this batch closed on ' . AdmissionChecks::displayDate($locked['admission_end_date']) . '.';
            } catch (ApiResponseException $error) {
                $batch['error'] = $error->getMessage();
            }
        }
        unset($batch);

        $applications = new AdmissionApplications($this->db, $this->request);
        $results = [];
        foreach ($rows as $row) {
            $code = $row['batch_code'] ?? '';
            $result = ['row' => $row['row'], 'error' => $code === '' ? 'Batch is blank.' : $batches[$code]['error'], 'saved' => null];
            if ($result['error'] === null) {
                $this->db->exec('SAVEPOINT admission_row');
                try {
                    $result['saved'] = ApiResponse::capture(fn(): array => $applications->saveNewAdmission($instituteId, $actorId,
                        $this->admissionPayload($instituteId, ['batch_id' => $batches[$code]['id']] + $row)));
                    $batches[$code]['good']++;
                } catch (ApiResponseException | InvalidArgumentException $error) {
                    $this->db->exec('ROLLBACK TO SAVEPOINT admission_row');
                    $result['error'] = self::rowError($error);
                }
            }
            $results[] = $result;
        }
        return ['rows' => $results, 'batches' => array_values(array_map(static fn(array $batch): array => array_diff_key($batch, ['id' => true]), $batches))];
    }

    /** The message of a refused row, with the columns it is about. */
    private static function rowError(ApiResponseException|InvalidArgumentException $error): string
    {
        $details = [];
        foreach ($error instanceof ApiResponseException ? ($error->details['fields'] ?? []) : [] as $field => $text) {
            $details[] = $text === $error->getMessage() ? self::label((string) $field) : self::label((string) $field) . ": {$text}";
        }
        return $error->getMessage() . ($details === [] ? '' : ' [' . implode('; ', $details) . ']');
    }

    /**
     * One row of a CSV file queued before 25 December 2026 becomes one PENDING application. New files are saved at once
     * by importAdmissions(); this stays so that a file still waiting in the history can be processed.
     */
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
        } catch (ApiResponseException | InvalidArgumentException $error) {
            $this->forgetBulkUid($itemId, $itemClaim);
            return ['success' => false, 'error' => self::rowError($error)];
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

    /** Turns the text of one row into the admission form's request. Throws InvalidArgumentException naming the columns to correct. */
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
                if ($required) $problems[] = self::label($name) . " is blank";
                $row[$name] = null;
            } elseif (in_array($name, self::IMPORT_YES_NO, true)) {
                $row[$name] = match (strtoupper($value)) { 'YES', 'Y' => true, 'NO', 'N' => false, default => null };
                if ($row[$name] === null) $problems[] = self::label($name) . " must be Yes or No";
            } elseif (in_array($name, self::IMPORT_DATES, true)) {
                // Spreadsheets in India write 01-08-2026 as day, month, year.
                $row[$name] = preg_match('#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$#', $value, $m) === 1 ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : $value;
                if (!DateValue::isValid($row[$name])) $problems[] = self::label($name) . " must be a date as DD/MM/YYYY";
            } elseif (isset(self::IMPORT_CHOICES[$name])) {
                $row[$name] = strtoupper($value);
                if ($name !== 'blood_group') $row[$name] = preg_replace('/[\s-]+/', '_', $row[$name]);
                if (!in_array($row[$name], self::IMPORT_CHOICES[$name], true)) $problems[] = self::label($name) . " must be one of " . implode(', ', self::IMPORT_CHOICES[$name]);
            } else {
                $row[$name] = $value;
            }
        }
        // The form reports these two only as "Student details are invalid"; name them here.
        if ($row['mobile_number'] !== null && !preg_match('/^[6-9][0-9]{9}$/D', $row['mobile_number'])) $problems[] = 'Mobile 1 must be 10 digits beginning with 6 to 9';
        if ($row['email'] !== null && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) $problems[] = 'Email is not a valid address';
        $dst = (bool) $batchRow['is_dst_affiliated'];
        if ($row['trainee_type'] === ($dst ? 'REGULAR' : 'DST')) {
            $problems[] = $dst ? 'Trainee Type must be DST for this DST batch' : 'Trainee Type cannot be DST: this batch is not affiliated under DST';
        }
        $row['trainee_type'] = $row['trainee_type'] === 'PRIVATE' ? 'PRIVATE' : 'TRAINEE';
        if ($problems !== []) {
            throw new InvalidArgumentException(implode('; ', $problems) . '.');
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
                'uid_number' => isset($input['uid_cipher']) ? AadhaarVault::reveal((string) $input['uid_cipher']) : ($input['uid_number'] ?? null),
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
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/(check|import)$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $m[2] === 'check' ? $this->checkAdmissions($session, (int) $m[1]) : $this->importAdmissions($session, (int) $m[1]);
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
