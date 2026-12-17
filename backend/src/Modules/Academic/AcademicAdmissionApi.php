<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/AdmissionPortalPolicy.php';
require_once __DIR__ . '/../Fees/FeeApi.php';

final class AcademicAdmissionApi extends ApiModule
{

    public function academicSessions(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        ApiResponse::json(['data' => $this->db->query('SELECT id, session_year, session_code FROM academic_sessions ORDER BY session_year DESC')->fetchAll()]);
    }

    public function academicIntakes(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->query("SELECT ai.id, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.academic_session_id, training_pattern, CASE training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
            admission_start_date, admission_end_date, training_start_date,
            training_period_end_date, expected_aitt_period, status, source_order_reference
            FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id ORDER BY acs.session_year DESC, training_start_date, ai.id");
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function academicIntakeDateHistory(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->query(
            "SELECT h.id, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern,
                    CASE ai.training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
                    h.previous_admission_start_date, h.previous_admission_end_date,
                    h.new_admission_start_date, h.new_admission_end_date,
                    h.previous_training_start_date, h.previous_training_period_end_date,
                    h.new_training_start_date, h.new_training_period_end_date,
                    h.previous_source_order_reference, h.new_source_order_reference,
                    h.change_reason, COALESCE(u.username, 'Trusted operator') AS changed_by,
                    h.changed_at
             FROM academic_intake_date_history h
             JOIN academic_intakes ai ON ai.id = h.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             LEFT JOIN users u ON u.id = h.changed_by
             ORDER BY h.changed_at DESC, h.id DESC"
        );
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function batches(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT b.id, b.batch_code, b.status, b.itsu_register_id, g.trade_unit_id, g.is_dst_affiliated, u.cts_trade_id,
                    t.unit_strength AS seat_capacity,
                    t.unit_strength, u.unit_number, u.affiliation_order_number,
                    g.status AS itsu_status, u.status AS unit_status,
                    (SELECT COUNT(*) FROM admissions a WHERE a.institute_id = b.institute_id AND a.batch_id = b.id
                        AND a.admission_status = 'APPROVED') AS approved_admissions,
                    " . SeatRule::batchColumns('b') . ",
                    t.trade_name, t.dgt_trade_code, t.duration_months, t.status AS trade_status, t.entry_qualification, t.entry_subjects, t.minimum_age_years, t.maximum_age_years, t.entry_qualification_level, t.entry_subject_rule,
                    u.affiliation_status, g.shift_id, s.shift_name, s.shift_number, s.status AS shift_status,
                    b.academic_intake_id, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern, CASE ai.training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
                    ai.admission_start_date, ai.admission_end_date, ai.training_start_date,
                    ai.training_period_end_date, ai.status AS intake_status
             FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             WHERE b.institute_id = ? ORDER BY ai.training_start_date DESC, t.trade_name, b.batch_code"
        );
        $stmt->execute([$instituteId]);
        // Admission status follows the linked intake's effective closing date (extensions update it) and today's IST date.
        $today = DateValue::todayIst();
        $rows = array_map(static fn(array $row): array => $row + [
            'admission_status' => DateValue::admissionStatus($row['admission_end_date'], $today),
        ], $stmt->fetchAll());
        ApiResponse::json(['data' => $rows]);
    }

    /** Serialize occupancy checks on the physical unit/shift. Unknown year dates reserve it conservatively. */
    private function requireFreeItsu(int $instituteId, int $batchId): void
    {
        $lock = $this->db->prepare('SELECT g.id FROM itsu_register g JOIN batches b ON b.itsu_register_id=g.id AND b.institute_id=g.institute_id WHERE b.id=? AND b.institute_id=? FOR UPDATE');
        $lock->execute([$batchId,$instituteId]);
        $itsuId = $lock->fetchColumn();
        $query = $this->db->prepare("SELECT other.id FROM batches candidate
            JOIN academic_intakes ci ON ci.id=candidate.academic_intake_id
            JOIN batch_course_years cp ON cp.batch_id=candidate.id AND cp.institute_id=candidate.institute_id
            JOIN batches other ON other.institute_id=candidate.institute_id AND other.itsu_register_id=candidate.itsu_register_id AND other.id<>candidate.id AND other.status IN ('PLANNED','ACTIVE')
            JOIN academic_intakes oi ON oi.id=other.academic_intake_id
            JOIN batch_course_years op ON op.batch_id=other.id AND op.institute_id=other.institute_id
            WHERE candidate.id=? AND candidate.institute_id=? AND candidate.status IN ('PLANNED','ACTIVE')
              AND COALESCE(cp.training_start_date,ci.training_start_date)<=COALESCE(op.expected_end_date,'9999-12-31')
              AND COALESCE(op.training_start_date,oi.training_start_date)<=COALESCE(cp.expected_end_date,'9999-12-31') LIMIT 1 FOR UPDATE");
        $query->execute([$batchId,$instituteId]);
        if ($query->fetchColumn()) ApiResponse::error('ITSU_OCCUPIED','This ITSU has an overlapping batch. Use another unit/shift or resolve its course-year dates.',409);
    }

    public function createBatch(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'batch.manage');
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'itsu_register_id' => ['required' => true, 'type' => 'integer', 'min' => 1],
            'academic_intake_id' => ['required' => true, 'type' => 'integer', 'min' => 1],
            'status' => ['type' => 'string', 'values' => ['PLANNED', 'ACTIVE']],
        ]);
        $itsuId = filter_var($body['itsu_register_id'] ?? null, FILTER_VALIDATE_INT);
        $intakeId = filter_var($body['academic_intake_id'] ?? null, FILTER_VALIDATE_INT);
        $status = $body['status'] ?? 'PLANNED';
        if (!$itsuId || !$intakeId || !in_array($status, ['PLANNED','ACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Batch details are invalid.', 422);
        }
        // Activating a batch is the Principal's lifecycle action (batch.status), also when it is created active.
        if ($status === 'ACTIVE') $this->authorizeInstitute($session, $instituteId, 'batch.status');
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $context = $pdo->prepare(
                "SELECT t.id AS trade_id, t.trade_code, t.duration_months, u.unit_number, s.shift_number
                 FROM itsu_register g
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN shifts s ON s.id = g.shift_id
                 WHERE g.id = ? AND g.institute_id = ? AND g.status = 'ACTIVE'
                   AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED'
                   AND TRIM(COALESCE(u.affiliation_order_number, '')) <> ''
                   AND t.status = 'ACTIVE' AND s.status = 'ACTIVE' FOR UPDATE"
            );
            $context->execute([$itsuId, $instituteId]);
            $registration = $context->fetch(PDO::FETCH_ASSOC);
            if (!$registration) ApiResponse::error('ITSU_NOT_ELIGIBLE', 'Selected ITSU must be active with confirmed trade-unit affiliation.', 422);
            $query = $pdo->prepare('SELECT ai.*, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id WHERE ai.id = ? FOR UPDATE');
            $query->execute([$intakeId]);
            $intake = $query->fetch(PDO::FETCH_ASSOC);
            if (!$intake || $intake['status'] !== 'ACTIVE') {
                ApiResponse::error('INTAKE_NOT_ACTIVE', 'Select an active academic intake.', 422);
            }
            $months = (int) $registration['duration_months'];
            $allowed = $months <= 6 ? ['BATCH_I','BATCH_II'] : ['REGULAR'];
            if (!in_array($intake['training_pattern'], $allowed, true)) {
                ApiResponse::error('INVALID_TRAINING_PATTERN', 'Academic Intake is not compatible with the trade duration.', 422);
            }
            $this->requireIntakeShift($intake['training_pattern'], (int) $registration['shift_number']);
            $trade = (string) $registration['trade_code'];
            if (!preg_match('/^[0-9]{1,16}$/D', $trade)) $trade = 'T' . $registration['trade_id'];
            $suffix = match ($intake['training_pattern']) {
                'BATCH_I' => '-I', 'BATCH_II' => '-II', default => ''
            };
            $code = sprintf('%s-U%d-S%d-%d%s', $trade, $registration['unit_number'],
                $registration['shift_number'], $intake['dgt_session'], $suffix);
            $stmt = $pdo->prepare(
                'INSERT INTO batches (institute_id, itsu_register_id, academic_intake_id, batch_code, status)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$instituteId, $itsuId, $intakeId, $code, $status]);
            $batchId = (int) $pdo->lastInsertId();
            $plan = $pdo->prepare(
                'INSERT INTO batch_course_years (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $plan->execute([$instituteId, $batchId, 1, $intakeId, 'CONFIRMED',
                $intake['training_start_date'], $intake['training_period_end_date']]);
            if ($months > 12) {
                $nextCalendar = $pdo->prepare(
                    "SELECT ai.id, ai.status, training_start_date, training_period_end_date FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                     WHERE acs.session_year = ? AND training_pattern = 'REGULAR'"
                );
                $nextCalendar->execute([(int) $intake['dgt_session'] + 1]);
                $nextDates = $nextCalendar->fetch();
                $calendarReady = $nextDates && in_array($nextDates['status'], ['ACTIVE', 'COMPLETED'], true);
                $plan->execute([$instituteId, $batchId, 2, $nextDates['id'] ?? null, 'PLANNED',
                    $calendarReady ? $nextDates['training_start_date'] : null,
                    $calendarReady ? $nextDates['training_period_end_date'] : null]);
            }
            CourseYearIntake::validateBatch($pdo, $instituteId, $batchId);
            CourseYearIntake::recordCreation($pdo, $instituteId, $batchId, (int)$session['user_id']);
            $this->requireFreeItsu($instituteId, $batchId);
            $this->audit((int) $session['user_id'], null, $instituteId, 'BATCH_CREATED', 'SUCCESS');
            $pdo->commit();
        } catch (CourseYearPlanException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), 422);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('BATCH_EXISTS', 'This ITSU already has a batch for the selected intake.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $batchId, 'batch_code' => $code], 201);
    }

    public function updateBatchStatus(array $session, int $instituteId, int $batchId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'batch.status');
        $status = $this->validatedBody()['status'] ?? null;
        if (!in_array($status, ['ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose ACTIVE, COMPLETED or CANCELLED.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                "SELECT b.status, u.status AS unit_status, u.affiliation_status, u.affiliation_order_number, g.status AS itsu_status,
                        t.status AS trade_status, s.status AS shift_status, s.shift_number,
                        ai.status AS intake_status, ai.training_pattern
                 FROM batches b
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN shifts s ON s.id = g.shift_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                 WHERE b.id = ? AND b.institute_id = ? FOR UPDATE"
            );
            $query->execute([$batchId, $instituteId]);
            $current = $query->fetch(PDO::FETCH_ASSOC);
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('BATCH_NOT_FOUND', 'Batch was not found in this institute.', 404);
            }
            if ($current['status'] === $status) {
                $pdo->commit();
                ApiResponse::json(['ok' => true, 'status' => $status, 'no_change' => true]);
            }

            $allowed = match ($current['status']) {
                'PLANNED' => ['ACTIVE', 'CANCELLED'],
                'ACTIVE' => ['COMPLETED', 'CANCELLED'],
                default => [],
            };
            if (!in_array($status, $allowed, true)) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_BATCH_TRANSITION', 'This batch status cannot transition to the requested status.', 409);
            }
            if ($status === 'ACTIVE') {
                $this->requireFreeItsu($instituteId, $batchId);
                if ($current['unit_status'] !== 'ACTIVE' || $current['affiliation_status'] !== 'AFFILIATED'
                    || trim((string) $current['affiliation_order_number']) === ''
                    || $current['itsu_status'] !== 'ACTIVE' || $current['intake_status'] !== 'ACTIVE'
                    || $current['trade_status'] !== 'ACTIVE' || $current['shift_status'] !== 'ACTIVE') {
                    ApiResponse::error('BATCH_NOT_READY', 'Activate the intake, trade, shift and ITSU, and confirm trade-unit affiliation.', 422);
                }
                $this->requireIntakeShift($current['training_pattern'], (int) $current['shift_number']);
            }
            if ($status === 'COMPLETED' || $status === 'CANCELLED') {
                $open = $pdo->prepare(
                    "SELECT
                        (SELECT COUNT(*) FROM admissions a
                         WHERE a.institute_id = ? AND a.batch_id = ?
                           AND a.admission_status IN ('PENDING','CORRECTION_REQUIRED')) AS pending_admissions,
                        (SELECT COUNT(*) FROM enrollments e
                         JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                         WHERE e.institute_id = ? AND a.batch_id = ? AND e.status IN ('PROVISIONAL','ACTIVE')) AS active_enrollments"
                );
                $open->execute([$instituteId, $batchId, $instituteId, $batchId]);
                $counts = $open->fetch(PDO::FETCH_ASSOC);
                $pending = (int) $counts['pending_admissions'];
                $active = (int) $counts['active_enrollments'];
                if ($pending > 0 || $active > 0) {
                    $pdo->rollBack();
                    ApiResponse::error('BATCH_HAS_OPEN_TRAINEES', sprintf(
                        'Resolve the %d pending admission(s) and %d provisional or active enrollment(s) in this batch before marking it %s.',
                        $pending, $active, $status
                    ), 409);
                }
            }

