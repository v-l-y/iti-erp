<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function api_academic_years(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'institute.view');
    $stmt = api_db()->query('SELECT id, year_code, starts_on, ends_on, status FROM academic_years ORDER BY starts_on DESC, id DESC');
    api_json(['data' => $stmt->fetchAll()]);
}

function api_create_academic_year(array $session, int $instituteId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'institute.manage');
    $body = api_body();
    $code = trim((string) ($body['year_code'] ?? ''));
    $start = $body['starts_on'] ?? '';
    $end = $body['ends_on'] ?? '';
    $status = $body['status'] ?? 'PLANNED';
    if (!preg_match('/^[0-9]{4}-[0-9]{4}$/', $code) || !api_valid_date($start)
        || !api_valid_date($end) || $end <= $start
        || !in_array($status, ['PLANNED','ACTIVE','COMPLETED'], true)) {
        api_error('VALIDATION_FAILED', 'Academic Year details are invalid.', 422);
    }
    try {
        $stmt = api_db()->prepare('INSERT INTO academic_years (year_code, starts_on, ends_on, status) VALUES (?, ?, ?, ?)');
        $stmt->execute([$code, $start, $end, $status]);
    } catch (PDOException $error) {
        if ((string) $error->getCode() === '23000') {
            api_error('ACADEMIC_YEAR_EXISTS', 'This Academic Year code already exists.', 409);
        }
        throw $error;
    }
    api_json(['id' => (int) api_db()->lastInsertId()], 201);
}

