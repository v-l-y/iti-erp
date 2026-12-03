<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../Fees/FeeApi.php';
require_once __DIR__ . '/AdmissionFormDetails.php';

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
                    (SELECT COUNT(*) FROM admissions a WHERE a.institute_id = b.institute_id AND a.batch_id = b.id
                        AND a.admission_status IN ('PENDING', 'CORRECTION_REQUIRED')) AS pending_applications,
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
                         WHERE e.institute_id = ? AND a.batch_id = ? AND e.status = 'ACTIVE') AS active_enrollments"
                );
                $open->execute([$instituteId, $batchId, $instituteId, $batchId]);
                $counts = $open->fetch(PDO::FETCH_ASSOC);
                $pending = (int) $counts['pending_admissions'];
                $active = (int) $counts['active_enrollments'];
                if ($pending > 0 || $active > 0) {
                    $pdo->rollBack();
                    ApiResponse::error('BATCH_HAS_OPEN_TRAINEES', sprintf(
                        'Resolve the %d pending admission(s) and %d active enrollment(s) in this batch before marking it %s.',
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

    private function saveTraineeProfile(int $studentId, int $instituteId, array $student): void
    {
        $sets = implode(', ', array_map(static fn(string $field) => "$field = ?", self::PROFILE_FIELDS));
        $this->db->prepare("UPDATE students SET $sets WHERE id = ? AND institute_id = ?")->execute([
            ...array_map(static fn(string $field) => $student[$field], self::PROFILE_FIELDS), $studentId, $instituteId,
        ]);
    }

    private function approvedAdmissionCount(int $instituteId, int $batchId): int
    {
        $count = $this->db->prepare(
            "SELECT COUNT(*) FROM admissions WHERE institute_id = ? AND batch_id = ? AND admission_status = 'APPROVED'"
        );
        $count->execute([$instituteId, $batchId]);
        return (int) $count->fetchColumn();
    }

    private function traineeDetailsMatch(array $submitted, array $stored): bool
    {
        foreach ($submitted as $field => $value) {
            if (in_array($field, [...self::PROFILE_FIELDS, 'qualifying_examination', 'qualifying_subject_basis'], true)) continue;
            if (is_bool($value) ? (int) $value !== (int) $stored[$field]
                : (string) ($value ?? '') !== (string) ($stored[$field] ?? '')) {
                return false;
            }
        }
        return true;
    }

    // Admission lists carry only what the registers and pickers show; personal details (Aadhaar, date of birth,
    // parents, address, 10th certificate) come from the single-record detail below.
    private const ADMISSION_FROM = "FROM admissions a
             JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             LEFT JOIN users portal_user ON portal_user.id = a.portal_updated_by";

    public function admissions(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $this->respondList(
            "SELECT a.id, a.student_id, st.full_name, st.mobile_number,
                    a.batch_id, b.batch_code, acs.session_year AS academic_year,
                    a.state_registration_number, acs.session_code AS dgt_session_code, a.admitted_on, a.trainee_type, a.admission_status,
                    a.recorded_admission_reference, a.portal_status, a.portal_reference, a.portal_updated_at,
                    portal_user.username AS portal_updated_by,
                    a.verification_status, a.prn, a.decision_on, a.decision_note",
            self::ADMISSION_FROM, 'a.institute_id = ?', [$instituteId], 'a.created_at DESC, a.id DESC',
            ['st.full_name', 'st.mobile_number', 'a.state_registration_number', 'b.batch_code', 'a.prn', 'a.admission_status', 'a.portal_status', 'CAST(a.id AS CHAR)'],
            ['admission_status' => 'a.admission_status', 'portal_status' => 'a.portal_status'],
        );
    }

    public function admissionDetail(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $stmt = $this->db->prepare(
            "SELECT a.id, a.student_id, st.full_name, st.mobile_number, st.email,
                    st.uid_number, st.gender, st.date_of_birth, st.father_guardian_name, st.mother_name, st.category,
                    st.highest_qualification, st.has_disability, st.pwd_category, st.economically_weaker_section,
                    st.address_line, st.address_district, st.address_state, st.address_pin_code, st.tenth_board,
                    st.tenth_roll_number, st.tenth_passing_year, st.tenth_marks_percentage, st.tenth_science_mathematics, st.tenth_subject_basis,
                    a.active_admission_undertaking_received, a.form_details,
                    a.batch_id, b.batch_code, acs.session_year AS academic_year,
                    a.state_registration_number, acs.session_code AS dgt_session_code, a.admitted_on,
                    a.trainee_type, a.is_dual_mode, a.admission_status,
                    a.recorded_admission_reference, a.portal_status, a.portal_reference, a.portal_updated_at,
                    portal_user.username AS portal_updated_by,
                    a.verification_status, a.prn, a.decision_on, a.decision_note
             " . self::ADMISSION_FROM . "
             WHERE a.institute_id = ? AND a.id = ?"
        );
        $stmt->execute([$instituteId, $admissionId]);
        $row = $stmt->fetch();
        if (!$row) ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found.', 404);
        $row['form_details'] = $row['form_details'] ? json_decode($row['form_details'], true, 512, JSON_THROW_ON_ERROR) : null;
        ApiResponse::json(['data' => $row]);
    }

    public function enrollments(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $this->respondList(
            "SELECT e.id, e.admission_id, e.student_id, st.full_name, st.mobile_number,
                    e.status, e.enrolled_at, e.ended_at, e.ended_reason,
                    ended_user.username AS ended_by,
                    a.state_registration_number, a.prn, a.portal_status,
                    b.id AS batch_id, b.batch_code, acs.session_year AS year_code, t.trade_name, t.duration_months,
                    u.cts_trade_id, u.unit_number, s.shift_name",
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
             LEFT JOIN users ended_user ON ended_user.id = e.ended_by",
            'e.institute_id = ?', [$instituteId], 'e.enrolled_at DESC, e.id DESC',
            ['st.full_name', 'st.mobile_number', 'a.state_registration_number', 'a.prn', 'b.batch_code', 't.trade_name', 'e.status', 'CAST(e.id AS CHAR)'],
            ['status' => 'e.status'],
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
                "SELECT e.status, t.duration_months
                 FROM enrollments e
                 JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 WHERE e.id = ? AND e.institute_id = ? FOR UPDATE"
            );
            $query->execute([$enrollmentId, $instituteId]);
            $enrollment = $query->fetch();
            if (!$enrollment) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found in this institute.', 404);
            }
            if ($enrollment['status'] !== 'ACTIVE') {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_ALREADY_ENDED', 'Only an active enrollment can be completed, withdrawn or cancelled.', 409);
            }

            if ($status === 'COMPLETED') {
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

            $update = $pdo->prepare(
                "UPDATE enrollments SET status = ?, ended_at = UTC_TIMESTAMP(), ended_by = ?, ended_reason = ?
                 WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'"
            );
            $update->execute([$status, $session['user_id'], $reason, $enrollmentId, $instituteId]);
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
        if ($fee && $fee['account_status'] === 'OPEN') {
            $message .= " Fee account #{$fee['id']} stays open with balance Rs. {$fee['balance']}; settle dues or refund any credit in Fees.";
        }
        ApiResponse::json(['ok' => true, 'status' => $status, 'fee_account' => $fee ? [
            'id' => (int) $fee['id'], 'account_status' => $fee['account_status'], 'balance' => $fee['balance'],
        ] : null, 'message' => $message]);
    }

    public function validateAdmissionPayload(array $body): array
    {
        $student = $body['student'] ?? null;
        if (!is_array($student)) {
            ApiResponse::error('VALIDATION_FAILED', 'Student details are required.', 422);
        }
        if (array_key_exists('apaar_id', $body) || array_key_exists('apaar_id', $student)) {
            ApiResponse::error('CONSENT_FIELD_UNAVAILABLE', 'APAAR cannot be stored until consent is represented by the approved schema.', 422);
        }

        $required = ['full_name','mobile_number','gender','date_of_birth','father_guardian_name','mother_name','email','category','highest_qualification','has_disability','economically_weaker_section'];
        foreach ($required as $field) {
            if (!array_key_exists($field, $student)) {
                ApiResponse::error('VALIDATION_FAILED', 'Required student details are missing.', 422);
            }
        }

        $batchId = filter_var($body['batch_id'] ?? null, FILTER_VALIDATE_INT);
        $srnValue = $body['state_registration_number'] ?? null;
        $sessionCodeValue = $body['dgt_session_code'] ?? null;
        $admittedOn = $body['admitted_on'] ?? null;
        $traineeType = $body['trainee_type'] ?? null;
        $dual = $body['is_dual_mode'] ?? null;
        $undertakingReceived = $body['active_admission_undertaking_received'] ?? null;
        if (!$batchId || !is_string($srnValue) || !is_string($sessionCodeValue)
            || !is_string($admittedOn) || !is_string($traineeType) || !is_bool($dual)
            || !is_bool($undertakingReceived)) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
        }
        if (!$undertakingReceived) {
            ApiResponse::error('ACTIVE_CTS_ADMISSION_UNDECLARED',
                'Obtain and confirm the signed declaration that the trainee has no active CTS admission at another ITI.', 422);
        }

        $srn = strtoupper(trim($srnValue));
        $sessionCode = trim($sessionCodeValue);
        $srnLength = Text::length($srn);
        $sessionCodeLength = Text::length($sessionCode);
        if (!preg_match('/^[A-Za-z0-9]+$/', $srn) || $srnLength === false || $srnLength > 30
            || $sessionCode === '' || $sessionCodeLength === false || $sessionCodeLength > 20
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
                ApiResponse::error('VALIDATION_FAILED', 'Names must use English letters and DGT-allowed punctuation, within 99 characters.', 422);
            }
            $names[$field] = $value;
        }

        $mobile = $student['mobile_number'];
        $emailValue = $student['email'];
        $dob = $student['date_of_birth'];
        if (!is_string($mobile) || !is_string($emailValue) || !is_string($dob)) {
            ApiResponse::error('VALIDATION_FAILED', 'Mobile, email and date of birth must be valid text values.', 422);
        }
        $email = strtolower(trim($emailValue));
        $emailLength = Text::length($email);
        $gender = $student['gender'];
        $category = $student['category'];
        $qualification = $student['highest_qualification'];
        $hasDisability = $student['has_disability'];
        $ews = $student['economically_weaker_section'];
        // Annexure-II row 2: 10 digits without the +91 or 0 prefix (Indian mobile numbers begin with 6-9).
        if (!preg_match('/^[6-9][0-9]{9}$/D', $mobile) || $emailLength === false || $emailLength > 254
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !in_array($gender, ['MALE','FEMALE','OTHERS'], true)
            || !in_array($category, ['GENERAL','OBC','SC','ST','EBC','BC'], true)
            || !in_array($qualification, ['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE'], true)
            || !is_bool($hasDisability) || !is_bool($ews) || !DateValue::isValid($dob) || $dob > $admittedOn) {
            ApiResponse::error('VALIDATION_FAILED', 'Student details are invalid.', 422);
        }

        // EWS reservation is only for applicants not covered by SC/ST/OBC/EBC/BC reservation (GoI OM 31.01.2019; applicable category rules).
        if ($ews && $category !== 'GENERAL') {
            ApiResponse::error('VALIDATION_FAILED', 'EWS applies only to the General (unreserved) category.', 422);
        }
        // Aadhaar is optional: SIDH has a non-Aadhaar trainee flow. When given it must be a valid UIDAI number.
        $uid = $student['uid_number'] ?? null;
        if ($uid !== null && (!is_string($uid) || !preg_match('/^[2-9][0-9]{11}$/D', $uid) || !self::validAadhaar($uid))) {
            ApiResponse::error('VALIDATION_FAILED', 'Aadhaar must be a valid 12-digit UIDAI number (first digit 2-9, Verhoeff check digit).', 422);
        }
        $pwdCategory = $student['pwd_category'] ?? null;
        if (($hasDisability === false && $pwdCategory !== null)
            || ($hasDisability === true && !in_array($pwdCategory, ['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'], true))) {
            ApiResponse::error('VALIDATION_FAILED', 'Disability category does not match the disability answer.', 422);
        }

        $formDetails = AdmissionFormDetails::validate($body['form_details'] ?? null, $student, $admittedOn);
        $qualifying = $formDetails['qualifying_examination'] ?? $qualification;
        if ($formDetails && $qualifying === '10TH') {
            $student['tenth_board'] = $formDetails['qualifying_board'];
            $student['tenth_roll_number'] = $formDetails['qualifying_roll'];
            $student['tenth_passing_year'] = $formDetails['qualifying_year'];
            $student['tenth_marks_percentage'] = isset($formDetails['total_marks']) ? round($formDetails['obtained_marks'] / $formDetails['total_marks'] * 100, 2) : null;
        }
        if ($formDetails && $qualifying !== '10TH') {
            foreach (['tenth_board','tenth_roll_number','tenth_passing_year','tenth_marks_percentage','tenth_science_mathematics','tenth_subject_basis'] as $field) $student[$field] = null;
        }
        $profile = $this->validateTraineeProfile($student, $formDetails && $qualifying !== '10TH' ? '8TH' : $qualifying, $dob, $admittedOn);

        return [
            'form_details' => $formDetails,
            'batch_id' => (int) $batchId,
            'state_registration_number' => $srn,
            'dgt_session_code' => $sessionCode,
            'admitted_on' => $admittedOn,
            'trainee_type' => $traineeType,
            'is_dual_mode' => $dual,
            'active_admission_undertaking_received' => true,
            'student' => [
                'full_name' => $names['full_name'],
                'mobile_number' => $mobile,
                'uid_number' => $uid,
                'gender' => $gender,
                'date_of_birth' => $dob,
                'father_guardian_name' => $names['father_guardian_name'],
                'mother_name' => $names['mother_name'],
                'email' => $email,
                'category' => $category,
                'highest_qualification' => $qualification,
                'qualifying_examination' => $qualifying,
                'qualifying_subject_basis' => $formDetails['tenth_subject_basis'] ?? null,
                'has_disability' => $hasDisability,
                'pwd_category' => $pwdCategory,
                'economically_weaker_section' => $ews,
            ] + $profile,
        ];
    }

    /** Trainee profile fields matched against the 10th/SSC certificate and used for state domicile. */
    public const PROFILE_FIELDS = ['address_line','address_district','address_state','address_pin_code',
        'tenth_board','tenth_roll_number','tenth_passing_year','tenth_marks_percentage','tenth_science_mathematics','tenth_subject_basis'];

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

    /**
     * DGT trade curriculum: "Entry Qualification" (8th or 10th pass, some trades with Science and Mathematics)
     * and "Minimum Age ... as on first day of academic session" (the intake's training start date).
     * The syllabus wording is shown to users; the check uses the internal level/subject codes recorded with it.
     * An optional maximum age (NULL = no upper limit) is applied on the same date when one is recorded.
     */
    private function requireTradeEntry(array $trade, array $student): void
    {
        if ($trade['entry_qualification'] === null || $trade['entry_qualification_level'] === null
            || $trade['entry_subject_rule'] === null || $trade['minimum_age_years'] === null) {
            ApiResponse::error('TRADE_ENTRY_RULES_MISSING',
                "Record the DGT entry qualification and minimum age for {$trade['trade_name']} (global-master.php trade entry) before admitting trainees.", 422);
        }
        $rank = self::QUALIFICATION_RANK[$student['qualifying_examination'] ?? $student['highest_qualification']] ?? 0;
        if ($rank < self::QUALIFICATION_RANK[$trade['entry_qualification_level']]) {
            ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', "{$trade['trade_name']} entry qualification: {$trade['entry_qualification']}", 422);
        }
        if ($trade['entry_subject_rule'] === 'SCIENCE_MATHEMATICS' && !in_array($student['qualifying_subject_basis'] ?? $student['tenth_subject_basis'] ?? ((int)($student['tenth_science_mathematics'] ?? 0) === 1 ? 'SCIENCE_MATHEMATICS' : 'NEITHER'), ['SCIENCE_MATHEMATICS','SAME_SECTOR_VOCATIONAL'], true)) {
            ApiResponse::error('TRADE_SUBJECTS_NOT_MET',
                "{$trade['trade_name']} subject condition: " . ($trade['entry_subjects'] ?? 'Science and Mathematics'), 422);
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

    private function validateTraineeProfile(array $student, string $qualification, string $dob, string $admittedOn): array
    {
        $text = static function (mixed $value, int $max): ?string {
            if ($value === null) return null;
            if (!is_string($value)) return '';
            $value = trim($value);
            $length = Text::length($value);
            return $length === false || $length > $max ? '' : $value;
        };
        $address = $text($student['address_line'] ?? null, 255);
        $district = $text($student['address_district'] ?? null, 100);
        $state = $text($student['address_state'] ?? null, 100);
        $pin = $student['address_pin_code'] ?? null;
        if ($address === null || $address === '' || $district === null || $district === '' || $state === null || $state === ''
            || !is_string($pin) || !preg_match('/^[1-9][0-9]{5}$/D', $pin)) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter the trainee address with district, state and a 6-digit PIN code.', 422);
        }
        $board = $text($student['tenth_board'] ?? null, 150);
        $roll = $text($student['tenth_roll_number'] ?? null, 50);
        $year = $student['tenth_passing_year'] ?? null;
        $marks = $student['tenth_marks_percentage'] ?? null;
        $needsTenth = $qualification !== '8TH';
        $scienceMaths = $student['tenth_science_mathematics'] ?? null;
        // DGT entry rule: "10th pass with Science and Mathematics or with vocational subject of same sector".
        // When the basis is given it decides the eligibility flag; older clients may still send only the flag.
        $basis = $student['tenth_subject_basis'] ?? null;
        if ($basis !== null) {
            if (!in_array($basis, ['SCIENCE_MATHEMATICS','SAME_SECTOR_VOCATIONAL','NEITHER'], true)
                || (is_bool($scienceMaths) && $scienceMaths !== ($basis !== 'NEITHER'))) {
                ApiResponse::error('VALIDATION_FAILED', 'Choose how the trade subject requirement is met: Science and Mathematics, a same-sector vocational subject, or neither.', 422);
            }
            $scienceMaths = $basis !== 'NEITHER';
        }
        $anyTenth = ($board ?? '') !== '' || ($roll ?? '') !== '' || $year !== null || $marks !== null;
        if ($needsTenth || $anyTenth) {
            $birthYear = (int) substr($dob, 0, 4);
            if ($board === null || $board === '' || $roll === null || $roll === ''
                || !is_int($year) || $year <= $birthYear + 9 || $year > (int) substr($admittedOn, 0, 4)
                || ($marks !== null && (!is_numeric($marks) || (float) $marks < 0 || (float) $marks > 100))
                || !is_bool($scienceMaths)) {
                ApiResponse::error('VALIDATION_FAILED', 'Enter the 10th/SSC board, roll number, passing year and the trade subject eligibility (marks between 0 and 100, if given).', 422);
            }
        }
        return [
            'address_line' => $address, 'address_district' => $district, 'address_state' => $state, 'address_pin_code' => $pin,
            'tenth_board' => $anyTenth || $needsTenth ? $board : null,
            'tenth_roll_number' => $anyTenth || $needsTenth ? $roll : null,
            'tenth_passing_year' => is_int($year) ? $year : null,
            'tenth_marks_percentage' => $marks === null ? null : number_format((float) $marks, 2, '.', ''),
            'tenth_science_mathematics' => is_bool($scienceMaths) && ($anyTenth || $needsTenth) ? (int) $scienceMaths : null,
            'tenth_subject_basis' => $anyTenth || $needsTenth ? $basis : null,
        ];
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
        $body = $this->validatedBody();
        $admission = $this->validateAdmissionPayload($body);
        ApiValidator::requireValid($body, [
            'recorded_admission_reference' => ['type' => 'string', 'max' => 191],
        ]);
        $recordedReference = trim($body['recorded_admission_reference'] ?? '');
        $batchId = $admission['batch_id'];
        $srn = $admission['state_registration_number'];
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
            $this->requireAdmissionDate($batchRow, $admittedOn, $today);
            if ($this->approvedAdmissionCount($instituteId, $batchId) >= (int) $batchRow['seat_capacity']) {
                ApiResponse::error('SEAT_CAPACITY_REACHED', 'All seats for this batch have been filled.', 409);
            }
            $this->requireSessionEligibility((int) $batchRow['dgt_session'], $sessionCode, $student['date_of_birth'], $batchRow['training_start_date'], $batchRow['dgt_session_code']);
            $this->requireTradeEntry($batchRow, $student);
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
                if (!$this->traineeDetailsMatch($student, $existing)) {
                    $pdo->rollBack();
                    ApiResponse::error('STUDENT_DETAILS_MISMATCH', 'Existing trainee details must match the submitted record.', 409);
                }
                $open = $pdo->prepare(
                    "SELECT 1 FROM admissions a
                     LEFT JOIN enrollments e ON e.institute_id = a.institute_id
                       AND e.admission_id = a.id AND e.status = 'ACTIVE'
                     WHERE a.institute_id = ? AND a.student_id = ?
                       AND (a.admission_status IN ('PENDING','CORRECTION_REQUIRED')
                            OR (a.admission_status = 'APPROVED' AND e.id IS NOT NULL))
                     LIMIT 1"
                );
                $open->execute([$instituteId, $reuseId]);
                if ($open->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('STUDENT_ADMISSION_EXISTS', 'Trainee already has an active or pending admission.', 409);
                }
                $studentId = (int) $reuseId;
                $this->saveTraineeProfile($studentId, $instituteId, $student);
            } else {
                // UID is an identity signal. An explicit reuse is required when it already exists.
                if ($student['uid_number'] !== null) {
                    $duplicate = $pdo->prepare(
                        'SELECT id FROM students WHERE institute_id = ? AND uid_number = ? LIMIT 1'
                    );
                    $duplicate->execute([$instituteId, $student['uid_number']]);
                    if ($duplicate->fetchColumn()) {
                        $pdo->rollBack();
                        ApiResponse::error(
                            'STUDENT_REUSE_REQUIRED',
                            'This UID already belongs to an institute trainee. Select the existing trainee record.', 409
                        );
                    }
                }
                $insertStudent = $pdo->prepare(
                    'INSERT INTO students (institute_id, full_name, mobile_number, uid_number, gender, date_of_birth,
                     father_guardian_name, mother_name, email, category, highest_qualification, has_disability,
                     pwd_category, economically_weaker_section, address_line, address_district, address_state,
                     address_pin_code, tenth_board, tenth_roll_number, tenth_passing_year, tenth_marks_percentage, tenth_science_mathematics, tenth_subject_basis)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insertStudent->execute([
                    $instituteId, $student['full_name'], $student['mobile_number'], $student['uid_number'], $student['gender'],
                    $student['date_of_birth'], $student['father_guardian_name'],
                    $student['mother_name'], $student['email'], $student['category'], $student['highest_qualification'],
                    (int) $student['has_disability'], $student['pwd_category'], (int) $student['economically_weaker_section'],
                    ...array_map(static fn(string $field) => $student[$field], self::PROFILE_FIELDS),
                ]);
                $studentId = (int) $pdo->lastInsertId();
            }
            $insertAdmission = $pdo->prepare(
                "INSERT INTO admissions (institute_id, student_id, batch_id, state_registration_number,
                 admitted_on, recorded_admission_reference, trainee_type, is_dual_mode,
                 active_admission_undertaking_received, created_by, form_details)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $insertAdmission->execute([
                $instituteId, $studentId, $batchId, $srn, $admittedOn, $recordedReference === '' ? null : $recordedReference,
                $traineeType, (int) $dual, 1, $session['user_id'],
                $admission['form_details'] === null ? null : json_encode($admission['form_details'], JSON_THROW_ON_ERROR),
            ]);
            $admissionId = (int) $pdo->lastInsertId();
            $history = $pdo->prepare(
                "INSERT INTO admission_review_history (admission_id, from_status, to_status, actor_user_id)
                 VALUES (?, NULL, 'PENDING', ?)"
            );
            $history->execute([$admissionId, $session['user_id']]);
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
        ApiResponse::json(['id' => $admissionId, 'student_id' => $studentId, 'admission_status' => 'PENDING'], 201);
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
            'uq_admission_srn' => ['SRN_IN_USE', 'state_registration_number', 'This State Registration Number is already recorded on another admission.'],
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
            'portal_status' => ['required' => true, 'values' => ['SENT_BACK', 'MIGRATED', 'SIDH_VERIFIED']],
            'portal_reference' => ['required' => true, 'max' => 191],
            'prn' => ['required' => ($body['portal_status'] ?? null) === 'SIDH_VERIFIED', 'max' => 30],
        ]);
        $status = $body['portal_status'];
        $reference = trim($body['portal_reference']);
        $prn = $status === 'SIDH_VERIFIED' ? trim($body['prn']) : null;

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT admission_status, portal_status, verification_status, prn FROM admissions WHERE institute_id = ? AND id = ? FOR UPDATE');
            $lock->execute([$instituteId, $admissionId]);
            $admission = $lock->fetch();
            if (!$admission) {
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            if (!in_array($admission['admission_status'], ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'], true)
                || ($admission['portal_status'] === 'SIDH_VERIFIED' && $status !== 'SIDH_VERIFIED')) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_PORTAL_TRANSITION', 'This admission cannot receive the selected portal status.', 409);
            }
            if ($status === 'SIDH_VERIFIED' && $admission['prn'] !== null && $admission['prn'] !== $prn) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_PRN_LOCKED', 'The recorded PRN is retained. Resolve discrepancies through the official SIDH process.', 409);
            }
            $verification = $status === 'SIDH_VERIFIED' ? 'VERIFIED' : 'PENDING';
            if ($admission['admission_status'] === 'APPROVED' && $status !== 'SIDH_VERIFIED') {
                // Local institute approval and official portal verification are separate.
                $verification = $admission['verification_status'];
                $prn = $admission['prn'];
            }
            $save = $pdo->prepare(
                'UPDATE admissions SET portal_status = ?, portal_reference = ?, portal_updated_at = UTC_TIMESTAMP(),
                        portal_updated_by = ?, verification_status = ?, prn = ? WHERE institute_id = ? AND id = ?'
            );
            $save->execute([$status, $reference, $session['user_id'], $verification, $prn, $instituteId, $admissionId]);
            $history = $pdo->prepare(
                "INSERT INTO admission_portal_history
                 (institute_id, admission_id, event_type, portal_status, portal_reference, prn, recorded_by)
                 VALUES (?, ?, 'OBSERVED', ?, ?, ?, ?)"
            );
            $history->execute([$instituteId, $admissionId, $status, $reference, $prn, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_PORTAL_' . $status, 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException && (string) $error->getCode() === '23000') {
                ApiResponse::error('PRN_CONFLICT', 'This PRN is already recorded on an admission.', 409);
            }
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'portal_status' => $status, 'prn' => $prn]);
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
            || ($decision === 'CORRECTION_REQUIRED' && ($note === null || $note === ''))) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission decision details are invalid.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                "SELECT a.admission_status, a.verification_status, a.student_id, a.batch_id, a.admitted_on,
                        a.portal_status, a.prn, a.recorded_admission_reference, a.form_details, s.date_of_birth,
                        s.highest_qualification, s.tenth_science_mathematics
                 FROM admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id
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
                && (!empty($admission['prn']) || in_array($admission['portal_status'], ['MIGRATED', 'SIDH_VERIFIED'], true))) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_ADMISSION_LOCKED', 'Resolve corrections in Bihar DET or SIDH before editing the local admission.', 409);
            }
            if ($decision === 'APPROVED') {
                $batchId = (int) $admission['batch_id'];
                $batch = $this->lockAdmissionBatch($instituteId, $batchId);
                $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
                $this->requireAdmissionDate($batch, $admission['admitted_on'], $today);
                $this->requireSessionEligibility((int) $batch['dgt_session'], $batch['dgt_session_code'], $admission['date_of_birth'], $batch['training_start_date'], $batch['dgt_session_code']);
                $evidence = $admission['form_details'] ? json_decode($admission['form_details'], true, 512, JSON_THROW_ON_ERROR) : [];
                $this->requireTradeEntry($batch, $admission + [
                    'qualifying_examination' => $evidence['qualifying_examination'] ?? $admission['highest_qualification'],
                    'qualifying_subject_basis' => $evidence['tenth_subject_basis'] ?? null,
                ]);
                // The batch lock ensures concurrent approvals share the same seat limit.
                if ($this->approvedAdmissionCount($instituteId, $batchId) >= (int) $batch['seat_capacity']) {
                    ApiResponse::error('SEAT_CAPACITY_REACHED', 'All seats for this batch have been filled.', 409);
                }
                $update = $pdo->prepare(
                    "UPDATE admissions SET admission_status = 'APPROVED',
                        decision_on = UTC_DATE(), decision_note = ? WHERE id = ? AND institute_id = ?"
                );
                $update->execute([$note, $admissionId, $instituteId]);
                $enrollment = $pdo->prepare(
                    "INSERT INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, created_by)
                     VALUES (?, ?, ?, 'ACTIVE', UTC_TIMESTAMP(), ?)"
                );
                $enrollment->execute([$instituteId, $admissionId, $admission['student_id'], $session['user_id']]);
                $enrollmentId = (int) $pdo->lastInsertId();
                // Fees step: open the trainee's fee account from the trade's active fee structure.
                // Without an active structure the account can still be opened later from Fees.
                $structureId = FeeApi::activeStructureForEnrollment($pdo, $instituteId, $enrollmentId);
                if ($structureId !== null) {
                    FeeApi::postFeeAccount($pdo, $instituteId, $enrollmentId, $structureId, (int) $session['user_id']);
                }
            } else {
                $verificationStatus = $decision === 'REJECTED' ? 'INELIGIBLE' : $admission['verification_status'];
                $update = $pdo->prepare(
                    'UPDATE admissions SET admission_status = ?, verification_status = ?, decision_on = UTC_DATE(), decision_note = ?
                     WHERE id = ? AND institute_id = ?'
                );
                $update->execute([$decision, $verificationStatus, $note, $admissionId, $instituteId]);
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
        ApiResponse::json(['ok' => true, 'admission_status' => $decision]);
    }

    public function resubmitAdmission(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $body = $this->validatedBody();
        $admission = $this->validateAdmissionPayload($body);
        ApiValidator::requireValid($body, ['recorded_admission_reference' => ['type'=>'string', 'max'=>191]]);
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
                'SELECT a.admission_status, a.student_id, a.batch_id, a.admitted_on, a.recorded_admission_reference, a.form_details, a.trainee_type, a.portal_status, a.prn, g.is_dst_affiliated,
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
            if (!in_array($current['admission_status'], ['PENDING', 'CORRECTION_REQUIRED'], true)) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_ADMISSION_TRANSITION', 'Only a pending or returned admission can be edited.', 409);
            }
            if ($current['prn'] !== null || !in_array($current['portal_status'], ['NOT_TRACKED', 'SENT_BACK'], true)) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_ADMISSION_LOCKED', 'Resolve corrections through Bihar DET or SIDH. Migrated and verified details are protected.', 409);
            }
            if ((int) $current['batch_id'] !== $admission['batch_id']) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_BATCH_IMMUTABLE', 'The original admission batch cannot be changed.', 409);
            }
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $this->requireAdmissionDate($current, $admission['admitted_on'], $today);
            $this->requireSessionEligibility((int) $current['dgt_session'], $admission['dgt_session_code'], $admission['student']['date_of_birth'], $current['training_start_date'], $current['dgt_session_code']);
            $this->requireTradeEntry($current, $admission['student']);
            if ((int) $current['is_dst_affiliated'] !== (int) $admission['is_dual_mode']) {
                $pdo->rollBack();
                ApiResponse::error('DUAL_MODE_MISMATCH', 'Dual Mode must match the ITSU DST affiliation.', 422);
            }

            $student = $admission['student'];
            $storedStudent = $pdo->prepare('SELECT * FROM students WHERE id = ? AND institute_id = ? FOR UPDATE');
            $storedStudent->execute([$current['student_id'], $instituteId]);
            $hasProfileChanges = !$this->traineeDetailsMatch($student, $storedStudent->fetch());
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
            $updateStudent = $pdo->prepare(
                'UPDATE students SET full_name = ?, mobile_number = ?, uid_number = ?, gender = ?, date_of_birth = ?,
                        father_guardian_name = ?, mother_name = ?, email = ?, category = ?, highest_qualification = ?,
                        has_disability = ?, pwd_category = ?, economically_weaker_section = ?
                 WHERE id = ? AND institute_id = ?'
            );
            if ($hasProfileChanges) $updateStudent->execute([
                $student['full_name'], $student['mobile_number'], $student['uid_number'], $student['gender'],
                $student['date_of_birth'], $student['father_guardian_name'], $student['mother_name'], $student['email'],
                $student['category'], $student['highest_qualification'], (int) $student['has_disability'],
                $student['pwd_category'], (int) $student['economically_weaker_section'],
                $current['student_id'], $instituteId,
            ]);
            $this->saveTraineeProfile((int) $current['student_id'], $instituteId, $student);

            $updateAdmission = $pdo->prepare(
                "UPDATE admissions SET state_registration_number = ?, admitted_on = ?,
                        trainee_type = ?, is_dual_mode = ?, active_admission_undertaking_received = ?,
                        admission_status = 'PENDING', verification_status = 'PENDING',
                        decision_on = NULL, decision_note = NULL, form_details = ?, recorded_admission_reference = ?
                 WHERE id = ? AND institute_id = ?"
            );
            $updateAdmission->execute([
                $admission['state_registration_number'], $admission['admitted_on'],
                ($admission['form_details'] !== null ? $current['trainee_type'] : $admission['trainee_type']), (int) $admission['is_dual_mode'],
                (int) $admission['active_admission_undertaking_received'],
                $admission['form_details'] === null ? $current['form_details'] : json_encode($admission['form_details'], JSON_THROW_ON_ERROR),
                array_key_exists('recorded_admission_reference', $body) ? $body['recorded_admission_reference'] : $current['recorded_admission_reference'],
                $admissionId, $instituteId,
            ]);
            $history = $pdo->prepare(
                "INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                 VALUES (?, ?, 'PENDING', ?, ?)"
            );
            $history->execute([$admissionId, $current['admission_status'], $note, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_RESUBMITTED', 'SUCCESS');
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

        ApiResponse::json(['ok' => true, 'admission_status' => 'PENDING']);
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
            'SELECT h.id, h.event_type, h.portal_status, h.portal_reference, h.prn,
                    h.recorded_at, u.username AS actor_name
             FROM admission_portal_history h
             JOIN admissions a ON a.id = h.admission_id AND a.institute_id = h.institute_id
             JOIN users u ON u.id = h.recorded_by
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

    public function academicAdmissionRoutes(string $method, string $path, ?array $session): bool
    {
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
