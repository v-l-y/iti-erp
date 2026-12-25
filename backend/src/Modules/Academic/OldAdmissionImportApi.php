<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/AcademicAdmissionApi.php';

/**
 * Old admissions (owner decision, 24 December 2026): trainees of a running session are entered from one Excel file with
 * the few details at hand, and the Principal approves the whole file. Details the file does not have stay empty and are
 * listed as pending on the trainee; nothing is filled in. Batch readiness, admission dates, seats and the unique mobile,
 * email, SRN and PRN are checked as for every admission; age and qualification are checked when they are entered by Edit.
 */
final class OldAdmissionImportApi extends ApiModule
{
    private const MAX_ROWS = 500;
    private const KEEP_AS = ['PROVISIONAL', 'SIDH_VERIFIED'];
    private const FIELDS = ['full_name', 'father_guardian_name', 'mobile_number', 'alternate_mobile', 'email', 'batch_code', 'admitted_on',
        'prn', 'state_registration_number'];
    private const REFERENCE = 'Old admission file';

    /** Checks the file and saves nothing: each row with its error or null, and each batch with its free seats. */
    public function check(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        ApiResponse::json(['data' => $this->checkedRows($instituteId, $this->validatedBody()['items'] ?? null)]);
    }

    /**
     * Saves and approves the whole file in one transaction (owner decision, 25 December 2026): every trainee is saved,
     * or, on any error, none. The file is kept in the bulk operation history only when it was saved.
     */
    public function import(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $body = $this->validatedBody();
        $keepAs = $body['keep_as'] ?? null;
        if (!in_array($keepAs, self::KEEP_AS, true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose how to keep the trainees: Enrolled (Provisional) or SIDH Verified.', 422);
        }
        if ($keepAs === 'SIDH_VERIFIED') $this->authorizeInstitute($session, $instituteId, 'admission.portal');
        $rows = $this->checkedRows($instituteId, $body['items'] ?? null)['rows'];
        foreach ($rows as $row) {
            if ($row['error'] !== null) ApiResponse::error('VALIDATION_FAILED', "Nothing was saved. Row {$row['row']}: {$row['error']}", 422);
        }

        $actorId = (int) $session['user_id'];
        $current = null;
        $this->db->beginTransaction();
        try {
            // Every batch first, then the institute (its numbering), as when one admission is saved: another order could deadlock.
            $batchIds = array_unique(array_column($rows, 'batch_id'));
            sort($batchIds);
            foreach ($batchIds as $batchId) {
                $current = array_column($rows, 'row', 'batch_id')[$batchId];
                ApiResponse::capture(fn(): array => $this->openBatch(new AdmissionChecks($this->db), $instituteId, $batchId, DateValue::todayIst()));
            }
            $saved = [];
            foreach ($rows as $row) {
                $current = $row['row'];
                $saved[] = ApiResponse::capture(fn(): array => $this->saveOldAdmission($instituteId, $actorId, $row, $keepAs === 'SIDH_VERIFIED'));
            }
            $this->db->prepare(
                "INSERT INTO bulk_operations (institute_id, operation_type, status, source_filename, total_records, processed_records,
                    successful_records, created_by, started_at, completed_at)
                 VALUES (?, 'ADMISSION_IMPORT', 'COMPLETED', 'old_admissions.xlsx', ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            )->execute([$instituteId, count($rows), count($rows), count($rows), $actorId]);
            $operationId = (int) $this->db->lastInsertId();
            $item = $this->db->prepare(
                "INSERT INTO bulk_operation_items (bulk_operation_id, `row_number`, input_data, status, result_data, created_record_id, created_record_type, processed_at)
                 VALUES (?, ?, ?, 'SUCCESS', ?, ?, 'admission', UTC_TIMESTAMP())"
            );
            foreach ($rows as $index => $row) {
                $data = ['keep_as' => $keepAs, 'batch_id' => $row['batch_id']] + array_intersect_key($row, array_flip(self::FIELDS));
                $item->execute([$operationId, $row['row'], json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    json_encode($saved[$index], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $saved[$index]['id']]);
            }
            $this->audit($actorId, null, $instituteId, 'BULK_OPERATION_PROCESSED', 'SUCCESS', 'bulk_operation', $operationId);
            $this->db->commit();
        } catch (ApiResponseException $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error($error->errorCode, "Nothing was saved. Row {$current}: {$error->getMessage()}", $error->status);
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log("Old admission file of institute {$instituteId}, row {$current}: {$error->getMessage()}");
            ApiResponse::error('IMPORT_FAILED', 'Nothing was saved because of a server error. Upload the file again.', 500);
        }
        ApiResponse::json(['id' => $operationId, 'status' => 'COMPLETED', 'successful' => count($rows)], 201);
    }

    /** Saves one checked row as an approved admission with its enrollment and fee account, inside the transaction of the file. */
    private function saveOldAdmission(int $instituteId, int $actorId, array $row, bool $verified): array
    {
        $batchId = (int) $row['batch_id'];
        $today = DateValue::todayIst();
        $pdo = $this->db;
        try {
            $checks = new AdmissionChecks($pdo);
            $batch = $this->openBatch($checks, $instituteId, $batchId, $today);
            AdmissionEligibility::requireAdmissionDate($batch, $row['admitted_on'], $today);
            $checks->requireVacantSeat($instituteId, $batchId, $batch);
            // Taken before the first insert, as in AdmissionApplications::saveNewAdmission.
            $applicationNumber = DocumentNumber::nextApplicationNumber($pdo, $instituteId, (int) $batch['dgt_session']);
            $pdo->prepare(
                'INSERT INTO students (institute_id, full_name, father_guardian_name, mobile_number, alternate_mobile, email) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$instituteId, $row['full_name'], $row['father_guardian_name'], $row['mobile_number'], $row['alternate_mobile'], $row['email']]);
            $studentId = (int) $pdo->lastInsertId();
            // As in the CSV import, the trainee type is Regular / DST, following the batch; Edit can change it to Private.
            $pdo->prepare(
                "INSERT INTO admissions (institute_id, student_id, batch_id, application_number, admitted_on, trainee_type, is_dual_mode,
                    admission_status, decision_on, decision_note, state_registration_number, prn, verification_status, portal_status,
                    portal_reference, portal_updated_at, portal_updated_by, old_record, created_by)
                 VALUES (?, ?, ?, ?, ?, 'TRAINEE', ?, 'APPROVED', ?, ?, ?, ?, ?, ?, ?, " . ($verified ? 'UTC_TIMESTAMP()' : 'NULL') . ", ?, TRUE, ?)"
            )->execute([
                $instituteId, $studentId, $batchId, $applicationNumber, $row['admitted_on'], (int) $batch['is_dst_affiliated'],
                $today, self::REFERENCE, $row['state_registration_number'], $row['prn'],
                $verified ? 'VERIFIED' : 'PENDING', $verified ? 'SIDH_VERIFIED' : 'NOT_TRACKED',
                $verified ? self::REFERENCE : null, $verified ? $actorId : null, $actorId,
            ]);
            $admissionId = (int) $pdo->lastInsertId();
            $history = $pdo->prepare('INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id) VALUES (?, ?, ?, ?, ?)');
            $history->execute([$admissionId, null, 'PENDING', self::REFERENCE, $actorId]);
            $history->execute([$admissionId, 'PENDING', 'APPROVED', self::REFERENCE, $actorId]);
            $pdo->prepare(
                'INSERT INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, confirmed_at, confirmed_by, created_by)
                 VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ' . ($verified ? 'UTC_TIMESTAMP()' : 'NULL') . ', ?, ?)'
            )->execute([$instituteId, $admissionId, $studentId, $verified ? 'ACTIVE' : 'PROVISIONAL', $verified ? $actorId : null, $actorId]);
            $enrollmentId = (int) $pdo->lastInsertId();
            if ($verified) {
                $pdo->prepare(
                    "INSERT INTO admission_portal_history (institute_id, admission_id, event_type, portal_status, portal_reference, prn, recorded_by)
                     VALUES (?, ?, 'OBSERVED', 'SIDH_VERIFIED', ?, ?, ?)"
                )->execute([$instituteId, $admissionId, self::REFERENCE, $row['prn'], $actorId]);
                $this->audit($actorId, null, $instituteId, 'ADMISSION_PORTAL_SIDH_VERIFIED', 'SUCCESS', 'admission', $admissionId);
            }
            // Without a fee structure on that date the account is opened later from Fees, as after an ordinary approval.
            $structureId = FeeApi::structureForBatch($pdo, $instituteId, $batchId, $row['admitted_on']);
            if ($structureId === null) {
                $this->audit($actorId, null, $instituteId, 'FEE_ACCOUNT_PENDING_STRUCTURE', 'SUCCESS', 'enrollment', $enrollmentId);
            } else {
                FeeApi::postFeeAccount($pdo, $instituteId, $enrollmentId, $structureId, $actorId);
            }
            $this->audit($actorId, null, $instituteId, 'ADMISSION_APPROVED', 'SUCCESS', 'admission', $admissionId);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                if (str_contains($error->getMessage(), 'uq_admission_prn')) ApiResponse::error('PRN_CONFLICT', 'This PRN is already recorded on an admission.', 409);
                AdmissionChecks::duplicateError($error);
            }
            throw $error;
        }
        return ['id' => $admissionId, 'application_number' => $applicationNumber, 'student_id' => $studentId, 'type' => 'admission'];
    }