function api_valid_date(mixed $value): bool
{
    if (!is_string($value)) {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function api_batches(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'institute.view');
    $stmt = api_db()->prepare(
        "SELECT b.id, b.itsu_register_id, g.trade_unit_id, u.cts_trade_id,
                t.trade_name, t.dgt_trade_code, t.duration_months, g.shift_id, s.shift_name,
                b.academic_year_id, y.year_code, b.batch_code, b.batch_type, b.status
         FROM batches b
         JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
         JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
         JOIN cts_trades t ON t.id = u.cts_trade_id
         JOIN shifts s ON s.id = g.shift_id
         JOIN academic_years y ON y.id = b.academic_year_id
         WHERE b.institute_id = ? ORDER BY y.starts_on DESC, t.trade_name, b.batch_code"
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_create_batch(array $session, int $instituteId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'institute.manage');
    $body = api_body();
    $itsuId = filter_var($body['itsu_register_id'] ?? null, FILTER_VALIDATE_INT);
    $yearId = filter_var($body['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
    $code = trim((string) ($body['batch_code'] ?? ''));
    $type = $body['batch_type'] ?? 'REGULAR';
    $status = $body['status'] ?? 'PLANNED';
    if (!$itsuId || !$yearId || $code === '' || strlen($code) > 50
        || !in_array($type, ['REGULAR','BATCH_I','BATCH_II'], true)
        || !in_array($status, ['PLANNED','ACTIVE'], true)) {
        api_error('VALIDATION_FAILED', 'Batch details are invalid.', 422);
    }
    $pdo = api_db();
    $context = $pdo->prepare(
        "SELECT t.duration_months FROM itsu_register g
         JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
         JOIN cts_trades t ON t.id = u.cts_trade_id
         JOIN shifts s ON s.id = g.shift_id
         WHERE g.id = ? AND g.institute_id = ? AND g.status = 'ACTIVE'
           AND u.status = 'ACTIVE' AND t.status = 'ACTIVE' AND s.status = 'ACTIVE'"
    );
    $context->execute([$itsuId, $instituteId]);
    $duration = $context->fetchColumn();
    if ($duration === false) {
        api_error('ITSU_NOT_FOUND', 'The selected ITSU is not active in this institute.', 422);
    }
    $expected = (int) $duration <= 6 ? ['BATCH_I','BATCH_II'] : ['REGULAR'];
    if (!in_array($type, $expected, true)) {
        api_error('INVALID_BATCH_TYPE', 'Batch type does not match the CTS trade duration.', 422);
    }
    $year = $pdo->prepare('SELECT id FROM academic_years WHERE id = ?');
    $year->execute([$yearId]);
    if (!$year->fetchColumn()) {
        api_error('ACADEMIC_YEAR_NOT_FOUND', 'The selected Academic Year does not exist.', 422);
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO batches (institute_id, itsu_register_id, academic_year_id, batch_code, batch_type, status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$instituteId, $itsuId, $yearId, $code, $type, $status]);
    } catch (PDOException $error) {
        if ((string) $error->getCode() === '23000') {
            api_error('BATCH_CODE_EXISTS', 'This batch code already exists in the institute.', 409);
        }
        throw $error;
    }
    api_json(['id' => (int) $pdo->lastInsertId()], 201);
}

function api_admissions(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'admission.view');
    $stmt = api_db()->prepare(
        "SELECT a.id, a.student_id, st.full_name, st.mobile_number, st.email,
                a.batch_id, b.batch_code, y.year_code AS academic_year,
                a.state_registration_number, a.dgt_session_code, a.admitted_on,
                a.trainee_type, a.is_dual_mode, a.admission_status,
                a.verification_status, a.prn, a.decision_on, a.decision_note
         FROM admissions a
         JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
         JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
         JOIN academic_years y ON y.id = b.academic_year_id
         WHERE a.institute_id = ? ORDER BY a.created_at DESC, a.id DESC"
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_enrollments(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'institute.view');
    $stmt = api_db()->prepare(
        "SELECT e.id, e.admission_id, e.student_id, st.full_name, st.mobile_number,
                e.status, e.enrolled_at, e.ended_at, e.ended_reason,
                ended_user.display_name AS ended_by,
                a.state_registration_number, a.prn,
                b.id AS batch_id, b.batch_code, y.year_code, t.trade_name, t.duration_months,
                u.cts_trade_id, u.unit_number, s.shift_name
         FROM enrollments e
         JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
         JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
         JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
         JOIN academic_years y ON y.id = b.academic_year_id
         JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
         JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
         JOIN cts_trades t ON t.id = u.cts_trade_id
         JOIN shifts s ON s.id = g.shift_id
         LEFT JOIN users ended_user ON ended_user.id = e.ended_by
         WHERE e.institute_id = ? ORDER BY e.enrolled_at DESC, e.id DESC"
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_enrollment_status(array $session, int $instituteId, int $enrollmentId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'admission.review');
    $body = api_body();
    $status = $body['status'] ?? '';
    $reason = trim((string) ($body['ended_reason'] ?? ''));
    if (!in_array($status, ['COMPLETED','WITHDRAWN','CANCELLED'], true)
        || $reason === '' || strlen($reason) > 255) {
        api_error('VALIDATION_FAILED', 'Choose a final enrollment status and give a reason.', 422);
    }

    $pdo = api_db();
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
            api_error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found in this institute.', 404);
        }
        if ($enrollment['status'] !== 'ACTIVE') {
            $pdo->rollBack();
            api_error('ENROLLMENT_ALREADY_ENDED', 'Only an active enrollment can be completed, withdrawn or cancelled.', 409);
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
                api_error('COURSE_RESULTS_INCOMPLETE', 'Completion requires a passing latest result for every required Course Year.', 409);
            }
        }

        $update = $pdo->prepare(
            "UPDATE enrollments SET status = ?, ended_at = UTC_TIMESTAMP(), ended_by = ?, ended_reason = ?
             WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'"
        );
        $update->execute([$status, $session['user_id'], $reason, $enrollmentId, $instituteId]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            api_error('ENROLLMENT_TRANSITION_CONFLICT', 'Enrollment changed before this status was saved.', 409);
        }
        api_audit((int) $session['user_id'], null, $instituteId, 'ENROLLMENT_' . $status, 'SUCCESS');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['ok' => true, 'status' => $status]);
}

function api_create_admission(array $session, int $instituteId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'admission.manage');
    $body = api_body();
    if (array_key_exists('apaar_id', $body)) {
        api_error('CONSENT_FIELD_UNAVAILABLE', 'APAAR cannot be stored until consent is represented by the approved schema.', 422);
    }
    $student = $body['student'] ?? null;
    if (!is_array($student)) {
        api_error('VALIDATION_FAILED', 'Student details are required.', 422);
    }

    $required = ['full_name','mobile_number','gender','date_of_birth','father_guardian_name','mother_name','email','category','highest_qualification','has_disability','economically_weaker_section'];
    foreach ($required as $field) {
        if (!array_key_exists($field, $student)) {
            api_error('VALIDATION_FAILED', 'Required student details are missing.', 422);
        }
    }
    $batchId = filter_var($body['batch_id'] ?? null, FILTER_VALIDATE_INT);
    $srn = strtoupper(trim((string) ($body['state_registration_number'] ?? '')));
    $sessionCode = trim((string) ($body['dgt_session_code'] ?? ''));
    $admittedOn = $body['admitted_on'] ?? '';
    $traineeType = $body['trainee_type'] ?? '';
    if (!$batchId || !preg_match('/^[A-Za-z0-9]+$/', $srn) || strlen($srn) > 30
        || $sessionCode === '' || strlen($sessionCode) > 15 || !api_valid_date($admittedOn)
        || !in_array($traineeType, ['PRIVATE','TRAINEE'], true)) {
        api_error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
    }

    $mobile = (string) $student['mobile_number'];
    $email = strtolower(trim((string) $student['email']));
    $gender = $student['gender'];
    $category = $student['category'];
    $qualification = $student['highest_qualification'];
    $pwd = $student['has_disability'];
    $ews = $student['economically_weaker_section'];
    if (!preg_match('/^[0-9]{10}$/', $mobile) || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !in_array($gender, ['MALE','FEMALE','OTHERS'], true)
        || !in_array($category, ['GENERAL','OBC','SC','ST'], true)
        || !in_array($qualification, ['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE'], true)
        || !is_bool($pwd) || !is_bool($ews)
        || !api_valid_date($student['date_of_birth'])
        || !in_array($student['date_of_birth'] <= $admittedOn, [true], true)) {
        api_error('VALIDATION_FAILED', 'Student details are invalid.', 422);
    }
    $uid = $student['uid_number'] ?? null;
    if ($uid !== null && (!is_string($uid) || !preg_match('/^[1-9][0-9]{11}$/', $uid))) {
        api_error('VALIDATION_FAILED', 'UID must be 12 digits and cannot start with zero.', 422);
    }
    $pwdCategory = $student['pwd_category'] ?? null;
    if (($pwd === false && $pwdCategory !== null)
        || ($pwd === true && !in_array($pwdCategory, ['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'], true))) {
        api_error('VALIDATION_FAILED', 'Disability category does not match the disability answer.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $batch = $pdo->prepare(
            "SELECT b.itsu_register_id, b.academic_year_id, g.is_dst_affiliated
             FROM batches b JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             WHERE b.id = ? AND b.institute_id = ? AND b.status IN ('PLANNED','ACTIVE')
               AND g.status = 'ACTIVE' FOR UPDATE"
        );
        $batch->execute([$batchId, $instituteId]);
        $batchRow = $batch->fetch();
        if (!$batchRow) {
            $pdo->rollBack();
            api_error('BATCH_NOT_FOUND', 'The selected batch is not available in this institute.', 422);
        }
        $courseYearPlan = $pdo->prepare(
            'SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ?
             AND course_year = 1 AND academic_year_id = ?'
        );
        $courseYearPlan->execute([$instituteId, $batchId, $batchRow['academic_year_id']]);
        if (!$courseYearPlan->fetchColumn()) {
            $pdo->rollBack();
            api_error('COURSE_YEAR_PLAN_REQUIRED', 'Create the batch Course Year 1 plan before recording an admission.', 422);
        }
        $dual = $body['is_dual_mode'] ?? null;
        if (!is_bool($dual) || (int) $dual !== (int) $batchRow['is_dst_affiliated']) {
            $pdo->rollBack();
            api_error('DUAL_MODE_MISMATCH', 'Dual Mode must match the ITSU DST affiliation.', 422);
        }

        $insertStudent = $pdo->prepare(
            'INSERT INTO students (institute_id, full_name, mobile_number, uid_number, gender, date_of_birth,
             father_guardian_name, mother_name, email, category, highest_qualification, has_disability,
             pwd_category, economically_weaker_section)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertStudent->execute([
            $instituteId, trim((string) $student['full_name']), $mobile, $uid, $gender,
            $student['date_of_birth'], trim((string) $student['father_guardian_name']),
            trim((string) $student['mother_name']), $email, $category, $qualification,
            (int) $pwd, $pwdCategory, (int) $ews,
        ]);
        $studentId = (int) $pdo->lastInsertId();
        $insertAdmission = $pdo->prepare(
            "INSERT INTO admissions (institute_id, student_id, batch_id, state_registration_number,
             dgt_session_code, admitted_on, trainee_type, is_dual_mode, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insertAdmission->execute([
            $instituteId, $studentId, $batchId, $srn, $sessionCode, $admittedOn,
            $traineeType, (int) $dual, $session['user_id'],
        ]);
        $admissionId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((string) $error->getCode() === '23000') {
            api_error('ADMISSION_DUPLICATE', 'A student or registration value already exists.', 409);
        }
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['id' => $admissionId, 'student_id' => $studentId, 'admission_status' => 'PENDING'], 201);
}

function api_admission_decision(array $session, int $instituteId, int $admissionId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'admission.review');
    $body = api_body();
    $decision = $body['decision'] ?? '';
    $note = isset($body['decision_note']) ? trim((string) $body['decision_note']) : null;
    $prn = isset($body['prn']) ? trim((string) $body['prn']) : null;
    if (!in_array($decision, ['APPROVED','REJECTED','WITHDRAWN','CANCELLED'], true)
        || ($note !== null && strlen($note) > 500)
        || ($decision === 'APPROVED' && ($prn === null || $prn === '' || strlen($prn) > 30))) {
        api_error('VALIDATION_FAILED', 'Admission decision details are invalid.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare(
            "SELECT admission_status, verification_status, student_id
             FROM admissions WHERE id = ? AND institute_id = ? FOR UPDATE"
        );
        $query->execute([$admissionId, $instituteId]);
        $admission = $query->fetch();
        if (!$admission) {
            $pdo->rollBack();
            api_error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
        }
        if ($admission['admission_status'] !== 'PENDING') {
            $pdo->rollBack();
            api_error('INVALID_ADMISSION_TRANSITION', 'Only pending admissions can receive a decision.', 409);
        }
        if ($decision === 'APPROVED') {
            $update = $pdo->prepare(
                "UPDATE admissions SET admission_status = 'APPROVED', verification_status = 'VERIFIED',
                    prn = ?, decision_on = UTC_DATE(), decision_note = ? WHERE id = ? AND institute_id = ?"
            );
            $update->execute([$prn, $note, $admissionId, $instituteId]);
            $enrollment = $pdo->prepare(
                "INSERT INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, created_by)
                 VALUES (?, ?, ?, 'ACTIVE', UTC_TIMESTAMP(), ?)"
            );
            $enrollment->execute([$instituteId, $admissionId, $admission['student_id'], $session['user_id']]);
        } else {
            $update = $pdo->prepare(
                'UPDATE admissions SET admission_status = ?, decision_on = UTC_DATE(), decision_note = ?
                 WHERE id = ? AND institute_id = ?'
            );
            $update->execute([$decision, $note, $admissionId, $instituteId]);
        }
        api_audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_DECISION', 'SUCCESS');
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((string) $error->getCode() === '23000') {
            api_error('ENROLLMENT_EXISTS', 'This student already has an active enrollment or the admission has already been enrolled.', 409);
        }
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['ok' => true, 'admission_status' => $decision]);
}