            $update = $pdo->prepare('UPDATE batches SET status = ? WHERE id = ? AND institute_id = ?');
            $update->execute([$status, $batchId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'BATCH_STATUS_' . $status, 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => $status]);
    }

    /**
     * DGT CTS Training Calendar Session 2026 (File DGT-MIS011/1/2026-O/o DIR (TC) [77713], 08.05.2026),
     * Annexure-II row 14: shifts 1,2,3 for 1-/2-year trades and 6-month session I; 6,7,8 for 6-month session II.
     */
    private function requireIntakeShift(string $pattern, int $shift): void
    {
        $allowed = $pattern === 'BATCH_II' ? [6, 7, 8] : [1, 2, 3];
        if (!in_array($shift, $allowed, true)) {
            ApiResponse::error('INVALID_INTAKE_SHIFT', 'This intake requires shift ' . implode(', ', $allowed) . '.', 422);
        }
    }

    private const ENDED_WITHOUT_COMPLETION = ['WITHDRAWN', 'CANCELLED'];

    private function occupiedSeatCount(int $instituteId, int $batchId): int
    {
        $count = $this->db->prepare(
            'SELECT COUNT(*) FROM admissions a WHERE a.institute_id = ? AND a.batch_id = ? AND ' . SeatRule::occupiedSql('a')
        );
        $count->execute([$instituteId, $batchId]);
        return (int) $count->fetchColumn();
    }

    /** Refuses a full batch; says when seats are still held by trainees who left after the closing date. */
    private function requireVacantSeat(int $instituteId, int $batchId, array $batch): void
    {
        if ($this->occupiedSeatCount($instituteId, $batchId) < (int) $batch['seat_capacity']) return;
        $held = $this->db->prepare(
            "SELECT COUNT(*) FROM admissions a
             JOIN enrollments e ON e.institute_id = a.institute_id AND e.admission_id = a.id
             WHERE a.institute_id = ? AND a.batch_id = ? AND e.status IN ('WITHDRAWN','CANCELLED') AND " . SeatRule::occupiedSql('a')
        );
        $held->execute([$instituteId, $batchId]);
        $heldCount = (int) $held->fetchColumn();
        ApiResponse::error('SEAT_CAPACITY_REACHED', 'All seats for this batch have been filled.' . ($heldCount === 0 ? ''
            : " Seats kept by trainees withdrawn or cancelled after admissions closed on "
                . self::displayDate($batch['admission_end_date']) . ": {$heldCount}."), 409);
    }

    private static function displayDate(string $date): string
    {
        return implode('/', array_reverse(explode('-', substr($date, 0, 10))));
    }

    private function traineeDetailsMatch(array $submitted, array $stored): bool
    {
        foreach ($submitted as $field => $value) {
            // The Aadhaar ciphertext differs on every encryption; its keyed hash is compared instead.
            if ($field === 'uid_cipher') continue;
            // Admission-level values carried with the student details (quota applied) are not trainee columns.
            if (!array_key_exists($field, $stored)) continue;
            if (is_bool($value) ? (int) $value !== (int) $stored[$field]
                : (string) ($value ?? '') !== (string) ($stored[$field] ?? '')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Fields a trainee recorded before the final form may still receive: only the columns that are actually
     * empty on the stored row. A group whose trigger column is NULL is not a blank cheque for its other
     * columns; a change to an already-recorded field is a profile change and is locked for shared trainees.
     *
     * @return list<string>
     */
    private static function legacyFillFields(array $stored, array $student): array
    {
        $fields = [];
        foreach ([self::BASELINE_STUDENT_FIELDS, self::STATE_STUDENT_FIELDS, self::FORM_V2_STUDENT_FIELDS, self::APAAR_FORM_FIELDS] as $group) {
            foreach ($group as $field) {
                if (array_key_exists($field, $student) && ($stored[$field] ?? null) === null) $fields[] = $field;
            }
        }
        if (array_key_exists('email', $student) && ($stored['email'] ?? null) === null) $fields[] = 'email';
        return array_values(array_unique($fields));
    }

    // Admission lists carry only what the registers and pickers show; personal details (Aadhaar, date of birth,
    // parents, address, 10th certificate) come from the single-record detail below.
    private const ADMISSION_FROM = "FROM admissions a
             JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             LEFT JOIN users portal_user ON portal_user.id = a.portal_updated_by";

    /** SQL condition: the application can still be edited, so its missing details are actionable. */
    private static function pendingDetailsLiveSql(): string
    {
        return "a.prn IS NULL
            AND a.portal_status IN ('NOT_TRACKED','SENT_BACK')
            AND a.admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED')
            AND NOT EXISTS (SELECT 1 FROM enrollments live_e WHERE live_e.institute_id = a.institute_id
                            AND live_e.admission_id = a.id AND live_e.status IN ('WITHDRAWN','CANCELLED'))";
    }

    /**
     * SQL expression counting the groups of optional admission details still awaited, for the list aliases
     * a (admissions) and st (students). Keep in sync with pendingDetailLabels() used by the detail endpoint.
     */
    private static function pendingDetailsSql(): string
    {
        $part = static fn(string $condition): string => "(CASE WHEN {$condition} THEN 1 ELSE 0 END)";
        return implode(' + ', [
            $part("st.email IS NULL OR TRIM(st.email) = ''"),
            $part('st.uid_hash IS NULL AND COALESCE(st.aadhaar_not_available, 0) = 0'),
            $part("st.nationality IS NULL OR TRIM(st.nationality) = ''"),
            $part('a.admission_source IS NULL'),
            $part('st.state_reservation_category IS NULL'),
            $part("st.state_reservation_category IN ('SC','ST','BC','EBC','RCG') AND (a.bc_ebc_certificate_number IS NULL OR a.bc_ebc_certificate_issue_date IS NULL OR a.caste_certificate_authority IS NULL)"),
            $part("(st.economically_weaker_section = 1 OR st.state_reservation_category = 'EWS') AND (a.ews_certificate_number IS NULL OR a.ews_certificate_issue_date IS NULL OR a.ews_certificate_authority IS NULL)"),
            $part('st.bihar_domicile = 1 AND (a.residential_certificate_number IS NULL OR a.residential_certificate_issue_date IS NULL OR a.residential_certificate_authority IS NULL)'),
            $part('st.perm_address_line IS NULL OR st.perm_village_city IS NULL OR st.perm_post_office IS NULL OR st.perm_police_station IS NULL OR st.perm_district IS NULL OR st.perm_state IS NULL OR st.perm_pin_code IS NULL'),
            $part('a.declaration_accepted = 0'),
            $part('a.admission_undertaking = 0'),
            $part('a.anti_ragging_undertaking = 0'),
            $part('st.has_disability = 1 AND (st.pwd_category IS NULL OR st.pwd_percentage IS NULL OR st.udid_number IS NULL)'),
            $part("a.other_quota IS NOT NULL AND a.other_quota <> 'NONE' AND a.other_quota_detail IS NULL"),
            $part('a.previous_iti_training IS NULL'),
            $part('a.previous_iti_training = 1 AND (a.previous_iti_name IS NULL OR a.previous_iti_trade IS NULL OR a.previous_iti_session IS NULL OR a.previous_iti_enrolment_number IS NULL)'),
            $part("a.admission_source = 'ITICAT_COUNSELLING' AND (a.iticat_roll_number IS NULL OR a.allotment_letter_number IS NULL OR a.allotment_round IS NULL)"),
        ]);
    }

    /** Readable labels for the awaited optional details shown by the detail endpoint; mirrors pendingDetailsSql(). */
    private static function pendingDetailLabels(array $row): array
    {
        if (!in_array($row['admission_status'] ?? null, ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'], true)
            || ($row['prn'] ?? null) !== null
            || !in_array($row['portal_status'] ?? null, ['NOT_TRACKED', 'SENT_BACK'], true)
            || in_array($row['enrollment_status'] ?? null, self::ENDED_WITHOUT_COMPLETION, true)) return [];
        $missing = static fn(mixed $value): bool => $value === null || (is_string($value) && trim($value) === '');
        $complete = static fn(mixed ...$values): bool => array_filter($values, $missing) === [];
        $labels = [];
        if ($missing($row['email'] ?? null)) $labels[] = 'Email';
        if (($row['uid_last4'] ?? null) === null && !($row['aadhaar_not_available'] ?? false)) $labels[] = 'Aadhaar';
        if ($missing($row['nationality'] ?? null)) $labels[] = 'Nationality';
        if (($row['admission_source'] ?? null) === null) $labels[] = 'Admission source';
        $state = $row['state_reservation_category'] ?? null;
        if ($state === null) $labels[] = 'Bihar category / domicile';
        if (in_array($state, ['SC', 'ST', 'BC', 'EBC', 'RCG'], true)
            && !$complete($row['bc_ebc_certificate_number'] ?? null, $row['bc_ebc_certificate_issue_date'] ?? null, $row['caste_certificate_authority'] ?? null)) {
            $labels[] = 'Caste certificate details';
        }
        if (((int) ($row['economically_weaker_section'] ?? 0) === 1 || $state === 'EWS')
            && !$complete($row['ews_certificate_number'] ?? null, $row['ews_certificate_issue_date'] ?? null, $row['ews_certificate_authority'] ?? null)) {
            $labels[] = 'EWS certificate details';
        }
        if (($row['bihar_domicile'] ?? false)
            && !$complete($row['residential_certificate_number'] ?? null, $row['residential_certificate_issue_date'] ?? null, $row['residential_certificate_authority'] ?? null)) {
            $labels[] = 'Residential certificate details';
        }
        if (!$complete($row['perm_address_line'] ?? null, $row['perm_village_city'] ?? null, $row['perm_post_office'] ?? null,
            $row['perm_police_station'] ?? null, $row['perm_district'] ?? null, $row['perm_state'] ?? null, $row['perm_pin_code'] ?? null)) {
            $labels[] = 'Permanent address';
        }
        if (!(int) ($row['declaration_accepted'] ?? 0)) $labels[] = 'Declaration';
        if (!(int) ($row['admission_undertaking'] ?? 0)) $labels[] = 'Admission undertaking';
        if (!(int) ($row['anti_ragging_undertaking'] ?? 0)) $labels[] = 'Anti-ragging undertaking';
        if ((int) ($row['has_disability'] ?? 0) === 1
            && !$complete($row['pwd_category'] ?? null, $row['pwd_percentage'] ?? null, $row['udid_number'] ?? null)) {
            $labels[] = 'PwD details';
        }
        $quota = $row['other_quota'] ?? null;
        if ($quota !== null && $quota !== '' && $quota !== 'NONE' && $missing($row['other_quota_detail'] ?? null)) $labels[] = 'Other quota details';
        $previous = $row['previous_iti_training'] ?? null;
        if ($previous === null) $labels[] = 'Previous ITI training answer';
        if ((int) $previous === 1
            && !$complete($row['previous_iti_name'] ?? null, $row['previous_iti_trade'] ?? null, $row['previous_iti_session'] ?? null, $row['previous_iti_enrolment_number'] ?? null)) {
            $labels[] = 'Previous ITI training details';
        }
        if (($row['admission_source'] ?? null) === 'ITICAT_COUNSELLING'
            && !$complete($row['iticat_roll_number'] ?? null, $row['allotment_letter_number'] ?? null, $row['allotment_round'] ?? null)) {
            $labels[] = 'ITICAT details';
        }
        return $labels;
    }

    public function admissions(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $where = 'a.institute_id = ?';
        $params = [$instituteId];
        $batchId = $this->request->integerQuery('batch_id');
        if ($batchId !== null) {
            $where .= ' AND a.batch_id = ?';
            $params[] = $batchId;
        }
        $this->respondList(
            "SELECT a.id, a.application_number, a.student_id, st.full_name, st.mobile_number,
                    a.batch_id, b.batch_code, acs.session_year AS academic_year,
                    a.state_registration_number, acs.session_code AS dgt_session_code, a.admitted_on, a.trainee_type, a.admission_status,
                    a.portal_status, a.portal_return_stage, a.portal_reference, a.portal_updated_at,
                    portal_user.username AS portal_updated_by,
                    a.verification_status, a.prn, a.decision_on, a.decision_note, st.email IS NOT NULL AS has_email,
                    (st.user_id IS NOT NULL) AS has_user_login,
                    EXISTS (SELECT 1 FROM student_qualifications q
                            JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                            JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                            JOIN cts_trades t ON t.id = u.cts_trade_id
                            WHERE q.id = a.eligibility_qualification_id AND (q.qualification_level = 'OTHER'
                              OR q.subject_basis = 'EQUIVALENT'
                              OR (t.entry_subject_rule = 'SCIENCE_MATHEMATICS' AND q.subject_basis = 'VOCATIONAL_SAME_SECTOR'))) AS eligibility_needs_verification,
                    (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                    (CASE WHEN " . self::pendingDetailsLiveSql() . "
                          THEN (" . self::pendingDetailsSql() . ") ELSE 0 END) AS pending_details_count",
            self::ADMISSION_FROM, $where, $params, 'a.created_at DESC, a.id DESC',
            ['st.full_name', 'st.mobile_number', 'a.application_number', 'a.iticat_roll_number', 'a.state_registration_number', 'b.batch_code', 'a.prn', 'a.admission_status', 'a.portal_status', 'CAST(a.id AS CHAR)'],
            ['admission_status' => 'a.admission_status', 'portal_status' => 'a.portal_status'],
        );
    }

    public function admissionDetail(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $stmt = $this->db->prepare(
            "SELECT a.id, a.student_id, st.full_name, st.mobile_number, st.email,
                    st.uid_last4, st.gender, st.date_of_birth, st.father_guardian_name, st.mother_name, st.category,
                    st.highest_qualification, st.has_disability, st.pwd_category, st.economically_weaker_section,
                    st.state_reservation_category, st.bihar_domicile,
                    st.full_name_hindi, st.guardian_name, st.marital_status, st.blood_group, st.nationality, st.religion,
                    st.aadhaar_not_available, st.alternate_mobile, st.perm_post_office, st.perm_police_station,
                    st.corr_post_office, st.corr_police_station, st.pwd_percentage, st.udid_number,
                    st.bank_account_holder, st.bank_name, st.bank_ifsc, st.bank_account_number,
                    a.admission_source, a.iticat_roll_number, a.iticat_rank, a.iticat_registration_number, a.allotment_letter_number, a.allotment_round,
                    a.bc_ebc_certificate_number, a.bc_ebc_certificate_issue_date, a.caste_certificate_authority,
                    a.ews_certificate_number, a.ews_certificate_issue_date, a.ews_certificate_authority,
                    a.residential_certificate_number, a.residential_certificate_issue_date, a.residential_certificate_authority,
                    a.other_quota, a.other_quota_detail,
                    a.medical_fitness_certified, a.medical_certificate_number, a.medical_certificate_issue_date, a.medical_certificate_issuer,
                    a.tc_certificate_number, a.tc_certificate_issue_date, a.tc_certificate_issuing_school,
                    a.previous_iti_training, a.previous_iti_name, a.previous_iti_trade, a.previous_iti_session, a.previous_iti_enrolment_number,
                    a.hostel_required, a.anti_ragging_undertaking, a.declared_place,
                    a.batch_id, b.batch_code, acs.session_year AS academic_year,
                    a.state_registration_number, acs.session_code AS dgt_session_code, a.admitted_on,
                    a.trainee_type, a.is_dual_mode, a.admission_status,
                    (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                    a.portal_status, a.portal_return_stage, a.portal_reference, a.portal_updated_at,
                    portal_user.username AS portal_updated_by,
                    a.verification_status, a.prn, a.decision_on, a.decision_note,
                    a.application_number, a.admission_undertaking, a.declaration_accepted, a.declared_by, a.declared_by_name, a.declared_on,
                    eq.qualification_level AS eligibility_qualification, eq.subject_basis AS eligibility_subject_basis,
                    a.eligibility_verified_on, verifier.username AS eligibility_verified_by,
                    st.perm_address_line, st.perm_village_city, st.perm_block_locality, st.perm_district, st.perm_state, st.perm_pin_code,
                    st.corr_same_as_permanent, st.corr_address_line, st.corr_village_city, st.corr_block_locality, st.corr_district,
                    st.corr_state, st.corr_pin_code, st.apaar_id, st.apaar_consent,
                    st.apaar_consent_form_reference, st.apaar_consent_signed_at, st.apaar_consent_signed_by,
                    i.official_name AS institute_name, i.mis_code, t.trade_name, t.entry_qualification, t.entry_subjects,
                    t.entry_qualification_level, t.entry_subject_rule, s.shift_name, u.unit_number
             " . self::ADMISSION_FROM . "
             JOIN institutes i ON i.id = a.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             LEFT JOIN student_qualifications eq ON eq.id = a.eligibility_qualification_id AND eq.institute_id = a.institute_id
             LEFT JOIN users verifier ON verifier.id = a.eligibility_verified_by
             WHERE a.institute_id = ? AND a.id = ?"
        );
        $stmt->execute([$instituteId, $admissionId]);
        $row = $stmt->fetch();
        if (!$row) ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found.', 404);
        // Aadhaar is shown masked; the full number needs the Principal's review permission (aadhaar endpoint, audited).
        $row['uid_masked'] = AadhaarVault::mask($row['uid_last4']);
        $qualifications = $this->db->prepare(
            'SELECT qualification_level, qualification_name, subject_basis, vocational_subject, vocational_sector, equivalence_basis,
                    board_university, institution_name, roll_code, roll_number, certificate_number, passing_year, result_type, grade, total_marks, obtained_marks, cgpa, subject_marks, mathematics_passed, science_passed,
                    CASE WHEN total_marks > 0 THEN ROUND(obtained_marks * 100 / total_marks, 2) END AS percentage
             FROM student_qualifications WHERE institute_id = ? AND student_id = ? AND removed_at IS NULL ORDER BY passing_year, id'
        );
        $qualifications->execute([$instituteId, $row['student_id']]);
        $row['qualifications'] = array_map(static function (array $record): array {
            $record['subject_marks'] = $record['subject_marks'] === null ? [] : json_decode($record['subject_marks'], true, 4, JSON_THROW_ON_ERROR);
            return $record;
        }, $qualifications->fetchAll());
        $changes = $this->db->prepare(
            'SELECT h.created_at, h.action, h.qualification_level, h.before_values, h.after_values, u.username AS changed_by
             FROM student_qualification_history h LEFT JOIN users u ON u.id = h.actor_user_id
             WHERE h.institute_id = ? AND h.student_id = ? ORDER BY h.id'
        );
        $changes->execute([$instituteId, $row['student_id']]);
        $row['qualification_changes'] = $changes->fetchAll();
        $row['pending_details'] = self::pendingDetailLabels($row);
        $row['pending_details_count'] = count($row['pending_details']);
        ApiResponse::json(['data' => $row]);
    }

    public function enrollments(array $session, int $instituteId): never
    {
        // Trainee names, mobiles, PRN/SRN and fee status: only for staff of a screen that works with trainees,
        // not for every user who can view the institute profile.
        $this->authorizeInstituteAny($session, $instituteId, ['admission.view', 'examination.view', 'fees.view']);
        $this->respondList(
            "SELECT e.id, e.admission_id, e.student_id, st.full_name, st.mobile_number,
                    e.status, e.enrolled_at, e.confirmed_at, e.confirmed_by,
                    confirmed_user.username AS confirmed_by_username,
                    e.ended_at, e.ended_reason,
                    ended_user.username AS ended_by,
                    a.state_registration_number, a.prn, a.portal_status, a.portal_return_stage,
                    b.id AS batch_id, b.batch_code, acs.session_year AS year_code, t.trade_name, t.duration_months,
                    t.entry_subject_rule, a.admitted_on, u.cts_trade_id, u.unit_number, s.shift_name,
                    f.id AS fee_account_id, COALESCE(f.account_status, 'PENDING_STRUCTURE') AS fee_account_status,
                    COALESCE((SELECT SUM(l.debit_amount) - SUM(l.credit_amount) FROM student_fee_ledger_entries l
                              WHERE l.institute_id = f.institute_id AND l.student_fee_account_id = f.id), 0) AS fee_balance",
            "FROM enrollments e
             JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
             JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             LEFT JOIN users confirmed_user ON confirmed_user.id = e.confirmed_by
             LEFT JOIN users ended_user ON ended_user.id = e.ended_by
             LEFT JOIN student_fee_accounts f ON f.institute_id = e.institute_id AND f.enrollment_id = e.id",
            'e.institute_id = ?', [$instituteId], 'e.enrolled_at DESC, e.id DESC',
            ['st.full_name', 'st.mobile_number', 'a.state_registration_number', 'a.prn', 'b.batch_code', 't.trade_name', 'e.status', 'CAST(e.id AS CHAR)'],
            ['status' => 'e.status', 'fee_account' => "COALESCE(f.account_status, 'PENDING_STRUCTURE')"],
        );
    }

    public function enrollmentStatus(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $body = $this->validatedBody();
        $status = $body['status'] ?? '';
        $reason = trim((string) ($body['ended_reason'] ?? ''));
        if (!in_array($status, ['COMPLETED','WITHDRAWN','CANCELLED'], true)
            || $reason === '' || strlen($reason) > 255) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose a final enrollment status and give a reason.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                "SELECT e.status, t.duration_months, t.unit_strength AS seat_capacity, a.batch_id, ai.admission_end_date
                 FROM enrollments e
                 JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 WHERE e.id = ? AND e.institute_id = ? FOR UPDATE"
            );
            $query->execute([$enrollmentId, $instituteId]);
            $enrollment = $query->fetch();
            if (!$enrollment) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found in this institute.', 404);
            }
            if (!in_array($enrollment['status'], ['PROVISIONAL', 'ACTIVE'], true)) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_ALREADY_ENDED', 'Only a provisional or active enrollment can be completed, withdrawn or cancelled.', 409);
            }

            if ($status === 'COMPLETED') {
                if ($enrollment['status'] === 'PROVISIONAL') {
                    $pdo->rollBack();
                    ApiResponse::error('ENROLLMENT_NOT_CONFIRMED',
                        'SIDH verification and the official PRN are required before this provisional enrollment can be completed.', 409);
                }
                $requiredYears = (int) $enrollment['duration_months'] > 12 ? 2 : 1;
                $latest = $pdo->prepare(
                    'SELECT a.course_year, a.result_status
                     FROM student_exam_attempts a
                     WHERE a.institute_id = ? AND a.enrollment_id = ? AND a.course_year <= ?
                       AND a.attempt_number = (
                           SELECT MAX(previous.attempt_number) FROM student_exam_attempts previous
                           WHERE previous.institute_id = a.institute_id
                             AND previous.enrollment_id = a.enrollment_id
                             AND previous.course_year = a.course_year
                       )'
                );
                $latest->execute([$instituteId, $enrollmentId, $requiredYears]);
                $results = $latest->fetchAll();
                $passedYears = array_filter($results, static fn(array $row): bool => $row['result_status'] === 'PASS');
                if (count($results) !== $requiredYears || count($passedYears) !== $requiredYears) {
                    $pdo->rollBack();
                    ApiResponse::error('COURSE_RESULTS_INCOMPLETE', 'Completion requires a passing latest result for every required Course Year.', 409);
                }
            }

            $released = in_array($status, self::ENDED_WITHOUT_COMPLETION, true) && DateValue::todayIst() <= $enrollment['admission_end_date'];
            $update = $pdo->prepare(
                "UPDATE enrollments SET status = ?, ended_at = UTC_TIMESTAMP(), ended_by = ?, ended_reason = ?, seat_released = ?
                 WHERE id = ? AND institute_id = ? AND status = ?"
            );
            $update->execute([$status, $session['user_id'], $reason, (int) $released, $enrollmentId, $instituteId, $enrollment['status']]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_TRANSITION_CONFLICT', 'Enrollment changed before this status was saved.', 409);
            }
            if ($status === 'COMPLETED') {
                // Certificate step: a completed enrollment gets its NOT_ISSUED CTS certificate record.
                $pdo->prepare(
                    "INSERT IGNORE INTO student_certificates (institute_id, enrollment_id, issue_status, recorded_by)
                     VALUES (?, ?, 'NOT_ISSUED', ?)"
                )->execute([$instituteId, $enrollmentId, $session['user_id']]);
            }
            $this->audit((int) $session['user_id'], null, $instituteId, 'ENROLLMENT_' . $status, 'SUCCESS');
            $seat = null;
            if (in_array($status, self::ENDED_WITHOUT_COMPLETION, true)) {
                $this->audit((int) $session['user_id'], null, $instituteId, $released ? 'SEAT_RELEASED' : 'SEAT_KEPT_OCCUPIED', 'SUCCESS');
                $seat = [
                    'released' => $released,
                    'admission_end_date' => $enrollment['admission_end_date'],
                    'vacant' => max(0, (int) $enrollment['seat_capacity'] - $this->occupiedSeatCount($instituteId, (int) $enrollment['batch_id'])),
                    'capacity' => (int) $enrollment['seat_capacity'],
                ];
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        // Ending an enrollment never closes or refunds its fee account; dues and any credit are settled in Fees.
        $account = $pdo->prepare(
            "SELECT f.id, f.account_status,
                    COALESCE((SELECT SUM(l.debit_amount) - SUM(l.credit_amount) FROM student_fee_ledger_entries l
                              WHERE l.institute_id = f.institute_id AND l.student_fee_account_id = f.id), 0) AS balance
             FROM student_fee_accounts f WHERE f.institute_id = ? AND f.enrollment_id = ?"
        );
        $account->execute([$instituteId, $enrollmentId]);
        $fee = $account->fetch() ?: null;
        $message = "Enrollment {$status}.";
        if ($seat !== null) {
            $closing = self::displayDate($seat['admission_end_date']);
            $message .= $seat['released']
                ? " Seat freed: admissions are open until {$closing}; {$seat['vacant']} of {$seat['capacity']} seats vacant."
                : " Seat stays occupied: admissions closed on {$closing}.";
        }
        if ($fee && $fee['account_status'] === 'OPEN') {
            $message .= " Fee account #{$fee['id']} stays open with balance Rs. {$fee['balance']}; settle dues or refund any credit in Fees.";
        }
        ApiResponse::json(['ok' => true, 'status' => $status, 'fee_account' => $fee ? [
            'id' => (int) $fee['id'], 'account_status' => $fee['account_status'], 'balance' => $fee['balance'],
        ] : null, 'seat' => $seat, 'message' => $message]);
    }

    public function validateAdmissionPayload(array $body): array
    {
        $student = $body['student'] ?? null;
        if (!is_array($student)) {
            ApiResponse::error('VALIDATION_FAILED', 'Student details are required.', 422);
        }
        $required = ['full_name','mobile_number','gender','date_of_birth','father_guardian_name','mother_name','category','has_disability','economically_weaker_section'];
        foreach ($required as $field) {
            if (!array_key_exists($field, $student)) {
                ApiResponse::error('VALIDATION_FAILED', 'Required student details are missing.', 422);
            }
        }

        $batchId = filter_var($body['batch_id'] ?? null, FILTER_VALIDATE_INT);
        $sessionCodeValue = $body['dgt_session_code'] ?? null;
        $admittedOn = $body['admitted_on'] ?? null;
        $traineeType = $body['trainee_type'] ?? null;
        $dual = $body['is_dual_mode'] ?? null;
        if (!$batchId || !is_string($sessionCodeValue)
            || !is_string($admittedOn) || !is_string($traineeType) || !is_bool($dual)) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
        }

        // The State Registration Number is issued when the institute uploads the admission to the state portal,
        // so it is recorded with the portal status (DET_UPLOADED), not on the application.
        $sessionCode = trim($sessionCodeValue);
        $sessionCodeLength = Text::length($sessionCode);
        if ($sessionCode === '' || $sessionCodeLength === false || $sessionCodeLength > 20
            || !DateValue::isValid($admittedOn) || !in_array($traineeType, ['PRIVATE','TRAINEE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
        }

        $names = [];
        // SIDH upload checklist (DGT CTS calendar 2026, Annexure-II rows 4, 7, 8): only letters A-Z and the four
        // special characters en dash, hyphen, apostrophe and full stop (spaces separate words).
        $namePattern = "/^[A-Za-z \x{2013}'.-]+$/uD";
        $namePatterns = ['full_name' => $namePattern, 'father_guardian_name' => $namePattern, 'mother_name' => $namePattern];
        foreach (['full_name' => 99, 'father_guardian_name' => 99, 'mother_name' => 99] as $field => $maxLength) {
            $value = $student[$field];
            if (!is_string($value)) {
                ApiResponse::error('VALIDATION_FAILED', 'Student names must be text.', 422);
            }
            $value = trim($value);
            $length = Text::length($value);
            if ($value === '' || $length === false || $length > $maxLength
                || preg_match($namePatterns[$field], $value) !== 1) {
                ApiResponse::error('VALIDATION_FAILED', 'Names must use English letters and DGT-allowed punctuation, within 99 characters.', 422,
                    ['fields' => [$field => 'Names must use English letters and DGT-allowed punctuation, within 99 characters.']]);
            }
            $names[$field] = $value;
        }

        $mobile = $student['mobile_number'];
        $emailValue = $student['email'] ?? null;
        $dob = $student['date_of_birth'];
        if (!is_string($mobile) || ($emailValue !== null && !is_string($emailValue)) || !is_string($dob)) {
            ApiResponse::error('VALIDATION_FAILED', 'Mobile, email and date of birth must be valid text values.', 422);
        }
        // Email can be awaited at admission entry; student login and the DET / SIDH upload still need it,
        // and the register's Add email action or Edit application can record it before the upload.
        $email = $emailValue === null ? null : strtolower(trim($emailValue));
        if ($email === '') $email = null;
        $emailLength = $email === null ? 0 : Text::length($email);
        $gender = $student['gender'];
        $category = $student['category'];
        // Optional: left blank, the highest of the recorded qualifications is saved.
        $qualification = ($student['highest_qualification'] ?? '') === '' ? null : $student['highest_qualification'];
        $hasDisability = $student['has_disability'];
        $ews = $student['economically_weaker_section'];
        // Annexure-II row 2: 10 digits without the +91 or 0 prefix (Indian mobile numbers begin with 6-9).
        if (!preg_match('/^[6-9][0-9]{9}$/D', $mobile) || $emailLength === false || $emailLength > 254
            || ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL))
            || !in_array($gender, ['MALE','FEMALE','OTHERS'], true)
            // SIDH upload checklist, DGT CTS calendar 2026 Annexure-II row 10: General, OBC, SC, ST only.
            || !in_array($category, ['GENERAL','OBC','SC','ST'], true)
            || ($qualification !== null && !in_array($qualification, ['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE'], true))
            || !is_bool($hasDisability) || !is_bool($ews) || !DateValue::isValid($dob) || $dob > $admittedOn) {
            ApiResponse::error('VALIDATION_FAILED', 'Student details are invalid.', 422);
        }

        // EWS reservation is only for applicants not covered by SC/ST/OBC reservation (GoI OM 31.01.2019); Annexure-II row 22 records Yes/No.
        if ($ews && $category !== 'GENERAL') {
            ApiResponse::error('VALIDATION_FAILED', 'EWS applies only to the General (unreserved) category.', 422);
        }
        // Bihar reservation category and domicile (owner decision 5 December 2026), beside the SIDH category:
        // BCECEB ITICAT prospectus section 5 lists UR, SC, ST, EBC, BC, RCG (reserved category girls) and EWS.
        // Only the unambiguous links to the SIDH answers are enforced; BC/EBC against OBC follows the trainee's
        // certificates (the State and central backward-class lists differ), so it is not checked here.
        $stateCategory = $student['state_reservation_category'] ?? null;
        $domicile = $student['bihar_domicile'] ?? null;
        if ($stateCategory === '') $stateCategory = null;
        if (($stateCategory === null) !== ($domicile === null)
            || ($stateCategory !== null && !in_array($stateCategory, self::STATE_CATEGORIES, true))
            || ($domicile !== null && !is_bool($domicile))) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose the Bihar reservation category and domicile answer together, or leave both blank for now.', 422,
                ['fields' => ['state_reservation_category' => 'Choose the Bihar reservation category.', 'bihar_domicile' => 'Answer Yes or No.']]);
        }
        $stateError = $stateCategory === null ? null : match (true) {
            $stateCategory === 'RCG' && $gender !== 'FEMALE' => 'RCG (reserved category girls) applies only to female trainees.',
            ($stateCategory === 'SC') !== ($category === 'SC') => 'SC must be chosen in both the SIDH category and the Bihar category.',
            ($stateCategory === 'ST') !== ($category === 'ST') => 'ST must be chosen in both the SIDH category and the Bihar category.',
            $stateCategory === 'EWS' && !($category === 'GENERAL' && $ews) => 'Bihar EWS needs SIDH category General with EWS Yes.',
            default => null,
        };
        if ($stateError !== null) {
            ApiResponse::error('STATE_CATEGORY_MISMATCH', $stateError, 422, ['fields' => ['state_reservation_category' => $stateError]]);
        }
        // Reserved categories record the caste certificate: number, issue date and the issuing authority as printed
        // (owner's field list, 9 December 2026). The authority is recorded as text; no authority master is required.
        // Certificate details may be awaited; record whichever parts are available now and complete them later.
        $certificateNumber = self::optionalText($body['bc_ebc_certificate_number'] ?? null, 100);
        $certificateIssueDate = self::optionalText($body['bc_ebc_certificate_issue_date'] ?? null, 10);
        $certificateAuthority = self::optionalText($body['caste_certificate_authority'] ?? null, 150);
        if ($certificateIssueDate !== null && (!DateValue::isValid($certificateIssueDate) || $certificateIssueDate > $admittedOn)) {
            ApiResponse::error('VALIDATION_FAILED', 'The caste certificate issue date must be a valid date and cannot be after the admission date.', 422,
                ['fields' => ['bc_ebc_certificate_issue_date' => 'Enter the certificate issue date (not after the admission date).']]);
        }
        $casteCertificate = ['bc_ebc_certificate_number' => $certificateNumber, 'bc_ebc_certificate_issue_date' => $certificateIssueDate,
            'caste_certificate_authority' => $certificateAuthority];
        // Quota is not derived from the admission/trainee type (project decision 6 December 2026):
        // private ITIs admit directly, and the field records the Bihar reservation category the trainee applied under.
        $nonDomicileFlag = $domicile === false;
        $quotaTypeApplied = $stateCategory;
        // Aadhaar is optional: SIDH has a non-Aadhaar trainee flow. When given it must be a valid UIDAI number.
        // Leaving uid_number out keeps the Aadhaar already on record (edit or re-admission: the form only sees it masked).
        $uidGiven = array_key_exists('uid_number', $student);
        $uid = $student['uid_number'] ?? null;
        if ($uid !== null && (!is_string($uid) || !preg_match('/^[2-9][0-9]{11}$/D', $uid) || !self::validAadhaar($uid))) {
            ApiResponse::error('VALIDATION_FAILED', 'Aadhaar must be a valid 12-digit UIDAI number (first digit 2-9, Verhoeff check digit).', 422);
        }
        $pwdCategory = $student['pwd_category'] ?? null;
        if (($hasDisability === false && $pwdCategory !== null)
            || ($pwdCategory !== null && !in_array($pwdCategory, ['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'], true))) {
            ApiResponse::error('VALIDATION_FAILED', 'Disability category does not match the disability answer.', 422);
        }

        $address = $this->validateAddress($student);
        $apaar = $student['apaar_id'] ?? null;
        $apaar = is_string($apaar) && trim($apaar) !== '' ? trim($apaar) : null;
        if ($apaar !== null && (!preg_match('/^[0-9]{12}$/D', $apaar) || ($student['apaar_consent'] ?? null) !== true)) {
            ApiResponse::error('VALIDATION_FAILED', 'APAAR ID is 12 digits and needs the trainee\'s separate consent.', 422,
                ['fields' => ['apaar_id' => 'Enter the 12-digit APAAR ID and record the consent.']]);
        }
        // APAAR of a minor: the parent or guardian signs the consent form (18 years on the admission date). An adult's
        // consent needs no form; what is already on record is then left as it is.
        $apaarForm = [];
        if ($apaar === null) {
            $apaarForm = array_fill_keys(self::APAAR_FORM_FIELDS, null);
        } elseif ($dob > (new DateTimeImmutable($admittedOn))->modify('-18 years')->format('Y-m-d')) {
            $reference = self::optionalText($student['apaar_consent_form_reference'] ?? null, 100);
            $signedAt = self::optionalText($student['apaar_consent_signed_at'] ?? null, 10);
            $signedBy = $student['apaar_consent_signed_by'] ?? null;
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $fields = array_filter([
                'apaar_consent_form_reference' => $reference === null ? 'Consent form reference number is required.' : null,
                'apaar_consent_signed_at' => $signedAt === null || !DateValue::isValid($signedAt) || $signedAt > $today || $signedAt < $dob
                    ? 'Enter the date the consent form was signed (not in the future).' : null,
                'apaar_consent_signed_by' => !in_array($signedBy, ['FATHER', 'MOTHER', 'GUARDIAN'], true) ? 'Choose who signed the consent form.' : null,
            ]);
            if ($fields !== []) {
                ApiResponse::error('APAAR_CONSENT_FORM_REQUIRED', 'A trainee under 18 with an APAAR ID needs the consent form signed by the parent or guardian.', 422, ['fields' => $fields]);
            }
            $apaarForm = ['apaar_consent_form_reference' => $reference, 'apaar_consent_signed_at' => $signedAt, 'apaar_consent_signed_by' => $signedBy];
        }
        [$qualifications, $eligibility, $subjectMarksMissing] = $this->validateQualifications($body, $qualification, $dob);
        // The qualification cards are the source of truth for the highest qualification. A client may omit
        // the field (it is derived) or send the value shown by the form, but it may not declare a higher
        // qualification than every recorded card.
        $recordedHighest = self::highestRecordedQualification($qualifications);
        if ($qualification !== null && $qualification !== $recordedHighest) {
            $text = 'The highest qualification must be the highest qualification recorded on the cards.';
            ApiResponse::error('HIGHEST_QUALIFICATION_MISMATCH', $text, 422, ['fields' => ['highest_qualification' => $text]]);
        }
        $qualification = $recordedHighest;
        // The undertakings are printed with the saved application, so "not signed yet" (false) saves; approval needs both.
        $admissionUndertaking = $body['admission_undertaking'] ?? false;
        if (!is_bool($admissionUndertaking)) {
            ApiResponse::error('UNDERTAKING_REQUIRED', 'Answer Yes or No when the signed admission undertaking status is provided.', 422,
                ['fields' => ['admission_undertaking' => 'Answer Yes or No when provided.']]);
        }
        $declaration = $body['declaration'] ?? null;
        $acceptedValue = is_array($declaration) ? ($declaration['accepted'] ?? null) : null;
        if ($acceptedValue !== null && !is_bool($acceptedValue)) {
            ApiResponse::error('VALIDATION_FAILED', 'Say whether the declaration is accepted.', 422,
                ['fields' => ['declaration_accepted' => 'Say whether the declaration is accepted.']]);
        }
        $declarationAccepted = $acceptedValue === true;
        $declaredName = is_array($declaration) && is_string($declaration['declared_by_name'] ?? null) ? trim($declaration['declared_by_name']) : '';
        $declaredNameLength = Text::length($declaredName);
        $declaredBy = $declarationAccepted ? ($declaration['declared_by'] ?? null) : null;
        if ($declarationAccepted
            && (!in_array($declaredBy, ['APPLICANT', 'GUARDIAN'], true)
            || $declaredName === '' || $declaredNameLength === false || $declaredNameLength > 99)) {
            ApiResponse::error('DECLARATION_REQUIRED', 'When the declaration is accepted, choose the applicant or guardian and give their name.', 422,
                ['fields' => ['declaration_accepted' => 'Accept the declaration and give the declarant\'s name.']]);
        }

        $form = $this->validateFormV2($body, $student, $names, $mobile, $stateCategory, $ews, $domicile, $hasDisability, $admittedOn, $uidGiven, $uid);

        // Quota fields for non-domicile trainees
        $quotaFields = [
            'non_domicile_quota_flag' => $nonDomicileFlag,
            'quota_type_applied' => $quotaTypeApplied,
        ];
        
        return [
            'batch_id' => (int) $batchId,
            'qualifications' => $qualifications,
            'eligibility_qualification' => $eligibility,
            'subject_marks_missing' => $subjectMarksMissing,
            'declaration' => ['accepted' => $declarationAccepted, 'declared_by' => $declaredBy, 'declared_by_name' => $declarationAccepted ? $declaredName : null],
            'admission_undertaking' => $admissionUndertaking,
            'dgt_session_code' => $sessionCode,
            'admitted_on' => $admittedOn,
            'trainee_type' => $traineeType,
            'is_dual_mode' => $dual,
            'admission_extra' => [...$form['admission'], ...$casteCertificate],
            'student' => [
                'full_name' => $names['full_name'],
                'mobile_number' => $mobile,
                ...(!$uidGiven && !$form['no_aadhaar'] ? [] : ($uid === null || $form['no_aadhaar'] ? ['uid_cipher' => null, 'uid_hash' => null, 'uid_last4' => null] : AadhaarVault::protect($uid))),
                'gender' => $gender,
                'date_of_birth' => $dob,
                'father_guardian_name' => $names['father_guardian_name'],
                'mother_name' => $names['mother_name'],
                'email' => $email,
                'category' => $category,
                'highest_qualification' => $qualification,
                'has_disability' => $hasDisability,
                'pwd_category' => $pwdCategory,
                'economically_weaker_section' => $ews,
                'state_reservation_category' => $stateCategory,
                'bihar_domicile' => $domicile,
                ...$address,
                'apaar_id' => $apaar,
                'apaar_consent' => $apaar === null ? null : true,
                ...$apaarForm,
                ...$form['student'],
                ...$quotaFields,
            ],
        ];
    }

    /** Bihar categories that need the caste certificate. RCG (reserved category girls) is claimed on a BC certificate. */
    private const CASTE_CERTIFICATE_CATEGORIES = ['SC', 'ST', 'BC', 'EBC', 'RCG'];

    private static function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) && !is_int($value)) ApiResponse::error('VALIDATION_FAILED', 'A text field has an invalid value.', 422);
        $value = trim((string) $value);
        if ($value === '') return null;
        $length = Text::length($value);
        if ($length === false || $length > $max) ApiResponse::error('VALIDATION_FAILED', "A text field is longer than {$max} characters.", 422);
        return $value;
    }

    /**
     * Fields added by the admission form update (owner's field list, 9 December 2026). Every new or edited application
     * carries them; records saved earlier keep NULL until they are edited.
     *
     * @return array{student: array<string, mixed>, admission: array<string, mixed>, no_aadhaar: bool}
     */
    private function validateFormV2(array $body, array $student, array $names, string $mobile, ?string $stateCategory, bool $ews,
        ?bool $domicile, bool $hasDisability, string $admittedOn, bool $uidGiven, ?string $uid): array
    {
        $fail = static fn(string $field, string $text, string $code = 'VALIDATION_FAILED') => ApiResponse::error($code, $text, 422, ['fields' => [$field => $text]]);
        $choice = static fn(mixed $value, array $allowed): bool => is_string($value) && in_array($value, $allowed, true);

        // 1. Admission source and the BCECEB ITICAT counselling details.
        $source = $body['admission_source'] ?? null;
        if ($source === '') $source = null;
        // The source can be left blank until it is known. Choosing ITICAT counselling still needs its roll,
        // allotment letter and round; choose another source or leave it blank instead of guessing.
        if ($source !== null && !$choice($source, ['ITICAT_COUNSELLING', 'SPOT_MOPUP', 'MANAGEMENT'])) {
            $fail('admission_source', 'Choose how the seat was obtained: ITICAT counselling, spot / mop-up, or management seat.');
        }
        $roll = self::optionalText($body['iticat_roll_number'] ?? null, 30);
        $registration = self::optionalText($body['iticat_registration_number'] ?? null, 30);
        $letter = self::optionalText($body['allotment_letter_number'] ?? null, 50);
        $round = $body['allotment_round'] ?? null;
        $round = $round === '' ? null : $round;
        $rank = $body['iticat_rank'] ?? null;
        $rank = $rank === '' || $rank === null ? null : filter_var($rank, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
        foreach (['iticat_roll_number' => $roll, 'iticat_registration_number' => $registration] as $field => $value) {
            if ($value !== null && !preg_match('/^[A-Za-z0-9\/-]+$/D', $value)) $fail($field, 'Use letters, digits, / and - only, as printed on the ITICAT admit card.');
        }
        if ($rank === false) $fail('iticat_rank', 'ITICAT rank is a whole number.');
        if ($round !== null && !$choice($round, ['ROUND_1', 'ROUND_2', 'ROUND_3', 'MOP_UP', 'SPOT'])) $fail('allotment_round', 'Choose the counselling round.');
        if ($source === 'ITICAT_COUNSELLING') {
            if ($roll === null) $fail('iticat_roll_number', 'ITICAT roll number is required for an ITICAT counselling admission.');
            if ($letter === null) $fail('allotment_letter_number', 'Allotment letter number is required for an ITICAT counselling admission.');
            if ($round === null) $fail('allotment_round', 'Choose the counselling round of the allotment.');
        }

        // 3. Personal details.
        $guardian = self::optionalText($student['guardian_name'] ?? null, 99);
        if ($guardian !== null && !preg_match("/^[A-Za-z \x{2013}'.-]+$/uD", $guardian)) {
            $fail('guardian_name', 'Guardian name uses English letters and DGT-allowed punctuation.');
        }
        $marital = $student['marital_status'] ?? null;
        $blood = $student['blood_group'] ?? null;
        $religion = $student['religion'] ?? null;
        foreach ([['marital_status', $marital, ['UNMARRIED', 'MARRIED', 'WIDOWED', 'DIVORCED']],
                  ['blood_group', $blood, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']],
                  ['religion', $religion, ['HINDU', 'MUSLIM', 'CHRISTIAN', 'SIKH', 'BUDDHIST', 'JAIN', 'OTHER']]] as [$field, $value, $allowed]) {
            if ($value !== null && $value !== '' && !$choice($value, $allowed)) $fail($field, 'Choose a value from the list.');
        }
        $nationality = self::optionalText($student['nationality'] ?? null, 50);
        if ($nationality !== null && !preg_match('/^[A-Za-z ]+$/D', $nationality)) $fail('nationality', 'Enter the nationality (for example Indian).');

        // Aadhaar may be awaited (null): fill it before the DET / SIDH upload or mark the non-Aadhaar route.
        $noAadhaar = $student['aadhaar_not_available'] ?? null;
        if ($noAadhaar !== null && !is_bool($noAadhaar)) $fail('aadhaar_not_available', 'Say whether the trainee has an Aadhaar number.');
        if ($noAadhaar === true && $uid !== null) $fail('uid_number', 'Leave Aadhaar blank when the trainee has no Aadhaar.');
        if ($noAadhaar === false && $uidGiven && $uid === null) $fail('uid_number', 'Enter the 12-digit Aadhaar number, or mark that the trainee has no Aadhaar.', 'AADHAAR_REQUIRED');

        $alternate = self::optionalText($student['alternate_mobile'] ?? null, 10);
        if ($alternate !== null && (!preg_match('/^[6-9][0-9]{9}$/D', $alternate) || $alternate === $mobile)) {
            $fail('alternate_mobile', 'Alternate mobile is 10 digits (6-9 first) and different from the main mobile.');
        }

        // 4. Certificates beside the reservation answers.
        $ewsNumber = self::optionalText($body['ews_certificate_number'] ?? null, 50);
        $residential = self::optionalText($body['residential_certificate_number'] ?? null, 50);
        // The residential certificate number may be added later through Edit; a Bihar resident without it is still a resident.
        $percentage = $student['pwd_percentage'] ?? null;
        $percentage = $percentage === '' || $percentage === null ? null : filter_var($percentage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $udid = self::optionalText($student['udid_number'] ?? null, 30);
        if (!$hasDisability && ($percentage !== null || $udid !== null)) {
            $fail('pwd_percentage', 'Disability percentage and UDID are recorded only for a person with disability.');
        } elseif ($hasDisability && $percentage === false) {
            $fail('pwd_percentage', 'Enter a disability percentage from 1 to 100.');
        }
        $quota = $body['other_quota'] ?? 'NONE';
        $quota = $quota === '' || $quota === null ? 'NONE' : $quota;
        if (!$choice($quota, ['NONE', 'EX_SERVICEMAN_WARD', 'FREEDOM_FIGHTER_WARD', 'SPORTS', 'OTHER'])) $fail('other_quota', 'Choose the other quota, or None.');
        $quotaDetail = self::optionalText($body['other_quota_detail'] ?? null, 150);

        // 7. Bank account for scholarship / DBT: optional, but all four together. IFSC: 4 letters, 0, then 6 letters or digits.
        $bank = [];
        foreach (['bank_account_holder' => 99, 'bank_name' => 100, 'bank_ifsc' => 11, 'bank_account_number' => 18] as $field => $max) {
            $bank[$field] = self::optionalText($student[$field] ?? null, $max);
        }
        if ($bank['bank_ifsc'] !== null) $bank['bank_ifsc'] = strtoupper($bank['bank_ifsc']);
        $given = array_filter($bank, static fn($v) => $v !== null);
        if ($given !== [] && count($given) < 4) $fail('bank_account_number', 'Give all four bank details (holder, bank, IFSC, account number) or leave them all blank.');
        if ($bank['bank_ifsc'] !== null && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $bank['bank_ifsc'])) $fail('bank_ifsc', 'IFSC is 11 characters: 4 letters, 0, then 6 letters or digits.');
        if ($bank['bank_account_number'] !== null && !preg_match('/^[0-9]{9,18}$/D', $bank['bank_account_number'])) $fail('bank_account_number', 'Bank account number is 9 to 18 digits.');

        // 8-9. Medical fitness, hostel, anti-ragging undertaking and place of declaration.
        $medical = $body['medical_fitness_certified'] ?? false;
        if (!is_bool($medical)) $fail('medical_fitness_certified', 'Answer Yes or No when the medical fitness status is provided.');
        $hostel = $body['hostel_required'] ?? null;
        if ($hostel !== null && !is_bool($hostel)) $fail('hostel_required', 'Answer Yes or No.');
        $antiRaggingUndertaking = $body['anti_ragging_undertaking'] ?? false;
        if (!is_bool($antiRaggingUndertaking)) {
            $fail('anti_ragging_undertaking', 'Answer Yes or No when the signed anti-ragging undertaking status is provided.', 'UNDERTAKING_REQUIRED');
        }
        $place = self::optionalText(is_array($body['declaration'] ?? null) ? ($body['declaration']['place'] ?? null) : null, 100);
        $declarationAccepted = is_array($body['declaration'] ?? null) && ($body['declaration']['accepted'] ?? null) === true;
        if ($declarationAccepted && $place === null) $fail('declared_place', 'Enter the place where the declaration is signed.', 'DECLARATION_REQUIRED');

        // Certificate details and previous ITI / CTS training history (owner's instruction, 17 December 2026).
        // They are optional: a missing certificate number, date or issuer never blocks saving or approval.
        $issueDate = static function (string $field, string $label) use ($body, $admittedOn, $fail): ?string {
            $value = self::optionalText($body[$field] ?? null, 10);
            if ($value === null) return null;
            if (!DateValue::isValid($value) || $value > $admittedOn) {
                $fail($field, "{$label} must be a valid date and cannot be after the admission date.");
            }
            return $value;
        };
        $ewsDetailsApply = $ews || $stateCategory === 'EWS';
        $ewsIssueDate = $issueDate('ews_certificate_issue_date', 'EWS certificate issue date');
        $ewsAuthority = self::optionalText($body['ews_certificate_authority'] ?? null, 150);
        $residentialIssueDate = $issueDate('residential_certificate_issue_date', 'Residential certificate issue date');
        $residentialAuthority = self::optionalText($body['residential_certificate_authority'] ?? null, 150);
        $medicalNumber = self::optionalText($body['medical_certificate_number'] ?? null, 50);
        $medicalIssueDate = $issueDate('medical_certificate_issue_date', 'Medical certificate issue date');
        $medicalIssuer = self::optionalText($body['medical_certificate_issuer'] ?? null, 150);
        $tcNumber = self::optionalText($body['tc_certificate_number'] ?? null, 50);
        $tcIssueDate = $issueDate('tc_certificate_issue_date', 'TC / character certificate issue date');
        $tcSchool = self::optionalText($body['tc_certificate_issuing_school'] ?? null, 150);
        $previousTraining = $body['previous_iti_training'] ?? null;
        if ($previousTraining !== null && !is_bool($previousTraining)) {
            $fail('previous_iti_training', 'Answer Yes or No for previous ITI / CTS training.');
        }
        $previousName = self::optionalText($body['previous_iti_name'] ?? null, 200);
        $previousTrade = self::optionalText($body['previous_iti_trade'] ?? null, 150);
        $previousSession = self::optionalText($body['previous_iti_session'] ?? null, 50);
        $previousEnrolment = self::optionalText($body['previous_iti_enrolment_number'] ?? null, 50);

        return [
            'no_aadhaar' => $noAadhaar,
            'student' => [
                'guardian_name' => $guardian, 'marital_status' => $marital ?: null, 'blood_group' => $blood ?: null,
                'nationality' => $nationality, 'religion' => $religion ?: null, 'aadhaar_not_available' => $noAadhaar, 'alternate_mobile' => $alternate,
                'pwd_percentage' => $hasDisability ? $percentage : null, 'udid_number' => $hasDisability ? $udid : null, ...$bank,
            ],
            'admission' => [
                'admission_source' => $source, 'iticat_roll_number' => $roll, 'iticat_rank' => $rank, 'iticat_registration_number' => $registration,
                'allotment_letter_number' => $letter, 'allotment_round' => $round,
                'bc_ebc_certificate_number' => null, 'bc_ebc_certificate_issue_date' => null, 'caste_certificate_authority' => null,
                'ews_certificate_number' => $ews || $stateCategory === 'EWS' ? $ewsNumber : null,
                'ews_certificate_issue_date' => $ewsDetailsApply ? $ewsIssueDate : null,
                'ews_certificate_authority' => $ewsDetailsApply ? $ewsAuthority : null,
                'residential_certificate_number' => $domicile ? $residential : null,
                'residential_certificate_issue_date' => $domicile ? $residentialIssueDate : null,
                'residential_certificate_authority' => $domicile ? $residentialAuthority : null,
                'other_quota' => $quota, 'other_quota_detail' => $quota === 'NONE' ? null : $quotaDetail,
                'medical_fitness_certified' => $medical,
                'medical_certificate_number' => $medical ? $medicalNumber : null,
                'medical_certificate_issue_date' => $medical ? $medicalIssueDate : null,
                'medical_certificate_issuer' => $medical ? $medicalIssuer : null,
                'tc_certificate_number' => $tcNumber,
                'tc_certificate_issue_date' => $tcIssueDate,
                'tc_certificate_issuing_school' => $tcSchool,
                'previous_iti_training' => $previousTraining,
                'previous_iti_name' => $previousTraining === true ? $previousName : null,
                'previous_iti_trade' => $previousTraining === true ? $previousTrade : null,
                'previous_iti_session' => $previousTraining === true ? $previousSession : null,
                'previous_iti_enrolment_number' => $previousTraining === true ? $previousEnrolment : null,
                'hostel_required' => $hostel,
                'anti_ragging_undertaking' => $antiRaggingUndertaking, 'declared_place' => $declarationAccepted ? $place : null,
            ],
        ];
    }

    private const ADDRESS_PARTS = ['address_line' => 255, 'village_city' => 150, 'post_office' => 100, 'police_station' => 100, 'block_locality' => 150, 'district' => 100, 'state' => 100, 'pin_code' => 6];

    /** Permanent address, and the correspondence address unless it is the same. */
    private function validateAddress(array $student): array
    {
        $read = function (string $prefix, string $label) use ($student): array {
            $out = [];
            foreach (self::ADDRESS_PARTS as $part => $max) {
                $value = $student["{$prefix}_{$part}"] ?? null;
                $value = is_string($value) ? trim($value) : null;
                $value = $value === '' ? null : $value;
                $length = $value === null ? 0 : Text::length($value);
                if ($length === false || $length > $max
                    || ($part === 'pin_code' && $value !== null && !preg_match('/^[1-9][0-9]{5}$/D', $value))) {
                    ApiResponse::error('VALIDATION_FAILED', "{$label} address has an invalid value (check its length; the PIN code must be 6 digits).", 422,
                        ['fields' => ["{$prefix}_{$part}" => $part === 'pin_code' ? 'Enter a 6-digit PIN code.' : 'This address field is invalid.']]);
                }
                $out["{$prefix}_{$part}"] = $value;
            }
            return $out;
        };
        $permanent = $read('perm', 'Permanent');
        $same = $student['corr_same_as_permanent'] ?? null;
        if ($same !== null && !is_bool($same)) ApiResponse::error('VALIDATION_FAILED', 'Say whether the correspondence address is the same as the permanent address.', 422);
        $correspondence = $same === null ? array_fill_keys(array_map(static fn($p) => "corr_{$p}", array_keys(self::ADDRESS_PARTS)), null)
            : ($same ? array_fill_keys(array_map(static fn($p) => "corr_{$p}", array_keys(self::ADDRESS_PARTS)), null) : $read('corr', 'Correspondence'));
        return [...$permanent, 'corr_same_as_permanent' => $same, ...$correspondence];
    }

    /**
     * Qualification records (one per level) and the level used for the trade's entry qualification. Board, school or
     * college and passing year are recorded for each, with the roll number or the certificate number (or both). The
     * result is optional: total and obtained marks as a pair, or the CGPA out of 10. No record may be above the
     * declared highest qualification.
     *
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function validateQualifications(array $body, ?string $highest, string $dob): array
    {
        $records = $body['qualifications'] ?? null;
        if (!is_array($records) || count($records) < 1 || count($records) > 5 || !array_is_list($records)) {
            ApiResponse::error('VALIDATION_FAILED', 'Add the qualification used for trade eligibility (up to five records).', 422,
                ['fields' => ['qualifications' => 'Add at least one qualification record.']]);
        }
        $year = (int) (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y');
        $levels = [];
        $out = [];
        $subjectMarksMissing = [];
        foreach ($records as $record) {
            $level = is_array($record) ? ($record['qualification_level'] ?? null) : null;
            $basis = is_array($record) ? ($record['subject_basis'] ?? null) : null;
            $board = is_array($record) && is_string($record['board_university'] ?? null) ? trim($record['board_university']) : '';
            $institution = is_array($record) && is_string($record['institution_name'] ?? null) ? trim($record['institution_name']) : '';
            $roll = is_array($record) && is_string($record['roll_number'] ?? null) ? trim($record['roll_number']) : '';
            $certificate = is_array($record) && is_string($record['certificate_number'] ?? null) ? trim($record['certificate_number']) : '';
            $cgpa = is_array($record) ? ($record['cgpa'] ?? null) : null;
            $passing = is_array($record) ? filter_var($record['passing_year'] ?? null, FILTER_VALIDATE_INT) : false;
            $total = is_array($record) ? ($record['total_marks'] ?? null) : null;
            $obtained = is_array($record) ? ($record['obtained_marks'] ?? null) : null;
            $marksValid = ($total === null && $obtained === null)
                || (is_numeric($total) && is_numeric($obtained) && (float) $total >= 0.01 && (float) $total <= 99999.99
                    && (float) $obtained >= 0 && (float) $obtained <= (float) $total);
            // A request without a result type (older clients and files) gets it from its marks or CGPA.
            $resultType = is_array($record) ? ($record['result_type'] ?? null) : null;
            $resultType ??= $cgpa !== null ? 'CGPA' : ($total !== null ? 'MARKS' : null);
            $resultValid = $marksValid && ($cgpa === null
                || (is_numeric($cgpa) && (float) $cgpa >= 0.01 && (float) $cgpa <= 10 && $total === null && $obtained === null))
                && in_array($resultType, [null, 'MARKS', 'CGPA', 'GRADE', 'APPEARING'], true)
                && ($resultType === 'MARKS' || $total === null) && ($resultType === 'CGPA' || $cgpa === null);
            $appearing = $resultType === 'APPEARING';
            $text = static function (string $name, int $max) use ($record): ?string {
                $value = is_array($record) && is_string($record[$name] ?? null) ? trim($record[$name]) : '';
                return $value === '' || Text::length($value) > $max ? null : $value;
            };
            // A same-sector vocational subject is recorded with its name and sector, and an equivalent qualification
            // with the basis of its equivalence, so the Principal can check them against the certificate on approval.
            $vocationalSubject = $basis === 'VOCATIONAL_SAME_SECTOR' ? $text('vocational_subject', 150) : null;
            $vocationalSector = $basis === 'VOCATIONAL_SAME_SECTOR' ? $text('vocational_sector', 100) : null;
            $equivalence = $basis === 'EQUIVALENT' ? $text('equivalence_basis', 200) : null;
            $optional = static function (string $name, int $max, string $label) use ($record): ?string {
                $value = is_array($record) && is_string($record[$name] ?? null) ? trim($record[$name]) : '';
                if (Text::length($value) > $max) {
                    ApiResponse::error('VALIDATION_FAILED', "{$label}: use {$max} characters or fewer.", 422, ['fields' => ['qualifications' => "{$label}: use {$max} characters or fewer."]]);
                }
                return $value === '' ? null : $value;
            };
            $rollCode = $optional('roll_code', 20, 'Roll code');
            $grade = $resultType === 'GRADE' ? $optional('grade', 20, 'Grade') : null;
            $levelName = $level === 'OTHER' ? $optional('qualification_name', 100, 'Name of the qualification') : null;
            if ($level === 'OTHER' && $levelName === null) {
                ApiResponse::error('VALIDATION_FAILED', 'Enter the name of the Other qualification.', 422, ['fields' => ['qualifications' => 'Enter the name of the Other qualification.']]);
            }
            $subjects = $this->subjectMarks(is_array($record) ? ($record['subject_marks'] ?? null) : null);
            if (($basis === 'VOCATIONAL_SAME_SECTOR' && ($vocationalSubject === null || $vocationalSector === null))
                || ($basis === 'EQUIVALENT' && $equivalence === null)) {
                ApiResponse::error('VALIDATION_FAILED', 'Give the vocational subject and its sector, or the basis of the equivalent qualification.', 422,
                    ['fields' => ['qualifications' => 'Vocational subject and sector, or the equivalence basis, are required.']]);
            }
            if (is_string($level) && isset(self::QUALIFICATION_MIN_AGE[$level]) && $passing !== false
                && $passing < (int) substr($dob, 0, 4) + self::QUALIFICATION_MIN_AGE[$level]) {
                $text = self::QUALIFICATION_LABEL[$level] . ': Passing year must be between ' . ((int) substr($dob, 0, 4) + self::QUALIFICATION_MIN_AGE[$level])
                    . ' and ' . ($year + (int) ($resultType === 'APPEARING')) . '.';
                ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
            }
            if ($resultType === 'MARKS' && $total === null) {
                $text = 'Enter the total and obtained marks, or choose another result type.';
                ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
            }
            if ((!isset(self::QUALIFICATION_RANK[$level]) && $level !== 'OTHER') || !in_array($basis, ['SCIENCE_MATHEMATICS', 'VOCATIONAL_SAME_SECTOR', 'EQUIVALENT', 'OTHER'], true)
                || $board === '' || Text::length($board) > 150 || Text::length($institution) > 150 || Text::length($roll) > 50 || Text::length($certificate) > 50
                || $passing === false || $passing < (int) substr($dob, 0, 4) + 8 || $passing > $year + (int) $appearing || !$resultValid) {
                ApiResponse::error('VALIDATION_FAILED', 'Each qualification needs its examination, Science & Maths answer, board and passing year; give marks (obtained not above total) or a CGPA up to 10, as the result type says.', 422,
                    ['fields' => ['qualifications' => 'Complete every qualification record.']]);
            }
            if ($roll === '' && $certificate === '') {
                ApiResponse::error('VALIDATION_FAILED', 'Each qualification needs its roll number or its certificate number.', 422,
                    ['fields' => ['qualifications' => 'Enter the roll number or the certificate number of every qualification.']]);
            }
            if (isset($levels[$level])) {
                ApiResponse::error('DUPLICATE_QUALIFICATION', 'Record each qualification level once.', 422, ['fields' => ['qualifications' => 'Each level can appear only once.']]);
            }
            if ($highest !== null && $level !== 'OTHER' && self::QUALIFICATION_RANK[$level] > self::QUALIFICATION_RANK[$highest]) {
                ApiResponse::error('QUALIFICATION_ABOVE_HIGHEST', 'A qualification record is above the declared highest qualification.', 422,
                    ['fields' => ['highest_qualification' => 'The highest qualification must be at least every recorded qualification.']]);
            }
            // Mathematics / Science passed, as on the marksheet, for a Science-and-Mathematics record only.
            $passed = [];
            foreach (['mathematics_passed', 'science_passed'] as $name) {
                $answer = $basis === 'SCIENCE_MATHEMATICS' && !$appearing ? ($record[$name] ?? null) : null;
                if ($answer !== null && !is_bool($answer)) {
                    ApiResponse::error('VALIDATION_FAILED', 'Say whether Mathematics and Science were passed.', 422,
                        ['fields' => ['qualifications' => 'Say whether Mathematics and Science were passed.']]);
                }
                $passed[$name] = $answer === null ? null : (int) $answer;
            }
            // Same rule as the form: a subject below 30% of its marks cannot be recorded as passed.
            foreach ($subjects === null ? [] : json_decode($subjects, true) as $subject) {
                $key = ['science' => 'science_passed', 'mathematics' => 'mathematics_passed'][mb_strtolower($subject['subject'])] ?? null;
                if ($key !== null && $passed[$key] === 1 && (float) $subject['obtained_marks'] * 100 < 30 * (float) $subject['max_marks']) {
                    $text = ucfirst(mb_strtolower($subject['subject'])) . ': marks below 30% cannot be marked Passed.';
                    ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
                }
            }
            // A 10th marksheet shows the Science and Mathematics marks; a trade that needs both subjects asks for them.
            if ($resultType === 'MARKS' && $level === '10TH' && $basis === 'SCIENCE_MATHEMATICS'
                && array_diff(['science', 'mathematics'], array_map(static fn(array $subject): string => mb_strtolower($subject['subject']), $subjects === null ? [] : json_decode($subjects, true))) !== []) {
                $subjectMarksMissing[] = $level;
            }
            $levels[$level] = true;
            $out[] = ['qualification_level' => $level, 'qualification_name' => $levelName, 'subject_basis' => $basis, 'vocational_subject' => $vocationalSubject,
                'vocational_sector' => $vocationalSector, 'equivalence_basis' => $equivalence, 'board_university' => $board, 'institution_name' => $institution === '' ? null : $institution, 'roll_code' => $rollCode, 'roll_number' => $roll === '' ? null : $roll,
                'certificate_number' => $certificate === '' ? null : $certificate,
                'passing_year' => $passing, 'result_type' => $resultType, 'grade' => $grade, 'total_marks' => $total === null ? null : number_format((float) $total, 2, '.', ''),
                'obtained_marks' => $obtained === null ? null : number_format((float) $obtained, 2, '.', ''),
                'cgpa' => $cgpa === null ? null : number_format((float) $cgpa, 2, '.', ''), 'subject_marks' => $subjects, ...$passed];
        }
        $eligibility = $body['eligibility_qualification'] ?? null;
        if (!is_string($eligibility) || !isset($levels[$eligibility])) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose which recorded qualification is used for trade eligibility.', 422,
                ['fields' => ['eligibility_qualification' => 'Choose the qualification used for trade eligibility.']]);
        }
        return [$out, $eligibility, $subjectMarksMissing];
    }

    /**
     * The highest recorded qualification, worked out from the cards: highest level rank first, then (for
     * the equal 12th / Diploma rank) the later passing year, keeping the first card on a tie. This mirrors
     * the admission form's highestValues(); an Other qualification has no known level and does not count.
     */
    private static function highestRecordedQualification(array $qualifications): ?string
    {
        $topLevel = null;
        $topYear = 0;
        foreach ($qualifications as $record) {
            $level = $record['qualification_level'] ?? null;
            if (!is_string($level) || !isset(self::QUALIFICATION_RANK[$level])) continue;
            $year = (int) ($record['passing_year'] ?? 0);
            if ($topLevel === null || self::QUALIFICATION_RANK[$level] > self::QUALIFICATION_RANK[$topLevel]
                || (self::QUALIFICATION_RANK[$level] === self::QUALIFICATION_RANK[$topLevel] && $year > $topYear)) {
                $topLevel = $level;
                $topYear = $year;
            }
        }
        return $topLevel;
    }

    private const SUBJECT_LIMIT = 12;

    /**
     * Optional subject-wise marks of one examination, as on the marksheet: up to 12 subjects, each with its name
     * (unique within the examination), maximum marks and marks obtained. Stored as canonical JSON text, so the stored
     * and submitted records compare as strings (re-admission match, correction history). None given: null.
     */
    private function subjectMarks(mixed $subjects): ?string
    {
        if ($subjects === null || $subjects === []) return null;
        $fail = static fn(string $text): never => ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
        if (!is_array($subjects) || !array_is_list($subjects) || count($subjects) > self::SUBJECT_LIMIT) {
            $fail('Record up to ' . self::SUBJECT_LIMIT . ' subjects for an examination.');
        }
        $out = [];
        $names = [];
        foreach ($subjects as $subject) {
            $name = is_array($subject) && is_string($subject['subject'] ?? null) ? trim($subject['subject']) : '';
            $max = is_array($subject) ? ($subject['max_marks'] ?? null) : null;
            $got = is_array($subject) ? ($subject['obtained_marks'] ?? null) : null;
            if ($name === '' || Text::length($name) > 60 || !is_numeric($max) || !is_numeric($got)) {
                $fail('Each subject needs its name (up to 60 characters), maximum marks and marks obtained.');
            }
            if ((float) $max <= 0 || (float) $max > 999.99 || (float) $got < 0 || (float) $got > (float) $max) {
                $fail("Marks of {$name}: maximum marks more than 0 and at most 999.99, marks obtained not above them.");
            }
            $key = mb_strtolower($name);
            if (isset($names[$key])) $fail("{$name} is listed twice.");
            $names[$key] = true;
            $out[] = ['subject' => $name, 'max_marks' => number_format((float) $max, 2, '.', ''), 'obtained_marks' => number_format((float) $got, 2, '.', '')];
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** UIDAI Aadhaar numbers end in a Verhoeff check digit. */
    public static function validAadhaar(string $number): bool
    {
        static $d = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],
            [4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],
            [8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]];
        static $p = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
            [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]];
        $check = 0;
        foreach (array_reverse(str_split($number)) as $i => $digit) {
            $check = $d[$check][$p[$i % 8][(int) $digit]];
        }
        return $check === 0;
    }

    private const QUALIFICATION_RANK = ['8TH' => 1, '10TH' => 2, '12TH' => 3, 'DIPLOMA' => 3, 'GRADUATE_AND_ABOVE' => 4];
    /** Youngest plausible age at passing, by level (the form uses the same table). Other: only birth year + 8. */
    private const QUALIFICATION_MIN_AGE = ['8TH' => 12, '10TH' => 14, '12TH' => 16, 'DIPLOMA' => 17, 'GRADUATE_AND_ABOVE' => 19];
    private const QUALIFICATION_LABEL = ['8TH' => '8th', '10TH' => '10th', '12TH' => '12th', 'DIPLOMA' => 'Diploma', 'GRADUATE_AND_ABOVE' => 'Graduate and Above'];

    /**
     * DGT trade curriculum: "Entry Qualification" (8th or 10th pass, some trades with Science and Mathematics)
     * and "Minimum Age ... as on first day of academic session" (the intake's training start date).
     * The syllabus wording is shown to users; the check uses the internal qualification-level code recorded with it.
     * An optional maximum age (NULL = no upper limit) is applied on the same date when one is recorded.
     * $subjectMarksMissing: 10th records entered with marks but without the Science and Mathematics marks.
     */
    private function requireTradeEntry(array $trade, array $student, ?array $eligibility = null, bool $resultsRequired = false, array $subjectMarksMissing = []): void
    {
        if ($trade['entry_qualification'] === null || $trade['entry_qualification_level'] === null
            || $trade['entry_subject_rule'] === null || $trade['minimum_age_years'] === null) {
            ApiResponse::error('TRADE_ENTRY_RULES_MISSING',
                "Record the DGT entry qualification and minimum age for {$trade['trade_name']} (global-master.php trade entry) before admitting trainees.", 422);
        }
        // The qualification named for trade eligibility is checked against the trade master; admissions recorded
        // before the final form (no eligibility record) are checked on the highest qualification only.
        $level = $eligibility['qualification_level'] ?? $student['highest_qualification'] ?? '';
        $rank = self::QUALIFICATION_RANK[$level] ?? 0;
        if ($level === 'OTHER') {
            // Its level is not known to the ERP: it counts only as an equivalent, which the Principal checks on approval.
            if ($eligibility['subject_basis'] !== 'EQUIVALENT') {
                $text = 'An Other qualification counts for trade eligibility only as an equivalent qualification, with the basis of its equivalence.';
                ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', $text, 422, ['fields' => ['eligibility_qualification' => $text]]);
            }
        } elseif ($rank < self::QUALIFICATION_RANK[$trade['entry_qualification_level']]) {
            ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', "{$trade['trade_name']} entry qualification: {$trade['entry_qualification']}", 422,
                ['fields' => ['eligibility_qualification' => "Needs {$trade['entry_qualification']}"]]);
        }
        // 12th and Diploma share a rank for ordering only: a Diploma counts for a 12th-entry trade
        // only when the trainee's record is the equivalent qualification route.
        if ($level === 'DIPLOMA' && $trade['entry_qualification_level'] === '12TH'
            && ($eligibility['subject_basis'] ?? null) !== 'EQUIVALENT') {
            $text = "A Diploma is accepted for {$trade['trade_name']} (a 12th-entry trade) only as an equivalent qualification.";
            ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', $text, 422,
                ['fields' => ['eligibility_qualification' => $text]]);
        }
        if ($subjectMarksMissing !== [] && $trade['entry_subject_rule'] === 'SCIENCE_MATHEMATICS') {
            ApiResponse::error('SUBJECT_MARKS_REQUIRED', 'Enter the Science and Mathematics marks of the 10th.', 422,
                ['fields' => ['qualifications' => 'Enter the Science and Mathematics marks of the 10th.']]);
        }
        // A Science-and-Mathematics record counts only with both subjects passed. A result not recorded (an application
        // saved before it was stored) is refused on a new or edited application, not at approval.
        if ($eligibility !== null && $trade['entry_subject_rule'] === 'SCIENCE_MATHEMATICS' && $eligibility['subject_basis'] === 'SCIENCE_MATHEMATICS') {
            $results = ['Mathematics' => $eligibility['mathematics_passed'] ?? null, 'Science' => $eligibility['science_passed'] ?? null];
            $failed = array_keys(array_filter($results, static fn($v) => $v !== null && !(int) $v));
            if ($failed !== []) {
                $text = "{$trade['trade_name']} needs Science and Mathematics passed; " . implode(' and ', $failed) . ' not passed in this qualification.';
                ApiResponse::error('TRADE_SUBJECTS_NOT_MET', $text, 422, ['fields' => ['eligibility_qualification' => $text]]);
            }
            if ($resultsRequired && $eligibility['result_type'] !== 'APPEARING' && in_array(null, $results, true)) {
                ApiResponse::error('TRADE_SUBJECTS_NOT_MET', 'Say whether Mathematics and Science were passed.', 422,
                    ['fields' => ['qualifications' => 'Say whether Mathematics and Science were passed.']]);
            }
        }
        // Trade syllabus entry qualification, e.g. Electrician: "10th class examination passed with Science and
        // Mathematics or with vocational subject in same sector or its equivalent."
        if ($eligibility !== null && $trade['entry_subject_rule'] === 'SCIENCE_MATHEMATICS'
            && !in_array($eligibility['subject_basis'], ['SCIENCE_MATHEMATICS', 'VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'], true)) {
            ApiResponse::error('TRADE_SUBJECTS_NOT_MET', "{$trade['trade_name']} entry qualification: {$trade['entry_qualification']} {$trade['entry_subjects']}", 422,
                ['fields' => ['eligibility_qualification' => 'This trade needs Science and Mathematics, a vocational subject in the same sector, or an equivalent qualification.']]);
        }
        $start = new DateTimeImmutable($trade['training_start_date']);
        $years = (int) $trade['minimum_age_years'];
        $latestBirth = $start->modify("-{$years} years")->format('Y-m-d');
        if ($student['date_of_birth'] > $latestBirth) {
            ApiResponse::error('TRADE_MINIMUM_AGE_NOT_MET',
                "{$trade['trade_name']} requires a minimum age of {$years} years on the session start date {$trade['training_start_date']}.", 422);
        }
        if ($trade['maximum_age_years'] !== null) {
            $maximum = (int) $trade['maximum_age_years'];
            // Older than the maximum: the (maximum + 1)th birthday falls on or before the session start date.
            $tooOldBirth = $start->modify('-' . ($maximum + 1) . ' years')->format('Y-m-d');
            if ($student['date_of_birth'] <= $tooOldBirth) {
                ApiResponse::error('TRADE_MAXIMUM_AGE_EXCEEDED',
                    "{$trade['trade_name']} allows a maximum age of {$maximum} years on the session start date {$trade['training_start_date']}.", 422);
            }
        }
    }

    private function lockAdmissionBatch(int $instituteId, int $batchId): array
    {
        $batch = $this->db->prepare(
            "SELECT t.unit_strength AS seat_capacity,
                    u.affiliation_order_number,
                    b.academic_intake_id, t.trade_name, u.unit_number,
                    acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern,
                    ai.admission_start_date, ai.admission_end_date, ai.training_start_date, g.is_dst_affiliated, s.shift_number,
                    t.entry_qualification, t.entry_subjects, t.minimum_age_years, t.maximum_age_years, t.entry_qualification_level, t.entry_subject_rule
             FROM batches b
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             WHERE b.id = ? AND b.institute_id = ? AND b.status = 'ACTIVE' AND ai.status = 'ACTIVE'
               AND g.status = 'ACTIVE' AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED'
                   AND TRIM(COALESCE(u.affiliation_order_number, '')) <> ''
               AND t.status = 'ACTIVE' AND s.status = 'ACTIVE' FOR UPDATE"
        );
        $batch->execute([$batchId, $instituteId]);
        $row = $batch->fetch();
        if (!$row) {
            ApiResponse::error('BATCH_NOT_READY', 'Select an active batch, intake and affiliated ITSU in this institute.', 422);
        }
        $this->requireIntakeShift($row['training_pattern'], (int) $row['shift_number']);
        if (trim((string) $row['affiliation_order_number']) === '') {
            $this->db->rollBack();
            ApiResponse::error('AFFILIATION_REQUIRED', 'Confirm the trade-unit affiliation order before admitting trainees.', 422);
        }
        $this->requireFreeItsu($instituteId, $batchId);
        return $row;
    }

    private function requireAdmissionDate(array $intake, string $admittedOn, string $today): void
    {
        if ($admittedOn > $today) {
            ApiResponse::error('INVALID_ADMISSION_DATE', 'Admission date cannot be in the future.', 422);
        }
        if ($intake['admission_start_date'] !== null && $admittedOn < $intake['admission_start_date']) {
            ApiResponse::error('INVALID_ADMISSION_DATE', 'Admission date cannot precede the intake opening date.', 422);
        }
        // DGT admission calendar: no admission after the notified last date. Extensions are
        // recorded by amending the intake dates (with the order reference), not per trainee.
        if ($admittedOn > $intake['admission_end_date']) {
            ApiResponse::error('INVALID_ADMISSION_DATE', 'Admission date is after the intake closing date (' . $intake['admission_end_date'] . ').', 422);
        }
    }

    /**
     * SIDH upload checklist for the session (DGT CTS calendar 2026, Annexure-II): row 6 "Trainee Age should be
     * greater than 14 years as on 2026-08-17" and row 16 "Session number must be 82026". The 2025 values come
     * from the CTS 2025 calendar checklist.
     */
    private function requireSessionEligibility(int $year, string $sessionCode, string $birthDate, ?string $trainingStart, string $expectedCode): void
    {
        if ($sessionCode !== $expectedCode) {
            ApiResponse::error('DGT_SESSION_ELIGIBILITY_FAILED', 'Session code must match the selected batch academic session.', 422);
        }
        $cutoff = [2025 => '2011-09-01', 2026 => '2012-08-17'][$year] ?? null;
        if ($cutoff !== null) {
            if ($birthDate >= $cutoff) {
                ApiResponse::error('DGT_SESSION_ELIGIBILITY_FAILED',
                    "CTS Session {$year} requires session code {$expectedCode} and a birth date before {$cutoff}.", 422);
            }
        }
        // Minimum age for every session is the trade's DGT minimum age on the session start date (requireTradeEntry).
    }

    public function createAdmission(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        ApiResponse::json($this->saveNewAdmission($instituteId, (int) $session['user_id'], $this->validatedBody()), 201);
    }

    /**
     * Validates and saves one new application (PENDING). The admission form and the CSV import both use it, so every
     * rule is the same. The caller has checked the institute and the admission.manage permission.
     *
     * @return array{id: int, application_number: string, student_id: int, admission_status: string}
     */
    public function saveNewAdmission(int $instituteId, int $actorId, array $body, ?callable $afterInsert = null): array
    {
        $admission = $this->validateAdmissionPayload($body);
        $batchId = $admission['batch_id'];
        $sessionCode = $admission['dgt_session_code'];
        $admittedOn = $admission['admitted_on'];
        $traineeType = $admission['trainee_type'];
        $dual = $admission['is_dual_mode'];
        $student = $admission['student'];
        // Explicit reuse prevents treating a returning trainee as a new identity.
        // Never infer identity solely from shared mobile numbers, email or names.
        $reuseId = $body['reuse_student_id'] ?? null;
        if ($reuseId !== null) {
            $reuseId = filter_var($reuseId, FILTER_VALIDATE_INT);
            if ($reuseId === false || $reuseId < 1) {
                ApiResponse::error('VALIDATION_FAILED', 'Existing trainee ID must be a positive integer.', 422);
            }
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $batchRow = $this->lockAdmissionBatch($instituteId, $batchId);
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            // New admissions close with the intake's last admission date; an extension amends the intake dates.
            if ($today > $batchRow['admission_end_date']) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_CLOSED', 'Admissions for this batch closed on ' . $batchRow['admission_end_date'] . '.', 409);
            }
            $this->requireAdmissionDate($batchRow, $admittedOn, $today);
            $this->requireVacantSeat($instituteId, $batchId, $batchRow);
            $this->requireSessionEligibility((int) $batchRow['dgt_session'], $sessionCode, $student['date_of_birth'], $batchRow['training_start_date'], $batchRow['dgt_session_code']);
            $this->requireTradeEntry($batchRow, $student, $this->eligibilityRecord($admission), true, $admission['subject_marks_missing']);
            $courseYearPlan = $pdo->prepare(
                'SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ?
                 AND course_year = 1'
            );
            $courseYearPlan->execute([$instituteId, $batchId]);
            if (!$courseYearPlan->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_PLAN_REQUIRED', 'Create the batch Course Year 1 plan before recording an admission.', 422);
            }
            if ((int) $dual !== (int) $batchRow['is_dst_affiliated']) {
                $pdo->rollBack();
                ApiResponse::error('DUAL_MODE_MISMATCH', 'Dual Mode must match the ITSU DST affiliation.', 422);
            }

            if ($reuseId !== null) {
                $findStudent = $pdo->prepare(
                    'SELECT * FROM students WHERE id = ? AND institute_id = ? FOR UPDATE'
                );
                $findStudent->execute([$reuseId, $instituteId]);
                $existing = $findStudent->fetch();
                if (!$existing) {
                    $pdo->rollBack();
                    ApiResponse::error('STUDENT_NOT_FOUND', 'Existing trainee does not belong to this institute.', 404);
                }
                // A trainee recorded before the final admission form gets the details that are still empty
                // (address, APAAR) filled in; every detail already on record must match. Only individual NULL
                // columns are fillable, never the other columns of a group whose trigger column is NULL.
                $fillIn = self::legacyFillFields($existing, $student);
                $storedQualifications = $this->storedQualifications($instituteId, (int) $reuseId);
                if (!$this->traineeDetailsMatch(array_diff_key($student, array_flip($fillIn)), $existing)
                    || ($storedQualifications !== [] && !$this->qualificationsMatch($admission['qualifications'], $storedQualifications))) {
                    $pdo->rollBack();
                    ApiResponse::error('STUDENT_DETAILS_MISMATCH', 'Existing trainee details must match the submitted record.', 409);
                }
                $open = $pdo->prepare(
                    "SELECT 1 FROM admissions a
                     LEFT JOIN enrollments e ON e.institute_id = a.institute_id
                       AND e.admission_id = a.id AND e.status IN ('PROVISIONAL','ACTIVE')
                     WHERE a.institute_id = ? AND a.student_id = ?
                       AND (a.admission_status IN ('PENDING','CORRECTION_REQUIRED')
                            OR (a.admission_status = 'APPROVED' AND e.id IS NOT NULL))
                     LIMIT 1 FOR UPDATE"
                );
                $open->execute([$instituteId, $reuseId]);
                if ($open->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('STUDENT_ADMISSION_EXISTS', 'Trainee already has an active or pending admission.', 409);
                }
                $studentId = (int) $reuseId;
                $this->requireAadhaarOnRecord($student, $existing);
                if ($fillIn !== []) {
                    // Quota fields belong in admissions table, not students table.
                    $studentForUpdate = array_intersect_key($student, array_flip($fillIn));
                    unset($studentForUpdate['non_domicile_quota_flag'], $studentForUpdate['quota_type_applied']);
                    if ($studentForUpdate !== []) $this->updateStudent($instituteId, $studentId, $studentForUpdate);
                }
            } else {
                $this->requireAadhaarOnRecord($student, null);
                // UID is an identity signal. An explicit reuse is required when it already exists.
                if (($student['uid_hash'] ?? null) !== null) {
                    $duplicate = $pdo->prepare(
                        'SELECT id FROM students WHERE institute_id = ? AND uid_hash = ? LIMIT 1'
                    );
                    $duplicate->execute([$instituteId, $student['uid_hash']]);
                    if ($duplicate->fetchColumn()) {
                        $pdo->rollBack();
                        ApiResponse::error(
                            'STUDENT_REUSE_REQUIRED',
                            'This UID already belongs to an institute trainee. Select the existing trainee record.', 409
                        );
                    }
                }
                // Column names come from validateAdmissionPayload's fixed keys, never from the request.
                // Quota fields belong in admissions table, not students table.
                $studentForInsert = $student;
                unset($studentForInsert['non_domicile_quota_flag'], $studentForInsert['quota_type_applied']);
                $insertStudent = $pdo->prepare(
                    'INSERT INTO students (institute_id, ' . implode(', ', array_keys($studentForInsert)) . ')
                     VALUES (?' . str_repeat(', ?', count($studentForInsert)) . ')'
                );
                $insertStudent->execute([$instituteId, ...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($studentForInsert))]);
                $studentId = (int) $pdo->lastInsertId();
            }
            $qualificationIds = $this->saveQualifications($instituteId, $studentId, $admission['qualifications'], $actorId, null);
            $this->requireFreeIticatRoll($instituteId, $admission['admission_extra']['iticat_roll_number'], null);
            $extra = $admission['admission_extra'];
            // Column names come from validateFormV2's fixed keys, never from the request.
            $insertAdmission = $pdo->prepare(
                "INSERT INTO admissions (institute_id, student_id, batch_id, application_number,
                 admitted_on, trainee_type, is_dual_mode, eligibility_qualification_id, admission_undertaking,
                 declaration_accepted, declared_by, declared_by_name, declared_on,
                 quota_type_applied, non_domicile_quota_flag, created_by, " . implode(', ', array_keys($extra)) . ")
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . str_repeat(', ?', count($extra)) . ")"
            );
            $applicationNumber = $this->nextApplicationNumber($instituteId, (int) $batchRow['dgt_session']);
            $insertAdmission->execute([
                $instituteId, $studentId, $batchId, $applicationNumber, $admittedOn,
                $traineeType, (int) $dual, $qualificationIds[$admission['eligibility_qualification']], (int) $admission['admission_undertaking'],
                (int) $admission['declaration']['accepted'], $admission['declaration']['declared_by'], $admission['declaration']['declared_by_name'],
                $admission['declaration']['accepted'] ? $today : null,
                $student['quota_type_applied'] ?? null, (int) ($student['non_domicile_quota_flag'] ?? false), $actorId,
                ...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($extra)),
            ]);
            $admissionId = (int) $pdo->lastInsertId();
            $history = $pdo->prepare(
                "INSERT INTO admission_review_history (admission_id, from_status, to_status, actor_user_id)
                 VALUES (?, NULL, 'PENDING', ?)"
            );
            $history->execute([$admissionId, $actorId]);
            // The bulk importer uses this hook to mark its item in the same transaction as the admission,
            // so an interrupted import can recognise the admission it already created.
            if ($afterInsert !== null) $afterInsert($admissionId, $studentId, $applicationNumber);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                $this->duplicateError($error);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        return ['id' => $admissionId, 'application_number' => $applicationNumber, 'student_id' => $studentId, 'admission_status' => 'PENDING'];
    }

    private const STATE_CATEGORIES = ['UR', 'EWS', 'BC', 'EBC', 'RCG', 'SC', 'ST'];

    /** Bihar reservation fields (5 December 2026); a trainee recorded earlier has them empty and gets them filled in. */
    private const STATE_STUDENT_FIELDS = ['state_reservation_category', 'bihar_domicile'];

    /** Student columns added by the final admission form; a trainee recorded earlier has them empty. */
    private const BASELINE_STUDENT_FIELDS = ['perm_address_line', 'perm_village_city', 'perm_block_locality', 'perm_district', 'perm_state', 'perm_pin_code',
        'corr_same_as_permanent', 'corr_address_line', 'corr_village_city', 'corr_block_locality', 'corr_district', 'corr_state', 'corr_pin_code',
        'apaar_id', 'apaar_consent'];

    /** The signed consent form for a minor's APAAR ID (11 December 2026); empty for an adult and for older records. */
    private const APAAR_FORM_FIELDS = ['apaar_consent_form_reference', 'apaar_consent_signed_at', 'apaar_consent_signed_by'];

    /** Student columns added by the admission form update (9 December 2026); a trainee recorded earlier has them empty. */
    private const FORM_V2_STUDENT_FIELDS = ['guardian_name', 'marital_status', 'blood_group', 'nationality', 'religion',
        'aadhaar_not_available', 'alternate_mobile', 'perm_post_office', 'perm_police_station', 'corr_post_office', 'corr_police_station',
        'pwd_percentage', 'udid_number', 'bank_account_holder', 'bank_name', 'bank_ifsc', 'bank_account_number'];

    /**
     * Aadhaar may be awaited at admission entry. validateAdmissionPayload checks the number when given and
     * forbids a number together with the no-Aadhaar answer; the DET / SIDH stage still needs the answer.
     */
    private function requireAadhaarOnRecord(array $student, ?array $stored): void
    {
        // Contradictions are validated in validateFormV2; missing Aadhaar is allowed until the official upload.
    }

    /** One ITICAT roll number belongs to one open or approved admission in the institute. */
    private function requireFreeIticatRoll(int $instituteId, ?string $roll, ?int $exceptAdmissionId): void
    {
        if ($roll === null) return;
        $query = $this->db->prepare(
            "SELECT 1 FROM admissions WHERE institute_id = ? AND iticat_roll_number = ? AND id <> ?
               AND admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED') LIMIT 1"
        );
        $query->execute([$instituteId, $roll, $exceptAdmissionId ?? 0]);
        if ($query->fetchColumn()) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            ApiResponse::error('ITICAT_ROLL_IN_USE', 'This ITICAT roll number is already on another admission of this institute.', 409,
                ['fields' => ['iticat_roll_number' => 'Already used on another admission.']]);
        }
    }

    /** @param array<string, mixed> $fields validated student fields (fixed keys) */
    private function updateStudent(int $instituteId, int $studentId, array $fields): void
    {
        $update = $this->db->prepare('UPDATE students SET ' . implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($fields)))
            . ' WHERE id = ? AND institute_id = ?');
        $update->execute([...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($fields)), $studentId, $instituteId]);
    }

    private function eligibilityRecord(array $admission): array
    {
        foreach ($admission['qualifications'] as $record) {
            if ($record['qualification_level'] === $admission['eligibility_qualification']) return $record;
        }
        throw new LogicException('Eligibility qualification is validated to be one of the records.');
    }

    /**
     * A vocational subject or equivalent qualification is accepted only after the Principal has checked it
     * against the original certificate. Approved edits re-check the trade-entry rules, so they must also
     * come back through this check when the basis of eligibility changes.
     */
    private static function eligibilityNeedsVerification(array $eligibility, string $entrySubjectRule): bool
    {
        $basis = $eligibility['subject_basis'] ?? null;
        return ($eligibility['qualification_level'] ?? null) === 'OTHER'
            || $basis === 'EQUIVALENT'
            || ($entrySubjectRule === 'SCIENCE_MATHEMATICS' && $basis === 'VOCATIONAL_SAME_SECTOR');
    }

    /**
     * The facts of the eligibility record that the Principal's certificate check covered: the basis of
     * equivalence plus the certificate / examination that was checked. Correcting any of them is a
     * different certificate, so it needs the check again.
     */
    private static function eligibilityVerificationSignature(array $eligibility): string
    {
        return implode("\x1F", [
            (string) ($eligibility['qualification_level'] ?? ''),
            (string) ($eligibility['qualification_name'] ?? ''),
            (string) ($eligibility['subject_basis'] ?? ''),
            (string) ($eligibility['equivalence_basis'] ?? ''),
            (string) ($eligibility['vocational_subject'] ?? ''),
            (string) ($eligibility['vocational_sector'] ?? ''),
            (string) ($eligibility['board_university'] ?? ''),
            (string) ($eligibility['institution_name'] ?? ''),
            (string) ($eligibility['passing_year'] ?? ''),
            (string) ($eligibility['roll_code'] ?? ''),
            (string) ($eligibility['roll_number'] ?? ''),
            (string) ($eligibility['certificate_number'] ?? ''),
        ]);
    }

    private const QUALIFICATION_FIELDS = ['qualification_name', 'subject_basis', 'vocational_subject', 'vocational_sector', 'equivalence_basis',
        'board_university', 'institution_name', 'roll_code', 'roll_number', 'certificate_number', 'passing_year', 'result_type', 'grade', 'total_marks', 'obtained_marks', 'cgpa', 'subject_marks', 'mathematics_passed', 'science_passed'];

    /** @return array<string, array<string, mixed>> keyed by level; removed records only when asked for */
    private function storedQualifications(int $instituteId, int $studentId, bool $withRemoved = false): array
    {
        $rows = $this->db->prepare(
            'SELECT id, qualification_level, ' . implode(', ', self::QUALIFICATION_FIELDS) . ', removed_at
             FROM student_qualifications WHERE institute_id = ? AND student_id = ?' . ($withRemoved ? '' : ' AND removed_at IS NULL') . '
             ORDER BY passing_year, id FOR UPDATE'
        );
        $rows->execute([$instituteId, $studentId]);
        $out = [];
        foreach ($rows->fetchAll() as $row) $out[$row['qualification_level']] = $row;
        return $out;
    }

    private function qualificationsMatch(array $submitted, array $stored): bool
    {
        if (count($submitted) !== count($stored)) return false;
        foreach ($submitted as $record) {
            $row = $stored[$record['qualification_level']] ?? null;
            // Records saved before the school / college was asked for get it filled in on re-admission.
            if ($row !== null && $row['institution_name'] === null) unset($record['institution_name']);
            // So do the details asked for later: subject results and marks, roll code and result type.
            foreach (['mathematics_passed', 'science_passed', 'subject_marks', 'roll_code', 'result_type', 'grade'] as $name) {
                if ($row !== null && $row[$name] === null) unset($record[$name]);
            }
            if ($row === null || !$this->traineeDetailsMatch($record, $row)) return false;
        }
        return true;
    }

    /**
     * Writes the trainee's qualification records, one per level. Nothing is deleted: a changed record keeps its row,
     * a level no longer listed is marked removed (and restored if listed again), and every change is written to
     * student_qualification_history with its before and after values.
     *
     * @return array<string, int> record id by level
     */
    private function saveQualifications(int $instituteId, int $studentId, array $records, int $actorId, ?int $admissionId): array
    {
        $stored = $this->storedQualifications($instituteId, $studentId, true);
        $snapshot = static fn(array $row): array => array_intersect_key($row, array_flip(self::QUALIFICATION_FIELDS));
        $history = $this->db->prepare(
            'INSERT INTO student_qualification_history (institute_id, student_id, qualification_id, admission_id, qualification_level,
             action, before_values, after_values, actor_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $log = function (int $id, string $level, string $action, ?array $before, ?array $after) use ($history, $instituteId, $studentId, $admissionId, $actorId): void {
            $history->execute([$instituteId, $studentId, $id, $admissionId, $level, $action,
                $before === null ? null : json_encode($before), $after === null ? null : json_encode($after), $actorId]);
        };
        $columns = self::QUALIFICATION_FIELDS;
        $insert = $this->db->prepare(
            'INSERT INTO student_qualifications (institute_id, student_id, qualification_level, ' . implode(', ', $columns) . ')
             VALUES (?, ?, ?' . str_repeat(', ?', count($columns)) . ')'
        );
        $update = $this->db->prepare(
            'UPDATE student_qualifications SET ' . implode(', ', array_map(static fn($c) => "{$c} = ?", $columns)) . ',
             removed_at = NULL, removed_by = NULL WHERE id = ? AND institute_id = ?'
        );
        $ids = [];
        foreach ($records as $record) {
            $level = $record['qualification_level'];
            $after = $snapshot($record);
            $row = $stored[$level] ?? null;
            if ($row === null) {
                $insert->execute([$instituteId, $studentId, $level, ...array_values($after)]);
                $ids[$level] = (int) $this->db->lastInsertId();
                $log($ids[$level], $level, 'ADDED', null, $after);
                continue;
            }
            $ids[$level] = (int) $row['id'];
            $removed = $row['removed_at'] !== null;
            if ($removed || !$this->traineeDetailsMatch($after, $row)) {
                $update->execute([...array_values($after), $row['id'], $instituteId]);
                $log((int) $row['id'], $level, $removed ? 'RESTORED' : 'CHANGED', $snapshot($row), $after);
            }
        }
        $remove = $this->db->prepare('UPDATE student_qualifications SET removed_at = UTC_TIMESTAMP(), removed_by = ? WHERE id = ? AND institute_id = ?');
        foreach (array_diff_key($stored, $ids) as $level => $row) {
            if ($row['removed_at'] !== null) continue;
            $remove->execute([$actorId, $row['id'], $instituteId]);
            $log((int) $row['id'], (string) $level, 'REMOVED', $snapshot($row), null);
        }
        return $ids;
    }

    /** Application numbers are issued by the shared DocumentNumber helper; see there for the format. */
    private function nextApplicationNumber(int $instituteId, int $sessionYear): string
    {
        return DocumentNumber::nextApplicationNumber($this->db, $instituteId, $sessionYear);
    }

    /**
     * Names the conflicting value. DGT CTS calendar 2026 para 6.1(b)/6.2(b): each trainee needs a unique
     * mobile number and email for the SIDH account, and the SRN is unique per trainee.
     */
    private function duplicateError(PDOException $error): never
    {
        $message = $error->getMessage();
        foreach ([
            'uq_student_mobile' => ['MOBILE_IN_USE', 'mobile_number', 'This mobile number is already registered for another trainee. SIDH needs a unique mobile number per trainee.'],
            'uq_student_email' => ['EMAIL_IN_USE', 'email', 'This email address is already registered for another trainee. SIDH needs a unique email per trainee.'],
            'uq_student_uid' => ['UID_IN_USE', 'uid_number', 'This Aadhaar number is already recorded for a trainee in this institute.'],
            'uq_student_apaar' => ['APAAR_IN_USE', 'apaar_id', 'This APAAR ID is already recorded for another trainee in this institute.'],
            'uq_admission_srn' => ['SRN_IN_USE', 'state_registration_number', 'This State Registration Number is already recorded on another admission.'],
            'uq_admission_active_iticat_roll' => ['ITICAT_ROLL_IN_USE', 'iticat_roll_number', 'This ITICAT roll number is already on another admission of this institute.'],
        ] as $key => [$code, $field, $text]) {
            if (str_contains($message, $key)) {
                ApiResponse::error($code, $text, 409, ['fields' => [$field => $text]]);
            }
        }
        ApiResponse::error('ADMISSION_DUPLICATE', 'A student or registration value already exists.', 409);
    }

    public function updateAdmissionPortalStatus(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.portal');
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'portal_status' => ['required' => true, 'values' => ['SENT_BACK', 'DET_UPLOADED', 'SIDH_VERIFIED']],
            'portal_reference' => ['required' => true, 'max' => 191],
            'prn' => ['required' => ($body['portal_status'] ?? null) === 'SIDH_VERIFIED', 'max' => 30],
            'state_registration_number' => ['max' => 30],
        ]);
        $status = $body['portal_status'];
        $returnStageValue = $body['portal_return_stage'] ?? null;
        if ($returnStageValue !== null && !in_array($returnStageValue, ['DET', 'SIDH'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Returned records must say whether DET or SIDH sent them back.', 422,
                ['fields' => ['portal_return_stage' => 'Choose DET or SIDH.']]);
        }
        if ($status === 'SENT_BACK' && $returnStageValue === null) {
            ApiResponse::error('RETURN_STAGE_REQUIRED', 'Choose whether DET or SIDH sent the record back.', 422,
                ['fields' => ['portal_return_stage' => 'Choose DET or SIDH.']]);
        }
        $returnStage = $status === 'SENT_BACK' ? $returnStageValue : null;
        $reference = trim($body['portal_reference']);
        $prn = $status === 'SIDH_VERIFIED' ? trim($body['prn']) : null;
        // The state portal issues the State Registration Number when the admission is uploaded (DET_UPLOADED).
        $srnValue = $body['state_registration_number'] ?? null;
        $srn = is_string($srnValue) && trim($srnValue) !== '' ? strtoupper(trim($srnValue)) : null;
        if ($srn !== null && preg_match('/^[A-Z0-9]{1,30}$/D', $srn) !== 1) {
            ApiResponse::error('VALIDATION_FAILED', 'State Registration Number uses only letters and digits, up to 30 characters.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT a.admission_status, a.portal_status, a.verification_status, a.prn, a.state_registration_number, a.admission_source, a.admission_undertaking, a.anti_ragging_undertaking, a.declaration_accepted, st.email,
                    st.uid_last4, st.aadhaar_not_available, st.nationality, st.state_reservation_category, st.economically_weaker_section, st.bihar_domicile,
                    st.perm_address_line, st.perm_village_city, st.perm_post_office, st.perm_police_station, st.perm_district, st.perm_state, st.perm_pin_code,
                    st.has_disability, st.pwd_category, st.pwd_percentage, st.udid_number,
                    a.bc_ebc_certificate_number, a.bc_ebc_certificate_issue_date, a.caste_certificate_authority,
                    a.ews_certificate_number, a.ews_certificate_issue_date, a.ews_certificate_authority,
                    a.residential_certificate_number, a.residential_certificate_issue_date, a.residential_certificate_authority,
                    a.other_quota, a.other_quota_detail, a.previous_iti_training, a.previous_iti_name, a.previous_iti_trade, a.previous_iti_session,
                    a.previous_iti_enrolment_number, a.iticat_roll_number, a.allotment_letter_number, a.allotment_round,
                    (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                    (SELECT q.result_type FROM student_qualifications q WHERE q.id = a.eligibility_qualification_id) AS eligibility_result_type
                FROM admissions a JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ? FOR UPDATE');
            $lock->execute([$instituteId, $admissionId]);
            $admission = $lock->fetch();
            if (!$admission) {
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            $decision = AdmissionPortalPolicy::decide($admission, [
                'portal_status' => $status,
                'prn' => $prn,
                'state_registration_number' => $srn,
                'return_stage' => $returnStage,
            ]);
            if (!$decision['ok']) {
                $pdo->rollBack();
                ApiResponse::error($decision['code'], $decision['message'], $decision['status'],
                    $decision['fields'] === [] ? [] : ['fields' => $decision['fields']]);
            }
            // The application cannot be edited after the DET / SIDH upload, so every awaited detail is completed first.
            if (in_array($status, AdmissionPortalPolicy::REQUIRES_UNDERTAKINGS, true)) {
                $pending = self::pendingDetailLabels($admission);
                if ($pending !== []) {
                    $pdo->rollBack();
                    $text = 'Complete these details (edit the application) before the DET / SIDH upload: ' . implode(', ', $pending) . '.';
                    ApiResponse::error('DETAILS_PENDING', $text, 422, ['fields' => ['portal_status' => $text]]);
                }
            }
            $verification = $decision['verification_status'];
            $prn = $decision['prn'];
            $srn = $decision['state_registration_number'];
            $returnStage = $decision['return_stage'];
            if ($status === 'SIDH_VERIFIED') {
                // The official PRN is the only event that confirms a provisional enrollment. Lock the row
                // so a concurrent withdrawal cannot leave an ended enrollment claiming to be confirmed.
                $enrollment = $pdo->prepare(
                    'SELECT id, status FROM enrollments WHERE institute_id = ? AND admission_id = ? FOR UPDATE'
                );
                $enrollment->execute([$instituteId, $admissionId]);
                $currentEnrollment = $enrollment->fetch();
                if ($currentEnrollment && $currentEnrollment['status'] === 'PROVISIONAL') {
                    $confirm = $pdo->prepare(
                        "UPDATE enrollments SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), confirmed_by = ?
                         WHERE institute_id = ? AND admission_id = ? AND status = 'PROVISIONAL'"
                    );
                    $confirm->execute([(int) $session['user_id'], $instituteId, $admissionId]);
                }
            }
            $save = $pdo->prepare(
                'UPDATE admissions SET portal_status = ?, portal_reference = ?, portal_updated_at = UTC_TIMESTAMP(),
                        portal_updated_by = ?, portal_return_stage = ?, verification_status = ?, prn = ?, state_registration_number = ?
                 WHERE institute_id = ? AND id = ?'
            );
            $save->execute([$status, $reference, $session['user_id'], $returnStage, $verification, $prn, $srn, $instituteId, $admissionId]);
            $history = $pdo->prepare(
                "INSERT INTO admission_portal_history
                 (institute_id, admission_id, event_type, portal_status, return_stage, portal_reference, prn, recorded_by)
                 VALUES (?, ?, 'OBSERVED', ?, ?, ?, ?, ?)"
            );
            $history->execute([$instituteId, $admissionId, $status, $returnStage, $reference, $prn, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_PORTAL_' . $status, 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException && (string) $error->getCode() === '23000' && str_contains($error->getMessage(), 'uq_admission_srn')) {
                ApiResponse::error('SRN_IN_USE', 'This State Registration Number is already recorded on another admission.', 409);
            }
            if ($error instanceof PDOException && (string) $error->getCode() === '23000') {
                ApiResponse::error('PRN_CONFLICT', 'This PRN is already recorded on an admission.', 409);
            }
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'portal_status' => $status, 'portal_return_stage' => $returnStage, 'prn' => $prn]);
    }

    public function admissionDecision(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $body = $this->validatedBody();
        $decision = $body['decision'] ?? '';
        $noteValue = $body['decision_note'] ?? null;
        if (!is_string($decision) || ($noteValue !== null && !is_string($noteValue))) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission decision details are invalid.', 422);
        }
        $note = $noteValue === null ? null : trim($noteValue);
        $noteLength = $note === null ? null : Text::length($note);
        if (!in_array($decision, ['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED'], true)
            || ($note !== null && ($noteLength === false || $noteLength > 500))
            || ($decision !== 'APPROVED' && ($note === null || $note === ''))) {
            ApiResponse::error('VALIDATION_FAILED', 'Give the reason for a correction, rejection, withdrawal or cancellation.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        $feeAccount = null;
        try {
            $query = $pdo->prepare(
                "SELECT a.admission_status, a.verification_status, a.student_id, a.batch_id, a.admitted_on, a.iticat_roll_number,
                        a.portal_status, a.prn, a.admission_undertaking, a.anti_ragging_undertaking, a.admission_source, a.declaration_accepted, a.medical_fitness_certified, s.date_of_birth, s.state_reservation_category,
                        s.highest_qualification, q.qualification_level, q.subject_basis, q.result_type, q.mathematics_passed, q.science_passed
                 FROM admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id
                 LEFT JOIN student_qualifications q ON q.id = a.eligibility_qualification_id AND q.institute_id = a.institute_id
                 WHERE a.id = ? AND a.institute_id = ? FOR UPDATE"
            );
            $query->execute([$admissionId, $instituteId]);
            $admission = $query->fetch();
            if (!$admission) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            $canDecideFromCurrent = $admission['admission_status'] === 'PENDING'
                || ($admission['admission_status'] === 'CORRECTION_REQUIRED'
                    && (in_array($decision, ['WITHDRAWN','CANCELLED'], true)
                        || ($decision === 'APPROVED' && $admission['portal_status'] === 'SIDH_VERIFIED')));
            if (!$canDecideFromCurrent) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_ADMISSION_TRANSITION', 'This admission cannot receive the requested decision from its current status.', 409);
            }
            if ($decision === 'CORRECTION_REQUIRED'
                && (!empty($admission['prn']) || in_array($admission['portal_status'], ['DET_UPLOADED', 'SIDH_VERIFIED'], true))) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_ADMISSION_LOCKED', 'Resolve corrections in Bihar DET or SIDH before editing the local admission.', 409);
            }
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            if ($decision === 'APPROVED') {
                // Approval checks the admission's legal eligibility (date, age, trade qualification, result,
                // seat and equivalence verification) only. Optional details, certificates, undertakings and the
                // declaration may still be awaited and can be completed until DET upload.
                $batchId = (int) $admission['batch_id'];
                $batch = $this->lockAdmissionBatch($instituteId, $batchId);
                $this->requireAdmissionDate($batch, $admission['admitted_on'], $today);
                $this->requireSessionEligibility((int) $batch['dgt_session'], $batch['dgt_session_code'], $admission['date_of_birth'], $batch['training_start_date'], $batch['dgt_session_code']);
                $this->requireTradeEntry($batch, $admission, $admission['qualification_level'] === null ? null : $admission);
                // "Appearing": the trade needs the examination passed, so its result comes first.
                if ($admission['result_type'] === 'APPEARING') {
                    $pdo->rollBack();
                    ApiResponse::error('RESULT_AWAITED', 'The result of the qualification used for trade eligibility is awaited. Record the result (edit the application) before approving it.', 422);
                }
                // Re-check the counselling roll inside the approval lock; the generated active-roll key
                // also guards concurrent insert/update paths at the database level.
                $this->requireFreeIticatRoll($instituteId, $admission['iticat_roll_number'], $admissionId);
                // The batch lock ensures concurrent approvals share the same seat limit.
                $this->requireVacantSeat($instituteId, $batchId, $batch);
                // A same-sector vocational subject or an equivalent qualification is accepted only after the Principal
                // has checked it against the original certificate (and, for equivalence, the official order).
                $verifyEligibility = self::eligibilityNeedsVerification($admission, (string) $batch['entry_subject_rule']);
                if ($verifyEligibility && ($body['eligibility_verified'] ?? null) !== true) {
                    $pdo->rollBack();
                    ApiResponse::error('ELIGIBILITY_VERIFICATION_REQUIRED', 'Confirm that the vocational subject or equivalent qualification was checked against the original certificate.', 422,
                        ['fields' => ['eligibility_verified' => 'Confirm the certificate check before approving.']]);
                }
                $update = $pdo->prepare(
                    "UPDATE admissions SET admission_status = 'APPROVED', decision_on = ?, decision_note = ?,
                        eligibility_verified_by = ?, eligibility_verified_on = ? WHERE id = ? AND institute_id = ?"
                );
                $update->execute([$today, $note, $verifyEligibility ? $session['user_id'] : null, $verifyEligibility ? $today : null, $admissionId, $instituteId]);
                $enrollment = $pdo->prepare(
                    "INSERT INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, created_by)
                     VALUES (?, ?, ?, 'PROVISIONAL', UTC_TIMESTAMP(), ?)"
                );
                $enrollment->execute([$instituteId, $admissionId, $admission['student_id'], $session['user_id']]);
                $enrollmentId = (int) $pdo->lastInsertId();
                // Fees step: open the trainee's fee account from the trade's active fee structure.
                // Without an active structure the account can still be opened later from Fees.
                $structureId = FeeApi::structureForEnrollment($pdo, $instituteId, $enrollmentId);
                $feeAccount = $structureId === null
                    ? ['status' => 'PENDING_STRUCTURE', 'enrollment_id' => $enrollmentId,
                       'message' => 'Fee account pending: no activated fee structure of this trade was in force on the admission date. Add one effective on or before that date in Fees, then open the account.']
                    : ['status' => 'OPENED', 'enrollment_id' => $enrollmentId,
                       'id' => FeeApi::postFeeAccount($pdo, $instituteId, $enrollmentId, $structureId, (int) $session['user_id'])];
                if ($structureId === null) {
                    $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_ACCOUNT_PENDING_STRUCTURE', 'SUCCESS');
                }
            } else {
                $verificationStatus = $decision === 'REJECTED' ? 'INELIGIBLE' : $admission['verification_status'];
                $update = $pdo->prepare(
                    'UPDATE admissions SET admission_status = ?, verification_status = ?, decision_on = ?, decision_note = ?
                     WHERE id = ? AND institute_id = ?'
                );
                $update->execute([$decision, $verificationStatus, $today, $note, $admissionId, $instituteId]);
            }
            $history = $pdo->prepare(
                'INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $history->execute([$admissionId, $admission['admission_status'], $decision, $note, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_' . $decision, 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                if (str_contains($error->getMessage(), 'uq_admission_active_iticat_roll')) {
                    $text = 'This ITICAT roll number is already on another admission of this institute.';
                    ApiResponse::error('ITICAT_ROLL_IN_USE', $text, 409, ['fields' => ['iticat_roll_number' => $text]]);
                }
                if ($decision === 'APPROVED') {
                    ApiResponse::error('ENROLLMENT_EXISTS', 'This student already has an active enrollment or the admission has already been enrolled.', 409);
                }
                ApiResponse::error('ADMISSION_CONFLICT', 'The admission review conflicts with existing data.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $message = match ($feeAccount['status'] ?? null) {
            'OPENED' => "Admission approved. Provisional enrollment #{$feeAccount['enrollment_id']} created and fee account #{$feeAccount['id']} opened. SIDH verification and PRN are still required to confirm enrollment.",
            'PENDING_STRUCTURE' => "Admission approved. Provisional enrollment #{$feeAccount['enrollment_id']} created. Fee account pending: fee structure required for this trade. SIDH verification and PRN are still required.",
            default => null,
        };
        ApiResponse::json(['ok' => true, 'admission_status' => $decision]
            + ($feeAccount === null ? [] : ['fee_account' => $feeAccount, 'message' => $message]));
    }

    public function resubmitAdmission(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $body = $this->validatedBody();
        $admission = $this->validateAdmissionPayload($body);
        $noteValue = $body['resubmission_note'] ?? null;
        if ($noteValue !== null && !is_string($noteValue)) {
            ApiResponse::error('VALIDATION_FAILED', 'Resubmission note must be text.', 422);
        }
        $note = $noteValue === null ? null : trim($noteValue);
        $noteLength = $note === null ? 0 : Text::length($note);
        if ($noteLength === false || $noteLength > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Resubmission note is too long.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                'SELECT a.admission_status, a.application_number, a.student_id, a.batch_id, a.admitted_on, a.portal_status, a.prn, g.is_dst_affiliated,
                        a.eligibility_qualification_id, a.eligibility_verified_by, a.eligibility_verified_on,
                        a.declaration_accepted, a.declared_by, a.declared_by_name, a.declared_place, a.declared_on,
                        (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                        acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.admission_start_date, ai.admission_end_date, ai.training_start_date,
                        t.trade_name, t.entry_qualification, t.entry_subjects, t.minimum_age_years, t.maximum_age_years, t.entry_qualification_level, t.entry_subject_rule
                 FROM admissions a
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 WHERE a.id = ? AND a.institute_id = ? FOR UPDATE'
            );
            $query->execute([$admissionId, $instituteId]);
            $current = $query->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            // An approved admission stays editable until the DET upload starts the official record. Before that
            // (NOT_TRACKED) missing / corrected details can be completed; an official SENT_BACK reopens the local
            // correction path until the corrected record is uploaded again. After DET / SIDH verification only the
            // official process applies.
            $isApprovedEdit = $current['admission_status'] === 'APPROVED';
            if (!$isApprovedEdit && !in_array($current['admission_status'], ['PENDING', 'CORRECTION_REQUIRED'], true)) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_ADMISSION_TRANSITION', 'Only a pending, returned or approved-before-DET-upload admission can be edited.', 409);
            }
            if (in_array($current['enrollment_status'], self::ENDED_WITHOUT_COMPLETION, true)) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_ENDED', 'The enrollment of this admission is withdrawn or cancelled; its admission can no longer be edited.', 409);
            }
            if ($current['prn'] !== null
                || !in_array($current['portal_status'], ['NOT_TRACKED', 'SENT_BACK'], true)) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_ADMISSION_LOCKED', 'This admission is locked after the DET upload. Resolve corrections through Bihar DET or SIDH; only an official SENT_BACK reopens local editing.', 409);
            }
            if ((int) $current['batch_id'] !== $admission['batch_id']) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_BATCH_IMMUTABLE', 'The original admission batch cannot be changed.', 409);
            }
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $this->requireAdmissionDate($current, $admission['admitted_on'], $today);
            $this->requireSessionEligibility((int) $current['dgt_session'], $admission['dgt_session_code'], $admission['student']['date_of_birth'], $current['training_start_date'], $current['dgt_session_code']);
            $eligibilityNow = $this->eligibilityRecord($admission);
            $this->requireTradeEntry($current, $admission['student'], $eligibilityNow, true, $admission['subject_marks_missing']);
            if ($isApprovedEdit && $eligibilityNow['result_type'] === 'APPEARING') {
                $pdo->rollBack();
                ApiResponse::error('RESULT_AWAITED', 'The result of the eligibility qualification is awaited. Record the passed result before saving an approved admission.', 422,
                    ['fields' => ['qualifications' => 'Record the passed result of the eligibility qualification.']]);
            }
            if ((int) $current['is_dst_affiliated'] !== (int) $admission['is_dual_mode']) {
                $pdo->rollBack();
                ApiResponse::error('DUAL_MODE_MISMATCH', 'Dual Mode must match the ITSU DST affiliation.', 422);
            }
            if ($isApprovedEdit) {
                $this->requireSameFeeStructure($instituteId, $admissionId, $current['admitted_on'], $admission['admitted_on']);
            }
            // Approval requires the Principal's certificate check for an equivalent qualification, an Other
            // qualification or a same-sector vocational subject (admissionDecision). That check belongs to the
            // eligibility basis that was verified: an approved edit which changes those facts needs the Principal
            // to confirm them again, and a basis that no longer needs a check loses the old verification.
            $eligibilityVerifiedBy = null;
            $eligibilityVerifiedOn = null;
            if ($isApprovedEdit) {
                $needsVerification = self::eligibilityNeedsVerification($eligibilityNow, (string) $current['entry_subject_rule']);
                if ($needsVerification) {
                    $previousLookup = $pdo->prepare(
                        'SELECT qualification_level, qualification_name, subject_basis, equivalence_basis, vocational_subject,
                                vocational_sector, board_university, institution_name, passing_year, roll_code, roll_number, certificate_number
                         FROM student_qualifications WHERE id = ? AND institute_id = ? AND student_id = ?'
                    );
                    $previousLookup->execute([(int) $current['eligibility_qualification_id'], $instituteId, (int) $current['student_id']]);
                    $previousEligibility = $previousLookup->fetch();
                    $verifiedBasisUnchanged = is_array($previousEligibility)
                        && $current['eligibility_verified_by'] !== null && $current['eligibility_verified_on'] !== null
                        && self::eligibilityVerificationSignature($previousEligibility) === self::eligibilityVerificationSignature($eligibilityNow);
                    if ($verifiedBasisUnchanged) {
                        $eligibilityVerifiedBy = (int) $current['eligibility_verified_by'];
                        $eligibilityVerifiedOn = $current['eligibility_verified_on'];
                    } else {
                        if (!$this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, 'admission.review')) {
                            $pdo->rollBack();
                            ApiResponse::error('ELIGIBILITY_VERIFICATION_REQUIRED',
                                'Only the Principal can confirm a changed vocational, equivalent or Other qualification against the original certificate.', 403,
                                ['fields' => ['eligibility_verified' => 'The Principal must confirm this eligibility change.']]);
                        }
                        if (($body['eligibility_verified'] ?? null) !== true) {
                            $pdo->rollBack();
                            ApiResponse::error('ELIGIBILITY_VERIFICATION_REQUIRED',
                                'Confirm that the vocational subject or equivalent qualification was checked against the original certificate before saving this eligibility change.', 422,
                                ['fields' => ['eligibility_verified' => 'Confirm the certificate check before saving.']]);
                        }
                        $eligibilityVerifiedBy = (int) $session['user_id'];
                        $eligibilityVerifiedOn = $today;
                    }
                }
            }

            $student = $admission['student'];
            $storedStudent = $pdo->prepare('SELECT * FROM students WHERE id = ? AND institute_id = ? FOR UPDATE');
            $storedStudent->execute([$current['student_id'], $instituteId]);
            $storedRow = $storedStudent->fetch();
            // A trainee recorded before the later admission-form fields gets the columns that are still NULL
            // filled in; that is not a profile change. A non-NULL column stays part of the profile comparison
            // even when another column of the same group is still NULL, so the shared-trainee lock cannot be
            // bypassed by filling a group through an empty trigger column.
            $stateFillKeys = self::legacyFillFields($storedRow, $student);
            $stateFill = array_intersect_key($student, array_flip($stateFillKeys));
            $this->requireAadhaarOnRecord($student, $storedRow);
            $this->requireFreeIticatRoll($instituteId, $admission['admission_extra']['iticat_roll_number'], $admissionId);
            $hasProfileChanges = !$this->traineeDetailsMatch(array_diff_key($student, $stateFill), $storedRow)
                || !$this->qualificationsMatch($admission['qualifications'], $this->storedQualifications($instituteId, (int) $current['student_id']));
            if ($hasProfileChanges) {
                $otherAdmission = $pdo->prepare(
                    'SELECT 1 FROM admissions WHERE institute_id = ? AND student_id = ? AND id <> ? LIMIT 1'
                );
                $otherAdmission->execute([$instituteId, $current['student_id'], $admissionId]);
                if ($otherAdmission->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('SHARED_TRAINEE_PROFILE_LOCKED', 'This trainee profile is linked to another admission. Keep its saved details and resolve profile discrepancies through the official process.', 409);
                }
            }
            // With other profile changes the full update below writes them together (the database check compares them).
            if ($stateFill !== [] && !$hasProfileChanges) $this->updateStudent($instituteId, (int) $current['student_id'], $stateFill);
            if ($hasProfileChanges) {
                // Quota fields belong in admissions table, not students table.
                $studentForUpdate = $student;
                unset($studentForUpdate['non_domicile_quota_flag'], $studentForUpdate['quota_type_applied']);
                $this->updateStudent($instituteId, (int) $current['student_id'], $studentForUpdate);
                // The admission's eligibility link is released first so a level removed in the correction can go.
                $pdo->prepare('UPDATE admissions SET eligibility_qualification_id = NULL WHERE id = ? AND institute_id = ?')
                    ->execute([$admissionId, $instituteId]);
            }
            $qualificationIds = $this->saveQualifications($instituteId, (int) $current['student_id'], $admission['qualifications'], (int) $session['user_id'], $admissionId);

            // An approved admission keeps its decision, provisional enrollment and fee account when its details
            // are completed before DET upload. Pending / returned applications go back to Principal review.
            $statusSet = $isApprovedEdit
                ? "admission_status = 'APPROVED'"
                : "admission_status = 'PENDING', verification_status = 'PENDING', decision_on = NULL, decision_note = NULL";
            $verificationSet = $isApprovedEdit ? ', eligibility_verified_by = ?, eligibility_verified_on = ?' : '';
            $updateAdmission = $pdo->prepare(
                "UPDATE admissions SET admitted_on = ?,
                        trainee_type = ?, is_dual_mode = ?, eligibility_qualification_id = ?,
                        admission_undertaking = ?, declaration_accepted = ?, declared_by = ?, declared_by_name = ?, declared_on = ?,
                        application_number = COALESCE(application_number, ?),
                        quota_type_applied = ?, non_domicile_quota_flag = ?,
                        " . implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($admission['admission_extra']))) . ",
                        {$statusSet}{$verificationSet}
                 WHERE id = ? AND institute_id = ?"
            );
            $updateAdmission->execute([
                $admission['admitted_on'],
                $admission['trainee_type'], (int) $admission['is_dual_mode'], $qualificationIds[$admission['eligibility_qualification']], (int) $admission['admission_undertaking'],
                (int) $admission['declaration']['accepted'], $admission['declaration']['declared_by'], $admission['declaration']['declared_by_name'],
                $this->declarationDate($current, $admission, $today),
                // Only an older application without a number gets one; the institute lock is not needed otherwise.
                $current['application_number'] ?? $this->nextApplicationNumber($instituteId, (int) $current['dgt_session']),
                $student['quota_type_applied'] ?? null, (int) ($student['non_domicile_quota_flag'] ?? false),
                ...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($admission['admission_extra'])),
                ...($isApprovedEdit ? [$eligibilityVerifiedBy, $eligibilityVerifiedOn] : []),
                $admissionId, $instituteId,
            ]);
            if ($isApprovedEdit) {
                $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_UPDATED_AFTER_APPROVAL', 'SUCCESS');
            } else {
                $history = $pdo->prepare(
                    "INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                     VALUES (?, ?, 'PENDING', ?, ?)"
                );
                $history->execute([$admissionId, $current['admission_status'], $note, $session['user_id']]);
                $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_RESUBMITTED', 'SUCCESS');
            }
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                $this->duplicateError($error);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        ApiResponse::json(['ok' => true, 'admission_status' => $isApprovedEdit ? 'APPROVED' : 'PENDING']);
    }

    /** The declaration keeps its date while the answer, declarant and place stay the same. */
    private function declarationDate(array $current, array $admission, string $today): ?string
    {
        if (!$admission['declaration']['accepted']) return null;
        $same = (int) $current['declaration_accepted'] === 1
            && $current['declared_by'] === $admission['declaration']['declared_by']
            && $current['declared_by_name'] === $admission['declaration']['declared_by_name']
            && $current['declared_place'] === $admission['admission_extra']['declared_place'];
        return $same && $current['declared_on'] !== null ? $current['declared_on'] : $today;
    }

    /**
     * The fee account was posted from the structure in force on the admission date. A date under another structure is
     * refused, naming both, so posted (perhaps paid) charges are neither rewritten nor silently left wrong.
     */
    private function requireSameFeeStructure(int $instituteId, int $admissionId, string $currentDate, string $newDate): void
    {
        if ($currentDate === $newDate) return;
        $query = $this->db->prepare(
            'SELECT f.enrollment_id, f.fee_structure_id FROM student_fee_accounts f
             JOIN enrollments e ON e.id = f.enrollment_id AND e.institute_id = f.institute_id
             WHERE f.institute_id = ? AND e.admission_id = ? FOR UPDATE'
        );
        $query->execute([$instituteId, $admissionId]);
        $account = $query->fetch();
        if (!$account) return;
        $applicable = FeeApi::structureForEnrollment($this->db, $instituteId, (int) $account['enrollment_id'], $newDate);
        if ($applicable === (int) $account['fee_structure_id']) return;
        $describe = function (int $structureId) use ($instituteId): string {
            $structure = $this->db->prepare(
                'SELECT s.structure_code, COALESCE(SUM(i.amount), 0) AS total FROM fee_structures s
                 LEFT JOIN fee_structure_items i ON i.fee_structure_id = s.id AND i.institute_id = s.institute_id
                 WHERE s.id = ? AND s.institute_id = ? GROUP BY s.id, s.structure_code'
            );
            $structure->execute([$structureId, $instituteId]);
            $row = $structure->fetch();
            return "{$row['structure_code']} (Rs. {$row['total']})";
        };
        $text = 'Admission date cannot be changed to ' . self::displayDate($newDate) . ': the fee account uses structure '
            . $describe((int) $account['fee_structure_id']) . ', but on that date '
            . ($applicable === null ? 'no fee structure was in force.' : 'structure ' . $describe($applicable) . ' applies.');
        $this->db->rollBack();
        ApiResponse::error('ADMISSION_DATE_FEE_STRUCTURE_MISMATCH', $text, 409, ['fields' => ['admitted_on' => $text]]);
    }

    public function admissionReviewHistory(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $pdo = $this->db;
        $exists = $pdo->prepare('SELECT id FROM admissions WHERE id = ? AND institute_id = ?');
        $exists->execute([$admissionId, $instituteId]);
        if (!$exists->fetchColumn()) {
            ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
        }
        $stmt = $pdo->prepare(
            'SELECT h.id, h.from_status, h.to_status, h.decision_note, h.occurred_at,
                    u.username AS actor_name
             FROM admission_review_history h
             JOIN admissions a ON a.id = h.admission_id
             JOIN users u ON u.id = h.actor_user_id
             WHERE h.admission_id = ? AND a.institute_id = ?
             ORDER BY h.occurred_at, h.id'
        );
        $stmt->execute([$admissionId, $instituteId]);
        $portal = $pdo->prepare(
            'SELECT h.id, h.event_type, h.portal_status, h.return_stage, h.portal_reference, h.prn,
                    h.recorded_at, COALESCE(u.username, \'System sync\') AS actor_name
             FROM admission_portal_history h
             JOIN admissions a ON a.id = h.admission_id AND a.institute_id = h.institute_id
             LEFT JOIN users u ON u.id = h.recorded_by
             WHERE h.admission_id = ? AND h.institute_id = ?
             ORDER BY h.recorded_at, h.id'
        );
        $portal->execute([$admissionId, $instituteId]);
        ApiResponse::json(['data' => [
            'review_history' => $stmt->fetchAll(),
            'portal_history' => $portal->fetchAll(),
        ]]);
    }

    public function batchCourseYears(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT cy.id, cy.batch_id, b.batch_code, cy.course_year, cy.academic_intake_id,
                    calendar_session.session_year AS training_session_year,
                    calendar_session.session_code AS training_session_code,
                    calendar.training_pattern AS calendar_training_pattern,
                    t.trade_name, t.duration_months, u.unit_number, s.shift_name,
                    acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern,
                    CASE ai.training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
                    cy.planning_status,
                    cy.training_start_date, cy.expected_end_date
             FROM batch_course_years cy
             LEFT JOIN academic_intakes calendar ON calendar.id=cy.academic_intake_id
             LEFT JOIN academic_sessions calendar_session ON calendar_session.id=calendar.academic_session_id
             JOIN batches b ON b.id = cy.batch_id AND b.institute_id = cy.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             WHERE cy.institute_id = ? ORDER BY b.batch_code, cy.course_year"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function updateBatchCourseYearDates(array $session, int $instituteId, int $courseYearId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'batch.manage');
        $body = $this->validatedBody();
        $start = $body['training_start_date'] ?? null;
        $end = $body['expected_end_date'] ?? null;
        $status = $body['planning_status'] ?? null;
        $reason = trim((string) ($body['change_reason'] ?? ''));
        if (($start !== null && !DateValue::isValid($start)) || ($end !== null && !DateValue::isValid($end))
            || (($start === null) !== ($end === null)) || ($start !== null && $end < $start)
            || ($status !== null && !in_array($status, ['PLANNED','CONFIRMED','COMPLETED'], true))
            || $reason === '' || strlen($reason) > 255) {
            ApiResponse::error('VALIDATION_FAILED', 'New training dates and a change reason are required.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $findBatch = $pdo->prepare('SELECT batch_id FROM batch_course_years WHERE id=? AND institute_id=?');
            $findBatch->execute([$courseYearId,$instituteId]);
            $batchId = $findBatch->fetchColumn();
            if ($batchId !== false) {
                $lock = $pdo->prepare('SELECT id FROM batches WHERE id=? AND institute_id=? FOR UPDATE');
                $lock->execute([$batchId,$instituteId]);
            }
            $query = $pdo->prepare(
                'SELECT id, institute_id, batch_id, course_year, academic_intake_id, training_start_date, expected_end_date, planning_status
                 FROM batch_course_years WHERE id = ? AND institute_id = ? FOR UPDATE'
            );
            $query->execute([$courseYearId, $instituteId]);
            $current = $query->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_NOT_FOUND', 'Course Year was not found in this institute.', 404);
            }
            $newStatus = $status ?? $current['planning_status'];
            if (array_key_exists('academic_intake_id', $body)
                && (string)$body['academic_intake_id'] !== (string)$current['academic_intake_id']) {
                throw new CourseYearPlanException('COURSE_YEAR_INTAKE_MISMATCH', 'The training calendar is assigned from the original batch and course year; it cannot be replaced in the dates form.');
            }
            $after = array_replace($current, ['training_start_date'=>$start,'expected_end_date'=>$end,'planning_status'=>$newStatus]);
            CourseYearIntake::validateBatch($pdo, $instituteId, (int)$current['batch_id'], $after);
            if ($start === null && $newStatus !== 'PLANNED') {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_DATES_REQUIRED', 'Confirmed and completed Course Years need training dates.', 422);
            }
            if ($start === $current['training_start_date'] && $end === $current['expected_end_date']
                && $newStatus === $current['planning_status']) {
                $pdo->commit();
                ApiResponse::json(['ok' => true, 'no_change' => true]);
            }
            $datesChanged = $start !== $current['training_start_date'] || $end !== $current['expected_end_date'];
            if ($datesChanged) {
                // Lock enrollments, as exam recording and certificate issue do, before validating history.
                $enrollments = $pdo->prepare('SELECT e.id FROM enrollments e JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND e.institute_id=? FOR UPDATE');
                $enrollments->execute([$current['batch_id'],$instituteId]);
                $enrollments->fetchAll();
                $issued = $pdo->prepare("SELECT c.id FROM student_certificates c JOIN enrollments e ON e.id=c.enrollment_id AND e.institute_id=c.institute_id JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND c.institute_id=? AND c.issue_status='ISSUED' LIMIT 1 FOR UPDATE");
                $issued->execute([$current['batch_id'],$instituteId]);
                if ($issued->fetchColumn()) ApiResponse::error('COURSE_YEAR_FINALIZED','Training dates are locked after certificate issue.',409);
                $exams = $pdo->prepare('SELECT x.exam_date FROM student_exam_attempts x JOIN enrollments e ON e.id=x.enrollment_id AND e.institute_id=x.institute_id JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND x.institute_id=? AND x.course_year=? FOR UPDATE');
                $exams->execute([$current['batch_id'],$instituteId,$current['course_year']]);
                foreach ($exams->fetchAll(PDO::FETCH_COLUMN) as $examDate) {
                    if ($end === null || $examDate <= $end) ApiResponse::error('COURSE_YEAR_EXAM_CONFLICT','Training must end before every recorded exam.',409);
                }
            }
            CourseYearIntake::recordHistory($pdo, $current, $after, 'MANUAL', $reason, (int)$session['user_id']);
            $update = $pdo->prepare(
                'UPDATE batch_course_years SET training_start_date = ?, expected_end_date = ?, planning_status = ?
                 WHERE id = ? AND institute_id = ?'
            );
            $update->execute([$start, $end, $newStatus, $courseYearId, $instituteId]);
            $this->requireFreeItsu($instituteId, (int)$current['batch_id']);
            $pdo->commit();
        } catch (CourseYearPlanException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), 422);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true]);
    }

    public function batchCourseYearDateHistory(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            'SELECT h.id, b.batch_code, cy.course_year, h.previous_training_start_date,
                    h.previous_expected_end_date, h.new_training_start_date, h.new_expected_end_date,
                    h.previous_planning_status, h.new_planning_status,
                    h.previous_academic_intake_id, h.new_academic_intake_id, h.change_source,
                    CONCAT(previous_session.session_year, CHAR(32), previous_intake.training_pattern) AS previous_training_calendar,
                    CONCAT(new_session.session_year, CHAR(32), new_intake.training_pattern) AS new_training_calendar,
                    h.change_reason, COALESCE(u.username, \'Trusted operator\') AS changed_by, h.changed_at
             FROM batch_course_year_date_history h
             JOIN batch_course_years cy ON cy.id = h.batch_course_year_id AND cy.institute_id = h.institute_id
             JOIN batches b ON b.id = cy.batch_id AND b.institute_id = cy.institute_id
             LEFT JOIN users u ON u.id = h.changed_by
             LEFT JOIN academic_intakes previous_intake ON previous_intake.id=h.previous_academic_intake_id
             LEFT JOIN academic_sessions previous_session ON previous_session.id=previous_intake.academic_session_id
             LEFT JOIN academic_intakes new_intake ON new_intake.id=h.new_academic_intake_id
             LEFT JOIN academic_sessions new_session ON new_session.id=new_intake.academic_session_id
             WHERE h.institute_id = ? ORDER BY h.changed_at DESC, h.id DESC'
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    /** Adds the trainee's email when the application was saved without it (needed before the DET / SIDH upload). */
    public function recordAdmissionEmail(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $value = $this->validatedBody()['email'] ?? null;
        $email = is_string($value) ? strtolower(trim($value)) : '';
        $length = Text::length($email);
        if ($email === '' || $length === false || $length > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter a valid email address.', 422, ['fields' => ['email' => 'Enter a valid email address.']]);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $row = $pdo->prepare('SELECT a.student_id, a.admission_status, st.email FROM admissions a
                JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ? FOR UPDATE');
            $row->execute([$instituteId, $admissionId]);
            $admission = $row->fetch();
            if (!$admission) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            if ($admission['email'] !== null || !in_array($admission['admission_status'], ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'], true)) {
                $pdo->rollBack();
                ApiResponse::error('EMAIL_ALREADY_RECORDED', 'An email is already recorded, or this admission has ended. Change a recorded email through Edit application.', 409);
            }
            $pdo->prepare('UPDATE students SET email = ? WHERE id = ? AND institute_id = ?')->execute([$email, $admission['student_id'], $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_EMAIL_RECORDED', 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') $this->duplicateError($error);
            throw $error;
        }
        ApiResponse::json(['ok' => true]);
    }

    /** The full Aadhaar number: Principal only (admission review permission), and every view is audited. */
    public function admissionAadhaar(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $row = $this->db->prepare('SELECT st.uid_cipher FROM admissions a
            JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ?');
        $row->execute([$instituteId, $admissionId]);
        $stored = $row->fetchColumn();
        if ($stored === false) ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
        if ($stored === null) ApiResponse::error('AADHAAR_NOT_RECORDED', 'No Aadhaar number is recorded for this trainee.', 404);
        $this->audit((int) $session['user_id'], null, $instituteId, 'AADHAAR_VIEWED', 'SUCCESS');
        ApiResponse::json(['data' => ['uid_number' => AadhaarVault::reveal($stored)]]);
    }

    public function academicAdmissionRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/(email|aadhaar)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($m[3] === 'email' && $method === 'POST') $this->recordAdmissionEmail($session, (int) $m[1], (int) $m[2]);
            if ($m[3] === 'aadhaar' && $method === 'GET') $this->admissionAadhaar($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/academic-sessions$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->academicSessions($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-years$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->batchCourseYears($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-years/([1-9][0-9]*)/dates$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->updateBatchCourseYearDates($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-year-date-history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->batchCourseYearDateHistory($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/academic-intake-date-history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->academicIntakeDateHistory($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->enrollments($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/batches/([1-9][0-9]*)/status$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'POST') {
                $this->updateBatchStatus($session, (int) $m[1], (int) $m[2]);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/status$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->enrollmentStatus($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(academic-intakes|batches|admissions)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $instituteId = (int) $m[1];
            if ($m[2] === 'academic-intakes') {
                if ($method === 'GET') $this->academicIntakes($session, $instituteId);
            }
            if ($m[2] === 'batches') {
                if ($method === 'GET') $this->batches($session, $instituteId);
                if ($method === 'POST') $this->createBatch($session, $instituteId);
            }
            if ($m[2] === 'admissions') {
                if ($method === 'GET') $this->admissions($session, $instituteId);
                if ($method === 'POST') $this->createAdmission($session, $instituteId);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/decision$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->admissionDecision($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/portal-status$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'POST') $this->updateAdmissionPortalStatus($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/resubmit$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->resubmitAdmission($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->admissionDetail($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->admissionReviewHistory($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