    /** The batch, ready for admissions and still open; call inside a transaction. */
    private function openBatch(AdmissionChecks $checks, int $instituteId, int $batchId, string $today): array
    {
        $batch = $checks->lockAdmissionBatch($instituteId, $batchId);
        if ($today > $batch['admission_end_date']) {
            ApiResponse::error('ADMISSION_CLOSED', 'Admissions for this batch closed on ' . AdmissionChecks::displayDate($batch['admission_end_date'])
                . '. Extend the closing date of the session to enter its old admissions.', 409);
        }
        $plan = $this->db->prepare('SELECT 1 FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 1');
        $plan->execute([$instituteId, $batchId]);
        if (!$plan->fetchColumn()) ApiResponse::error('COURSE_YEAR_PLAN_REQUIRED', 'Create the batch Course Year 1 plan before recording an admission.', 422);
        return $batch;
    }

    /** @return array{rows: list<array<string, mixed>>, batches: list<array<string, mixed>>} */
    private function checkedRows(int $instituteId, mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || $input === []) ApiResponse::error('VALIDATION_FAILED', 'The file has no trainee row.', 422);
        if (count($input) > self::MAX_ROWS) ApiResponse::error('VALIDATION_FAILED', 'Maximum ' . self::MAX_ROWS . ' trainees per file.', 422);
        $rows = array_map(static fn(mixed $row): array => self::cleanRow(is_array($row) ? $row : []), $input);
        $taken = $this->takenValues($rows);
        $today = DateValue::todayIst();
        $batches = [];
        $seen = [];
        foreach ($rows as &$row) {
            $code = $row['batch_code'];
            if ($code !== null) {
                $batches[$code] ??= $this->batchState($instituteId, $code, $today);
                $row['batch_id'] = $batches[$code]['id'];
            }
            if ($row['error'] !== null) continue;
            $batch = &$batches[$code];
            $row['error'] = $batch['error'] ?? self::dateError($batch['row'], $row['admitted_on'], $today);
            foreach (['mobile_number' => 'Mobile 1', 'email' => 'Email', 'prn' => 'PRN', 'state_registration_number' => 'SRN'] as $field => $label) {
                $value = $row[$field];
                if ($value === null || $row['error'] !== null) continue;
                if (isset($taken[$field][$value])) $row['error'] = "{$label} {$value} is already recorded for another trainee.";
                elseif (isset($seen[$field][$value])) $row['error'] = "{$label} {$value} is also in row {$seen[$field][$value]}.";
            }
            if ($row['error'] === null && $batch['good'] >= $batch['free_seats']) $row['error'] = "No free seat is left in this batch ({$batch['free_seats']} free).";
            if ($row['error'] === null) {
                $batch['good']++;
                foreach (['mobile_number', 'email', 'prn', 'state_registration_number'] as $field) {
                    if ($row[$field] !== null) $seen[$field][$row[$field]] = $row['row'];
                }
                $row['fee_structure'] = $batch['structures'][$row['admitted_on']] ??= FeeApi::structureForBatch($this->db, $instituteId, $batch['id'], $row['admitted_on']) !== null;
                if (!$row['fee_structure']) $batch['without_fee_structure']++;
            }
            unset($batch);
        }
        unset($row);
        return ['rows' => $rows, 'batches' => array_values(array_map(static fn(array $batch): array => array_intersect_key($batch,
            array_flip(['batch_code', 'free_seats', 'good', 'without_fee_structure', 'error'])), $batches))];
    }

    private function batchState(int $instituteId, string $code, string $today): array
    {
        $state = ['id' => null, 'batch_code' => $code, 'row' => null, 'free_seats' => 0, 'good' => 0, 'without_fee_structure' => 0, 'structures' => [], 'error' => null];
        $find = $this->db->prepare('SELECT id, batch_code FROM batches WHERE institute_id = ? AND batch_code = ?');
        $find->execute([$instituteId, $code]);
        $found = $find->fetch();
        if (!$found) return ['error' => "Batch {$code} was not found. Correct its trade, unit, shift and session code, or download the template again."] + $state;
        $state['id'] = (int) $found['id'];
        $state['batch_code'] = $found['batch_code'];
        // The same checks as saving, in a transaction that is always rolled back.
        $this->db->beginTransaction();
        try {
            $checks = new AdmissionChecks($this->db);
            $state['row'] = ApiResponse::capture(fn(): array => $this->openBatch($checks, $instituteId, $state['id'], $today));
            $state['free_seats'] = max(0, (int) $state['row']['seat_capacity'] - $checks->occupiedSeatCount($instituteId, $state['id']));
        } catch (ApiResponseException $error) {
            $state['error'] = $error->getMessage();
        } finally {
            if ($this->db->inTransaction()) $this->db->rollBack();
        }
        return $state;
    }

    private static function dateError(array $batch, string $admittedOn, string $today): ?string
    {
        try {
            ApiResponse::capture(static function () use ($batch, $admittedOn, $today): void {
                AdmissionEligibility::requireAdmissionDate($batch, $admittedOn, $today);
            });
        } catch (ApiResponseException $error) {
            return $error->getMessage();
        }
        return null;
    }

    /** Values of the file that a trainee or admission already has; all four are unique across the database. */
    private function takenValues(array $rows): array
    {
        $taken = [];
        foreach (['mobile_number' => 'students', 'email' => 'students', 'prn' => 'admissions', 'state_registration_number' => 'admissions'] as $field => $table) {
            $values = array_values(array_unique(array_filter(array_column($rows, $field), static fn(?string $value): bool => $value !== null)));
            if ($values === []) continue;
            $query = $this->db->prepare("SELECT {$field} FROM {$table} WHERE {$field} IN (" . implode(',', array_fill(0, count($values), '?')) . ')');
            $query->execute($values);
            foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $value) {
                $taken[$field][$field === 'email' ? strtolower($value) : strtoupper($value)] = true;
            }
        }
        return $taken;
    }

    /** Spaces and letter case are made uniform here, so it does not matter how the file was typed. */
    private static function cleanRow(array $input): array
    {
        $row = ['row' => (int) ($input['row'] ?? 0), 'batch_id' => null, 'fee_structure' => null, 'error' => null];
        foreach (self::FIELDS as $field) {
            $value = $input[$field] ?? null;
            $value = is_string($value) || is_int($value) ? trim((string) preg_replace('/\s+/u', ' ', (string) $value)) : '';
            $row[$field] = $value === '' ? null : ($field === 'email' ? strtolower($value) : mb_strtoupper($value));
        }
        foreach (['mobile_number', 'alternate_mobile', 'prn', 'state_registration_number'] as $field) {
            if ($row[$field] !== null) $row[$field] = str_replace(' ', '', $row[$field]);
        }
        if ($row['admitted_on'] !== null && preg_match('#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$#D', $row['admitted_on'], $m) === 1) {
            $row['admitted_on'] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        // Every column of the file is required (owner decision, 25 December 2026).
        $problems = [];
        foreach (['full_name' => 'Student Name', 'father_guardian_name' => 'Father Name', 'mobile_number' => 'Mobile 1', 'alternate_mobile' => 'Mobile 2',
            'email' => 'Email', 'batch_code' => 'Batch', 'admitted_on' => 'Admission Date', 'prn' => 'PRN', 'state_registration_number' => 'SRN'] as $field => $label) {
            if ($row[$field] === null) $problems[] = "{$label} is blank";
        }
        // The same limits as the admission form (DGT CTS calendar 2026, Annexure-II).
        foreach (['full_name' => 'Student Name', 'father_guardian_name' => 'Father Name'] as $field => $label) {
            if ($row[$field] !== null && (preg_match("/^[A-Z \x{2013}'.-]+$/uD", $row[$field]) !== 1 || Text::length($row[$field]) > 99)) {
                $problems[] = "{$label} may have only English letters, up to 99";
            }
        }
        foreach (['mobile_number' => 'Mobile 1', 'alternate_mobile' => 'Mobile 2'] as $field => $label) {
            if ($row[$field] !== null && preg_match('/^[6-9][0-9]{9}$/D', $row[$field]) !== 1) $problems[] = "{$label} must be 10 digits beginning with 6 to 9";
        }
        if ($row['alternate_mobile'] !== null && $row['alternate_mobile'] === $row['mobile_number']) $problems[] = 'Mobile 2 is the same as Mobile 1';
        if ($row['email'] !== null && (strlen($row['email']) > 254 || !filter_var($row['email'], FILTER_VALIDATE_EMAIL))) $problems[] = 'Email is not a valid address';
        if ($row['admitted_on'] !== null && !DateValue::isValid($row['admitted_on'])) $problems[] = 'Admission Date must be a date as DD/MM/YYYY';
        foreach (['prn' => 'PRN', 'state_registration_number' => 'SRN'] as $field => $label) {
            // Excel turns a long number into 1.23E+15 when its column is not Text; that is refused, not saved.
            if ($row[$field] !== null && preg_match('/^[A-Z0-9]{1,30}$/D', $row[$field]) !== 1) $problems[] = "{$label} may have only letters and digits, up to 30";
        }
        if ($problems !== []) $row['error'] = implode('; ', $problems) . '.';
        return $row;
    }

    public function oldAdmissionRoutes(string $method, string $path, ?array $session): bool
    {
        if ($method !== 'POST' || preg_match('#^/api/institutes/([1-9][0-9]*)/bulk/old-admissions/(check|import)$#', $path, $m) !== 1) return false;
        if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        $m[2] === 'check' ? $this->check($session, (int) $m[1]) : $this->import($session, (int) $m[1]);
    }
}