function api_batch_course_years(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'institute.view');
    $stmt = api_db()->prepare(
        'SELECT cy.id, cy.batch_id, b.batch_code, cy.course_year, cy.academic_year_id,
                y.year_code AS academic_year, cy.planning_status,
                cy.training_start_date, cy.expected_end_date
         FROM batch_course_years cy
         JOIN batches b ON b.id = cy.batch_id AND b.institute_id = cy.institute_id
         JOIN academic_years y ON y.id = cy.academic_year_id
         WHERE cy.institute_id = ? ORDER BY b.batch_code, cy.course_year'
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_create_batch_course_year(array $session, int $instituteId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'institute.manage');
    $body = api_body();
    $batchId = filter_var($body['batch_id'] ?? null, FILTER_VALIDATE_INT);
    $courseYear = filter_var($body['course_year'] ?? null, FILTER_VALIDATE_INT);
    $academicYearId = filter_var($body['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
    $status = $body['planning_status'] ?? 'PLANNED';
    $start = $body['training_start_date'] ?? null;
    $end = $body['expected_end_date'] ?? null;
    if (!$batchId || !in_array($courseYear, [1, 2], true) || !$academicYearId
        || !in_array($status, ['PLANNED','CONFIRMED','COMPLETED'], true)
        || ($start !== null && !api_valid_date($start)) || ($end !== null && !api_valid_date($end))
        || (($start === null) !== ($end === null))
        || ($start !== null && $end < $start)
        || ($status !== 'PLANNED' && ($start === null || $end === null))) {
        api_error('VALIDATION_FAILED', 'Course Year plan details are invalid.', 422);
    }

    $pdo = api_db();
    $batch = $pdo->prepare(
        'SELECT b.academic_year_id, ay.year_code AS admission_year, t.duration_months
         FROM batches b
         JOIN academic_years ay ON ay.id = b.academic_year_id
         JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
         JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
         JOIN cts_trades t ON t.id = u.cts_trade_id
         WHERE b.id = ? AND b.institute_id = ? AND b.status IN (\'PLANNED\',\'ACTIVE\') FOR UPDATE'
    );
    $batch->execute([$batchId, $instituteId]);
    $context = $batch->fetch();
    if (!$context) api_error('BATCH_NOT_FOUND', 'Batch was not found in this institute.', 404);
    if ($courseYear === 2 && (int) $context['duration_months'] <= 12) {
        api_error('COURSE_YEAR_NOT_ALLOWED', 'Only a two-year trade can have Course Year 2.', 422);
    }

    $academicYear = $pdo->prepare('SELECT year_code FROM academic_years WHERE id = ?');
    $academicYear->execute([$academicYearId]);
    $yearCode = $academicYear->fetchColumn();
    if (!$yearCode) api_error('ACADEMIC_YEAR_NOT_FOUND', 'Academic Year was not found.', 422);
    if ($courseYear === 1 && (int) $academicYearId !== (int) $context['academic_year_id']) {
        api_error('COURSE_YEAR_ACADEMIC_YEAR_INVALID', 'Course Year 1 must use the batch admission Academic Year.', 422);
    }
    if ($courseYear === 2) {
        $firstYear = $pdo->prepare(
            'SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 1'
        );
        $firstYear->execute([$instituteId, $batchId]);
        if (!$firstYear->fetchColumn()) {
            api_error('COURSE_YEAR_ONE_REQUIRED', 'Create Course Year 1 before planning Course Year 2.', 409);
        }
        $first = [];
        $second = [];
        if (!preg_match('/^([0-9]{4})-([0-9]{4})$/', $context['admission_year'], $first)
            || !preg_match('/^([0-9]{4})-([0-9]{4})$/', $yearCode, $second)
            || (int) $first[2] !== (int) $second[1]
            || (int) $second[2] !== (int) $second[1] + 1) {
            api_error('COURSE_YEAR_ACADEMIC_YEAR_INVALID', 'Course Year 2 must use the next consecutive Academic Year.', 422);
        }
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO batch_course_years
             (institute_id, batch_id, course_year, academic_year_id, planning_status, training_start_date, expected_end_date)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$instituteId, $batchId, $courseYear, $academicYearId, $status, $start, $end]);
    } catch (PDOException $error) {
        if ((string) $error->getCode() === '23000') {
            api_error('COURSE_YEAR_EXISTS', 'This batch already has a record for that Course Year.', 409);
        }
        throw $error;
    }
    api_json(['id' => (int) $pdo->lastInsertId()], 201);
}

function api_update_batch_course_year_dates(array $session, int $instituteId, int $courseYearId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'institute.manage');
    $body = api_body();
    $start = $body['training_start_date'] ?? null;
    $end = $body['expected_end_date'] ?? null;
    $status = $body['planning_status'] ?? null;
    $reason = trim((string) ($body['change_reason'] ?? ''));
    if (($start !== null && !api_valid_date($start)) || ($end !== null && !api_valid_date($end))
        || (($start === null) !== ($end === null)) || ($start !== null && $end < $start)
        || ($status !== null && !in_array($status, ['PLANNED','CONFIRMED','COMPLETED'], true))
        || $reason === '' || strlen($reason) > 255) {
        api_error('VALIDATION_FAILED', 'New training dates and a change reason are required.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare(
            'SELECT training_start_date, expected_end_date, planning_status
             FROM batch_course_years WHERE id = ? AND institute_id = ? FOR UPDATE'
        );
        $query->execute([$courseYearId, $instituteId]);
        $current = $query->fetch();
        if (!$current) {
            $pdo->rollBack();
            api_error('COURSE_YEAR_NOT_FOUND', 'Course Year was not found in this institute.', 404);
        }
        $newStatus = $status ?? $current['planning_status'];
        if ($start === null && $newStatus !== 'PLANNED') {
            $pdo->rollBack();
            api_error('COURSE_YEAR_DATES_REQUIRED', 'Confirmed and completed Course Years need training dates.', 422);
        }
        if ($start === $current['training_start_date'] && $end === $current['expected_end_date']
            && $newStatus === $current['planning_status']) {
            $pdo->commit();
            api_json(['ok' => true, 'no_change' => true]);
        }
        $history = $pdo->prepare(
            'INSERT INTO batch_course_year_date_history
             (institute_id, batch_course_year_id, previous_training_start_date, previous_expected_end_date,
              new_training_start_date, new_expected_end_date, previous_planning_status, new_planning_status,
              change_reason, changed_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $history->execute([
            $instituteId, $courseYearId, $current['training_start_date'], $current['expected_end_date'],
            $start, $end, $current['planning_status'], $newStatus, $reason, $session['user_id'],
        ]);
        $update = $pdo->prepare(
            'UPDATE batch_course_years SET training_start_date = ?, expected_end_date = ?, planning_status = ?
             WHERE id = ? AND institute_id = ?'
        );
        $update->execute([$start, $end, $newStatus, $courseYearId, $instituteId]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['ok' => true]);
}

function api_batch_course_year_date_history(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'institute.view');
    $stmt = api_db()->prepare(
        'SELECT h.id, b.batch_code, cy.course_year, h.previous_training_start_date,
                h.previous_expected_end_date, h.new_training_start_date, h.new_expected_end_date,
                h.previous_planning_status, h.new_planning_status,
                h.change_reason, u.display_name AS changed_by, h.changed_at
         FROM batch_course_year_date_history h
         JOIN batch_course_years cy ON cy.id = h.batch_course_year_id AND cy.institute_id = h.institute_id
         JOIN batches b ON b.id = cy.batch_id AND b.institute_id = cy.institute_id
         JOIN users u ON u.id = h.changed_by
         WHERE h.institute_id = ? ORDER BY h.changed_at DESC, h.id DESC'
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_academic_admission_routes(string $method, string $path, ?array $session): bool
{
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-years$#', $path, $m) === 1) {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        if ($method === 'GET') api_batch_course_years($session, (int) $m[1]);
        if ($method === 'POST') api_create_batch_course_year($session, (int) $m[1]);
        api_error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-years/([1-9][0-9]*)/dates$#', $path, $m) === 1 && $method === 'POST') {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        api_update_batch_course_year_dates($session, (int) $m[1], (int) $m[2]);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-year-date-history$#', $path, $m) === 1) {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        if ($method === 'GET') api_batch_course_year_date_history($session, (int) $m[1]);
        api_error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments$#', $path, $m) === 1) {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        if ($method === 'GET') api_enrollments($session, (int) $m[1]);
        api_error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/status$#', $path, $m) === 1 && $method === 'POST') {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        api_enrollment_status($session, (int) $m[1], (int) $m[2]);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/(academic-years|batches|admissions)$#', $path, $m) === 1) {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        $instituteId = (int) $m[1];
        if ($m[2] === 'academic-years') {
            if ($method === 'GET') api_academic_years($session, $instituteId);
            if ($method === 'POST') api_create_academic_year($session, $instituteId);
        }
        if ($m[2] === 'batches') {
            if ($method === 'GET') api_batches($session, $instituteId);
            if ($method === 'POST') api_create_batch($session, $instituteId);
        }
        if ($m[2] === 'admissions') {
            if ($method === 'GET') api_admissions($session, $instituteId);
            if ($method === 'POST') api_create_admission($session, $instituteId);
        }
        api_error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/decision$#', $path, $m) === 1 && $method === 'POST') {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        api_admission_decision($session, (int) $m[1], (int) $m[2]);
    }
    return false;
}

