<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/AdmissionPortalPolicy.php';
require_once __DIR__ . '/../Fees/FeeApi.php';
require_once __DIR__ . '/AdmissionChecks.php';
require_once __DIR__ . '/AdmissionQualifications.php';
require_once __DIR__ . '/AdmissionEligibility.php';
require_once __DIR__ . '/AdmissionForm.php';
require_once __DIR__ . '/AdmissionApplications.php';
require_once __DIR__ . '/AdmissionPortal.php';
require_once __DIR__ . '/AdmissionReview.php';

final class AcademicAdmissionApi extends ApiModule
{
    private readonly AdmissionChecks $checks;

    public function __construct(PDO $db, ApiRequest $request)
    {
        parent::__construct($db, $request);
        $this->checks = new AdmissionChecks($db);
    }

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
        $rows = $stmt->fetchAll();
        if (!$this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, 'admission.view')) {
            // Batch structure is institute data, but the admission counts beside it are admission-domain data.
            // Keep the register readable with institute.view and omit the aggregates without admission.view.
            foreach ($rows as $index => $row) {
                unset(
                    $rows[$index]['approved_admissions'], $rows[$index]['occupied_seats'],
                    $rows[$index]['released_seats'],
                );
            }
        }
        // Admission status follows the linked intake's effective closing date (extensions update it) and today's IST date.
        $today = DateValue::todayIst();
        $rows = array_map(static fn(array $row): array => $row + [
            'admission_status' => DateValue::admissionStatus($row['admission_end_date'], $today),
        ], $rows);
        ApiResponse::json(['data' => $rows]);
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
            AdmissionChecks::requireIntakeShift($intake['training_pattern'], (int) $registration['shift_number']);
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
                // Locking read: the intake CLI sets this row ACTIVE/COMPLETED and then initializes the linked
                // pending Second Years. Serialize with it, so a plan inserted after its scan cannot stay uninitialized.
                $nextCalendar = $pdo->prepare(
                    "SELECT ai.id, ai.status, training_start_date, training_period_end_date FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                     WHERE acs.session_year = ? AND training_pattern = 'REGULAR' FOR UPDATE"
                );
                $nextCalendar->execute([(int) $intake['dgt_session'] + 1]);
                $nextDates = $nextCalendar->fetch();
                $calendarReady = $nextDates && in_array($nextDates['status'], ['ACTIVE', 'COMPLETED'], true);
                $plan->execute([$instituteId, $batchId, 2, $nextDates['id'] ?? null, $calendarReady ? 'CONFIRMED' : 'PLANNED',
                    $calendarReady ? $nextDates['training_start_date'] : null,
                    $calendarReady ? $nextDates['training_period_end_date'] : null]);
            }
            CourseYearIntake::validateBatch($pdo, $instituteId, $batchId);
            CourseYearIntake::recordCreation($pdo, $instituteId, $batchId, (int)$session['user_id']);
            $this->checks->requireFreeItsu($instituteId, $batchId);
            $this->audit((int) $session['user_id'], null, $instituteId, 'BATCH_CREATED', 'SUCCESS', 'batch', $batchId);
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
        if (!in_array($status, ['PLANNED', 'ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose PLANNED, ACTIVE, COMPLETED or CANCELLED.', 422);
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
                $this->checks->requireFreeItsu($instituteId, $batchId);
                if ($current['unit_status'] !== 'ACTIVE' || $current['affiliation_status'] !== 'AFFILIATED'
                    || trim((string) $current['affiliation_order_number']) === ''
                    || $current['itsu_status'] !== 'ACTIVE' || $current['intake_status'] !== 'ACTIVE'
                    || $current['trade_status'] !== 'ACTIVE' || $current['shift_status'] !== 'ACTIVE') {
                    ApiResponse::error('BATCH_NOT_READY', 'Activate the intake, trade, shift and ITSU, and confirm trade-unit affiliation.', 422);
                }
                AdmissionChecks::requireIntakeShift($current['training_pattern'], (int) $current['shift_number']);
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
                    $open = array_filter([
                        $pending > 0 ? "{$pending} pending admission(s)" : null,
                        $active > 0 ? "{$active} provisional or active enrollment(s)" : null,
                    ]);
                    ApiResponse::error('BATCH_HAS_OPEN_TRAINEES', 'Resolve the ' . implode(' and ', $open)
                        . ' in this batch before marking it ' . strtolower($status) . '.', 409);
                }
            }

            $update = $pdo->prepare('UPDATE batches SET status = ? WHERE id = ? AND institute_id = ?');
            $update->execute([$status, $batchId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'BATCH_STATUS_' . $status, 'SUCCESS', 'batch', $batchId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => $status]);
    }

    public function enrollments(array $session, int $instituteId): never
    {
        // Trainee names, mobiles, PRN/SRN and fee status: only for staff of a screen that works with trainees,
        // not for every user who can view the institute profile.
        $this->authorizeInstituteAny($session, $instituteId, ['admission.view', 'examination.view', 'fees.view']);
        $batchId = $this->request->integerQuery('batch_id');
        $this->respondList(
            "SELECT e.id, e.admission_id, e.student_id, a.application_number, st.full_name, st.mobile_number,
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
            'e.institute_id = ?' . ($batchId === null ? '' : ' AND a.batch_id = ?'), $batchId === null ? [$instituteId] : [$instituteId, $batchId],
            'e.enrolled_at DESC, e.id DESC',
            ['st.full_name', 'st.mobile_number', 'a.application_number', 'a.state_registration_number', 'a.prn', 'b.batch_code', 't.trade_name', 'e.status', 'CAST(e.id AS CHAR)'],
            ['status' => 'e.status', 'fee_account' => "COALESCE(f.account_status, 'PENDING_STRUCTURE')"],
        );
    }

    public function enrollmentStatus(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $body = $this->validatedBody();
        $status = $body['status'] ?? '';
        $reason = is_string($body['ended_reason'] ?? null) ? trim($body['ended_reason']) : '';
        if (!in_array($status, ['COMPLETED','WITHDRAWN','CANCELLED'], true)
            || $reason === '' || Text::length($reason) > 255) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose a final enrollment status and give a reason.', 422);
        }

        $pdo = $this->db;
        $owner = $pdo->prepare('SELECT admission_id FROM enrollments WHERE id = ? AND institute_id = ?');
        $owner->execute([$enrollmentId, $instituteId]);
        $ownerAdmissionId = $owner->fetchColumn();
        if ($ownerAdmissionId === false) {
            ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found in this institute.', 404);
        }
        $pdo->beginTransaction();
        try {
            // Lock admission, then enrollment, matching SIDH confirmation and admission resubmission. The old
            // join-wide FOR UPDATE also locked batches/ITSU rows and let batch-date edits wait for enrollments in
            // the opposite order. The joined context below is a plain read once both owning rows are held.
            $lockAdmission = $pdo->prepare('SELECT id FROM admissions WHERE id = ? AND institute_id = ? FOR UPDATE');
            $lockAdmission->execute([(int) $ownerAdmissionId, $instituteId]);
            if (!$lockAdmission->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found in this institute.', 404);
            }
            $lockEnrollment = $pdo->prepare('SELECT id FROM enrollments WHERE id = ? AND institute_id = ? FOR UPDATE');
            $lockEnrollment->execute([$enrollmentId, $instituteId]);
            if (!$lockEnrollment->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found in this institute.', 404);
            }
            $query = $pdo->prepare(
                "SELECT e.status, e.admission_id, t.duration_months, t.unit_strength AS seat_capacity, a.batch_id, ai.admission_end_date
                 FROM enrollments e
                 JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 WHERE e.id = ? AND e.institute_id = ?"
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

            $released = in_array($status, AdmissionChecks::ENDED_WITHOUT_COMPLETION, true) && DateValue::todayIst() <= $enrollment['admission_end_date'];
            $update = $pdo->prepare(
                "UPDATE enrollments SET status = ?, ended_at = UTC_TIMESTAMP(), ended_by = ?, ended_reason = ?, seat_released = ?
                 WHERE id = ? AND institute_id = ? AND status = ?"
            );
            $update->execute([$status, $session['user_id'], $reason, (int) $released, $enrollmentId, $instituteId, $enrollment['status']]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_TRANSITION_CONFLICT', 'Enrollment changed before this status was saved.', 409);
            }
            if (in_array($status, AdmissionChecks::ENDED_WITHOUT_COMPLETION, true)) {
                // The candidate has left this admission, so a later re-admission may use the same ITICAT roll.
                $pdo->prepare('UPDATE admissions SET iticat_roll_released = TRUE WHERE institute_id = ? AND id = ?')
                    ->execute([$instituteId, (int) $enrollment['admission_id']]);
            }
            if ($status === 'COMPLETED') {
                // Certificate step: a completed enrollment gets its NOT_ISSUED CTS certificate record.
                $pdo->prepare(
                    "INSERT IGNORE INTO student_certificates (institute_id, enrollment_id, issue_status, recorded_by)
                     VALUES (?, ?, 'NOT_ISSUED', ?)"
                )->execute([$instituteId, $enrollmentId, $session['user_id']]);
            }
            $this->audit((int) $session['user_id'], null, $instituteId, 'ENROLLMENT_' . $status, 'SUCCESS', 'enrollment', $enrollmentId);
            $seat = null;
            if (in_array($status, AdmissionChecks::ENDED_WITHOUT_COMPLETION, true)) {
                $this->audit((int) $session['user_id'], null, $instituteId, $released ? 'SEAT_RELEASED' : 'SEAT_KEPT_OCCUPIED', 'SUCCESS', 'enrollment', $enrollmentId);
                $seat = [
                    'released' => $released,
                    'admission_end_date' => $enrollment['admission_end_date'],
                    'vacant' => max(0, (int) $enrollment['seat_capacity'] - $this->checks->occupiedSeatCount($instituteId, (int) $enrollment['batch_id'])),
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
            $closing = DateValue::display($seat['admission_end_date']);
            $message .= $seat['released']
                ? " Seat freed: admissions are open until {$closing}; {$seat['vacant']} of {$seat['capacity']} seats vacant."
                : " Seat stays occupied: admissions closed on {$closing}.";
        }
        if ($fee && $fee['account_status'] === 'OPEN') {
            $balance = Money::display(Money::parseSignedCents((string) $fee['balance']));
            $message .= " The fee account stays open with balance {$balance}; settle dues or refund any credit in Fees.";
        }
        ApiResponse::json(['ok' => true, 'status' => $status, 'fee_account' => $fee ? [
            'id' => (int) $fee['id'], 'account_status' => $fee['account_status'], 'balance' => $fee['balance'],
        ] : null, 'seat' => $seat, 'message' => $message]);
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
             WHERE cy.institute_id = ? ORDER BY ai.training_start_date DESC, t.trade_name, b.batch_code, cy.course_year"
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
        $reason = is_string($body['change_reason'] ?? null) ? trim($body['change_reason']) : '';
        if (DateValue::isValid($start) && DateValue::isValid($end) && $end < $start) {
            ApiResponse::error('VALIDATION_FAILED', 'The training end date must not be before the start date.', 422);
        }
        if (($start !== null && !DateValue::isValid($start)) || ($end !== null && !DateValue::isValid($end))
            || (($start === null) !== ($end === null))
            || ($status !== null && !in_array($status, ['PLANNED','CONFIRMED','COMPLETED'], true))
            || $reason === '' || Text::length($reason) > 255) {
            ApiResponse::error('VALIDATION_FAILED', 'New training dates and a change reason are required.', 422);
        }

        $pdo = $this->db;
        $findBatch = $pdo->prepare('SELECT batch_id FROM batch_course_years WHERE id=? AND institute_id=?');
        $findBatch->execute([$courseYearId,$instituteId]);
        $batchId = $findBatch->fetchColumn();
        $pdo->beginTransaction();
        try {
            // The batch and its ITSU are locked before the first plain read, so the overlap check sees the latest dates.
            if ($batchId !== false) {
                $lock = $pdo->prepare('SELECT b.id FROM batches b JOIN itsu_register g ON g.id=b.itsu_register_id AND g.institute_id=b.institute_id WHERE b.id=? AND b.institute_id=? FOR UPDATE');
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
                // Batch and ITSU are already locked above. Find the batch's enrollments with a plain read, then lock
                // only their base rows in id order. Joining admissions/other tables FOR UPDATE here would create a
                // batch -> enrollment -> admission cycle with SIDH confirmation and enrollment edits.
                $idsQuery = $pdo->prepare(
                    'SELECT e.id FROM enrollments e
                     JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                     WHERE a.batch_id = ? AND e.institute_id = ? ORDER BY e.id'
                );
                $idsQuery->execute([$current['batch_id'], $instituteId]);
                $enrollmentIds = array_map('intval', $idsQuery->fetchAll(PDO::FETCH_COLUMN));
                if ($enrollmentIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($enrollmentIds), '?'));
                    $lockEnrollments = $pdo->prepare(
                        "SELECT id FROM enrollments WHERE institute_id = ? AND id IN ({$placeholders}) ORDER BY id FOR UPDATE"
                    );
                    $lockEnrollments->execute([$instituteId, ...$enrollmentIds]);
                    $lockEnrollments->fetchAll();
                }
                // Exam and certificate writers lock the enrollment row first, so they cannot add or change these
                // records while the rows are held. Plain reads are sufficient for this validation.
                $issued = $pdo->prepare("SELECT c.id FROM student_certificates c JOIN enrollments e ON e.id=c.enrollment_id AND e.institute_id=c.institute_id JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND c.institute_id=? AND c.issue_status='ISSUED' LIMIT 1");
                $issued->execute([$current['batch_id'],$instituteId]);
                if ($issued->fetchColumn()) ApiResponse::error('COURSE_YEAR_FINALIZED','Training dates are locked after certificate issue.',409);
                $exams = $pdo->prepare('SELECT x.exam_date FROM student_exam_attempts x JOIN enrollments e ON e.id=x.enrollment_id AND e.institute_id=x.institute_id JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND x.institute_id=? AND x.course_year=?');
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
            $this->checks->requireFreeItsu($instituteId, (int)$current['batch_id']);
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
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/(email|aadhaar|bank-account)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($m[3] === 'email' && $method === 'POST') (new AdmissionReview($this->db, $this->request))->recordAdmissionEmail($session, (int) $m[1], (int) $m[2]);
            if ($m[3] === 'aadhaar' && $method === 'GET') (new AdmissionReview($this->db, $this->request))->admissionAadhaar($session, (int) $m[1], (int) $m[2]);
            if ($m[3] === 'bank-account' && $method === 'GET') (new AdmissionReview($this->db, $this->request))->admissionBankAccount($session, (int) $m[1], (int) $m[2]);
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
                if ($method === 'GET') (new AdmissionReview($this->db, $this->request))->admissions($session, $instituteId);
                if ($method === 'POST') (new AdmissionApplications($this->db, $this->request))->createAdmission($session, $instituteId);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/decision$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            (new AdmissionReview($this->db, $this->request))->admissionDecision($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/portal-status$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'POST') (new AdmissionPortal($this->db, $this->request))->updateAdmissionPortalStatus($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/resubmit$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            (new AdmissionApplications($this->db, $this->request))->resubmitAdmission($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') (new AdmissionReview($this->db, $this->request))->admissionDetail($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') (new AdmissionReview($this->db, $this->request))->admissionReviewHistory($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
