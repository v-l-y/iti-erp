<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/AcademicAdmissionApi.php';

final class BulkAdmissionImportApi extends ApiModule
{
    // --- New admissions from one Excel file ---

    private const IMPORT_MAX_ROWS = 500;

    /** Column headings that are not simply the field name in words. */
    private const IMPORT_LABELS = [
        'full_name' => 'Trainee Name', 'father_guardian_name' => 'Father Name', 'mobile_number' => 'Mobile Number', 'alternate_mobile' => 'Alternate Mobile', 'email' => 'Email ID',
        'uid_number' => 'UID / Aadhaar Number', 'category' => 'Category (SIDH)', 'economically_weaker_section' => 'EWS', 'state_reservation_category' => 'Bihar Category',
        'has_disability' => 'Disability', 'pwd_category' => 'PwD Category', 'pwd_percentage' => 'Disability Percentage', 'udid_number' => 'UDID Number',
        'qualification_level' => 'Qualification', 'qualification_name' => 'Other Qualification Name', 'board_university' => 'Board / University',
        'institution_name' => 'School Name', 'cgpa' => 'CGPA', 'admitted_on' => 'Admission Date',
        'bc_ebc_certificate_number' => 'Caste Certificate Number', 'bc_ebc_certificate_issue_date' => 'Caste Certificate Issue Date',
        'iticat_roll_number' => 'ITICAT Roll Number', 'iticat_rank' => 'ITICAT Rank', 'iticat_registration_number' => 'ITICAT Registration Number',
    ];

    private static function label(string $name): string
    {
        return self::IMPORT_LABELS[$name]
            ?? str_replace(['Perm ', 'Ews ', 'Tc ', 'Iti ', 'Pin ', ' Of '], ['Permanent ', 'EWS ', 'TC ', 'ITI ', 'PIN ', ' of '], ucwords(str_replace('_', ' ', $name)));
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
        ApiResponse::json(['data' => ['rows' => array_map(static fn(array $row): array => ['row' => $row['row'], 'error' => $row['error']], $checked)]]);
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
            $saved = $this->saveRows($instituteId, $actorId, $rows);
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
                // Only enough to recognise the row: the Aadhaar and bank account numbers stay on the trainee record, encrypted.
                $kept = ['full_name' => $row['student']['full_name'], 'mobile_number' => $row['student']['mobile_number'], 'batch_id' => $row['batch_id']];
                $result = $saved[$index]['saved'];
                $item->execute([$operationId, $row['row'], json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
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
     * The rows of the file: each is the admission form's own request, with the Excel row number as `row`.
     *
     * @return list<array<string, mixed>>
     */
    private function importRows(): array
    {
        $items = $this->validatedBody()['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === []) ApiResponse::error('VALIDATION_FAILED', 'The file has no trainee row.', 422);
        if (count($items) > self::IMPORT_MAX_ROWS) ApiResponse::error('VALIDATION_FAILED', 'Maximum ' . self::IMPORT_MAX_ROWS . ' trainees per file.', 422);
        foreach ($items as $item) {
            if (!is_array($item) || !is_int($item['row'] ?? null) || !is_int($item['batch_id'] ?? null)) {
                ApiResponse::error('VALIDATION_FAILED', 'Every row needs its Excel row number and its batch.', 422);
            }
        }
        return $items;
    }

    /**
     * Saves each row by the code of the admission form, inside the caller's transaction. A row with an error is undone
     * alone, so the check, which rolls everything back at the end, can name every wrong row by the real rules.
     *
     * @return list<array<string, mixed>>
     */
    private function saveRows(int $instituteId, int $actorId, array $rows): array
    {
        // Every batch is locked first and in one order, so two files cannot block each other.
        $batchIds = array_unique(array_column($rows, 'batch_id'));
        sort($batchIds);
        $checks = new AdmissionChecks($this->db);
        foreach ($batchIds as $batchId) {
            try {
                ApiResponse::capture(fn(): array => $checks->lockAdmissionBatch($instituteId, $batchId));
            } catch (ApiResponseException) {
                // The rows of this batch get the same answer below.
            }
        }

        $applications = new AdmissionApplications($this->db, $this->request);
        $results = [];
        foreach ($rows as $row) {
            $result = ['row' => $row['row'], 'error' => null, 'saved' => null];
            // An earlier trainee is admitted again on the form, where staff choose the trainee.
            unset($row['row'], $row['reuse_student_id']);
            $this->db->exec('SAVEPOINT admission_row');
            try {
                $result['saved'] = ApiResponse::capture(fn(): array => $applications->saveNewAdmission($instituteId, $actorId, $row));
            } catch (ApiResponseException $error) {
                $this->db->exec('ROLLBACK TO SAVEPOINT admission_row');
                $result['error'] = self::rowError($error);
            }
            $results[] = $result;
        }
        return $results;
    }

    /** The message of a refused row, with the columns it is about. */
    private static function rowError(ApiResponseException $error): string
    {
        $details = [];
        foreach ($error->details['fields'] ?? [] as $field => $text) {
            $details[] = $text === $error->getMessage() ? self::label((string) $field) : self::label((string) $field) . ": {$text}";
        }
        return $error->getMessage() . ($details === [] ? '' : ' [' . implode('; ', $details) . ']');
    }

    public function admissionImportRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/admissions/(check|import)$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $m[2] === 'check' ? $this->checkAdmissions($session, (int) $m[1]) : $this->importAdmissions($session, (int) $m[1]);
            return true;
        }

        return false;
    }
}
