<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class AcademicAdmissionApi extends ApiModule
{

    public function academicYears(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->query('SELECT id, year_code, starts_on, ends_on, status FROM academic_years ORDER BY starts_on DESC, id DESC');
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createAcademicYear(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        // Academic Years are shared across institutes, so creation uses the elevated
        // shared-master permission instead of ordinary institute management.
        $this->authorizeInstitute($session, $instituteId, 'masters.manage');
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'year_code' => ['required' => true, 'type' => 'string', 'pattern' => '/^[0-9]{4}-[0-9]{4}$/', 'label' => 'Academic Year code'],
            'starts_on' => ['required' => true, 'type' => 'string', 'date' => true, 'label' => 'Start date'],
            'ends_on' => ['required' => true, 'type' => 'string', 'date' => true, 'label' => 'End date'],
            'status' => ['type' => 'string', 'values' => ['PLANNED', 'ACTIVE', 'COMPLETED'], 'label' => 'Status'],
        ]);
        $code = trim((string) ($body['year_code'] ?? ''));
        $start = $body['starts_on'] ?? '';
        $end = $body['ends_on'] ?? '';
        $status = $body['status'] ?? 'PLANNED';
        if (!preg_match('/^[0-9]{4}-[0-9]{4}$/', $code) || !DateValue::isValid($start)
            || !DateValue::isValid($end) || $end <= $start
            || !in_array($status, ['PLANNED','ACTIVE','COMPLETED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Academic Year details are invalid.', 422);
        }
        try {
            $stmt = $this->db->prepare('INSERT INTO academic_years (year_code, starts_on, ends_on, status) VALUES (?, ?, ?, ?)');
            $stmt->execute([$code, $start, $end, $status]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('ACADEMIC_YEAR_EXISTS', 'This Academic Year code already exists.', 409);
            }
            throw $error;
        }
        ApiResponse::json(['id' => (int) $this->db->lastInsertId()], 201);
    }


    public function batches(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT b.id, b.batch_code, b.status, b.itsu_register_id, g.trade_unit_id, u.cts_trade_id,
                    t.trade_name, t.dgt_trade_code, t.duration_months, g.shift_id, s.shift_name,
                    b.academic_year_id, y.year_code, b.batch_type
             FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             JOIN academic_years y ON y.id = b.academic_year_id
             WHERE b.institute_id = ? ORDER BY y.starts_on DESC, t.trade_name, b.batch_code"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createBatch(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'itsu_register_id' => ['required' => true, 'type' => 'integer', 'min' => 1, 'label' => 'ITSU registration'],
            'academic_year_id' => ['required' => true, 'type' => 'integer', 'min' => 1, 'label' => 'Academic Year'],
            'batch_code' => ['required' => true, 'type' => 'string', 'max' => 50, 'label' => 'Batch code'],
            'batch_type' => ['type' => 'string', 'values' => ['REGULAR', 'BATCH_I', 'BATCH_II'], 'label' => 'Batch type'],
            'status' => ['type' => 'string', 'values' => ['PLANNED', 'ACTIVE'], 'label' => 'Status'],
        ]);
        $itsuId = filter_var($body['itsu_register_id'] ?? null, FILTER_VALIDATE_INT);
        $yearId = filter_var($body['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
        $code = trim((string) ($body['batch_code'] ?? ''));
        $type = $body['batch_type'] ?? 'REGULAR';
        $status = $body['status'] ?? 'PLANNED';
        if (!$itsuId || !$yearId || $code === '' || strlen($code) > 50
            || !in_array($type, ['REGULAR','BATCH_I','BATCH_II'], true)
            || !in_array($status, ['PLANNED','ACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Batch details are invalid.', 422);
        }
        $pdo = $this->db;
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
            ApiResponse::error('ITSU_NOT_FOUND', 'The selected ITSU is not active in this institute.', 422);
        }
        $expected = (int) $duration <= 6 ? ['BATCH_I','BATCH_II'] : ['REGULAR'];
        if (!in_array($type, $expected, true)) {
            ApiResponse::error('INVALID_BATCH_TYPE', 'Batch type does not match the CTS trade duration.', 422);
        }
        $year = $pdo->prepare('SELECT id FROM academic_years WHERE id = ?');
        $year->execute([$yearId]);
        if (!$year->fetchColumn()) {
            ApiResponse::error('ACADEMIC_YEAR_NOT_FOUND', 'The selected Academic Year does not exist.', 422);
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO batches (institute_id, itsu_register_id, academic_year_id, batch_code, batch_type, status)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$instituteId, $itsuId, $yearId, $code, $type, $status]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('BATCH_CODE_EXISTS', 'This batch code already exists in the institute.', 409);
            }
            throw $error;
        }
        ApiResponse::json(['id' => (int) $pdo->lastInsertId()], 201);
    }

    public function updateBatchStatus(array $session, int $instituteId, int $batchId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        $status = $this->validatedBody()['status'] ?? null;
        if (!in_array($status, ['ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose ACTIVE, COMPLETED or CANCELLED.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare('SELECT status FROM batches WHERE id = ? AND institute_id = ? FOR UPDATE');
            $query->execute([$batchId, $instituteId]);
            $current = $query->fetchColumn();
            if ($current === false) {
                $pdo->rollBack();
                ApiResponse::error('BATCH_NOT_FOUND', 'Batch was not found in this institute.', 404);
            }
            if ($current === $status) {
                $pdo->commit();
                ApiResponse::json(['ok' => true, 'status' => $status, 'no_change' => true]);
            }

            $allowed = match ($current) {
                'PLANNED' => ['ACTIVE', 'CANCELLED'],
                'ACTIVE' => ['COMPLETED', 'CANCELLED'],
                default => [],
            };
            if (!in_array($status, $allowed, true)) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_BATCH_TRANSITION', 'This batch status cannot transition to the requested status.', 409);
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

    public function admissions(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $stmt = $this->db->prepare(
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
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function enrollments(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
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
        ApiResponse::json(['data' => $stmt->fetchAll()]);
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
            $this->audit((int) $session['user_id'], null, $instituteId, 'ENROLLMENT_' . $status, 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => $status]);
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
        if (!$batchId || !is_string($srnValue) || !is_string($sessionCodeValue)
            || !is_string($admittedOn) || !is_string($traineeType) || !is_bool($dual)) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
        }

        $srn = strtoupper(trim($srnValue));
        $sessionCode = trim($sessionCodeValue);
        $srnLength = Text::length($srn);
        $sessionCodeLength = Text::length($sessionCode);
        if (!preg_match('/^[A-Za-z0-9]+$/', $srn) || $srnLength === false || $srnLength > 30
            || $sessionCode === '' || $sessionCodeLength === false || $sessionCodeLength > 15
            || !DateValue::isValid($admittedOn) || !in_array($traineeType, ['PRIVATE','TRAINEE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
        }

        $names = [];
        foreach (['full_name' => 99, 'father_guardian_name' => 99, 'mother_name' => 99] as $field => $maxLength) {
            $value = $student[$field];
            if (!is_string($value)) {
                ApiResponse::error('VALIDATION_FAILED', 'Student names must be text.', 422);
            }
            $value = trim($value);
            $length = Text::length($value);
            if ($value === '' || $length === false || $length > $maxLength) {
                ApiResponse::error('VALIDATION_FAILED', 'Student names are required and must fit the allowed length.', 422);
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
        if (!preg_match('/^[0-9]{10}$/', $mobile) || $emailLength === false || $emailLength > 254
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !in_array($gender, ['MALE','FEMALE','OTHERS'], true)
            || !in_array($category, ['GENERAL','OBC','SC','ST'], true)
            || !in_array($qualification, ['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE'], true)
            || !is_bool($hasDisability) || !is_bool($ews) || !DateValue::isValid($dob) || $dob > $admittedOn) {
            ApiResponse::error('VALIDATION_FAILED', 'Student details are invalid.', 422);
        }

        $uid = $student['uid_number'] ?? null;
        if ($uid !== null && (!is_string($uid) || !preg_match('/^[1-9][0-9]{11}$/', $uid))) {
            ApiResponse::error('VALIDATION_FAILED', 'UID must be 12 digits and cannot start with zero.', 422);
        }
        $pwdCategory = $student['pwd_category'] ?? null;
        if (($hasDisability === false && $pwdCategory !== null)
            || ($hasDisability === true && !in_array($pwdCategory, ['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'], true))) {
            ApiResponse::error('VALIDATION_FAILED', 'Disability category does not match the disability answer.', 422);
        }

        return [
            'batch_id' => (int) $batchId,
            'state_registration_number' => $srn,
            'dgt_session_code' => $sessionCode,
            'admitted_on' => $admittedOn,
            'trainee_type' => $traineeType,
            'is_dual_mode' => $dual,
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
                'has_disability' => $hasDisability,
                'pwd_category' => $pwdCategory,
                'economically_weaker_section' => $ews,
            ],
        ];
    }

    public function createAdmission(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $admission = $this->validateAdmissionPayload($this->validatedBody());
        $batchId = $admission['batch_id'];
        $srn = $admission['state_registration_number'];
        $sessionCode = $admission['dgt_session_code'];
        $admittedOn = $admission['admitted_on'];
        $traineeType = $admission['trainee_type'];
        $dual = $admission['is_dual_mode'];
        $student = $admission['student'];
        // Explicit reuse prevents treating a returning trainee as a new identity.
        // Never infer identity solely from shared mobile numbers, email or names.
        $reuseId = $this->request->body()['reuse_student_id'] ?? null;
        if ($reuseId !== null) {
            $reuseId = filter_var($reuseId, FILTER_VALIDATE_INT);
            if ($reuseId === false || $reuseId < 1) {
                ApiResponse::error('VALIDATION_FAILED', 'Existing trainee ID must be a positive integer.', 422);
            }
        }

        $pdo = $this->db;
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
                ApiResponse::error('BATCH_NOT_FOUND', 'The selected batch is not available in this institute.', 422);
            }
            $courseYearPlan = $pdo->prepare(
                'SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ?
                 AND course_year = 1 AND academic_year_id = ?'
            );
            $courseYearPlan->execute([$instituteId, $batchId, $batchRow['academic_year_id']]);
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
                $canonical = [
                    'full_name', 'mobile_number', 'uid_number', 'gender', 'date_of_birth',
                    'father_guardian_name', 'mother_name', 'email', 'category', 'highest_qualification',
                    'has_disability', 'pwd_category', 'economically_weaker_section'
                ];
                foreach ($canonical as $field) {
                    $submitted = $student[$field];
                    if (in_array($field, ['has_disability', 'economically_weaker_section'], true)) {
                        if ((int) $submitted !== (int) $existing[$field]) {
                            $pdo->rollBack();
                            ApiResponse::error('STUDENT_DETAILS_MISMATCH', 'Existing trainee details must match the submitted record.', 409);
                        }
                    } elseif ((string) ($submitted ?? '') !== (string) ($existing[$field] ?? '')) {
                        $pdo->rollBack();
                        ApiResponse::error('STUDENT_DETAILS_MISMATCH', 'Existing trainee details must match the submitted record.', 409);
                    }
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
                     pwd_category, economically_weaker_section)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insertStudent->execute([
                    $instituteId, $student['full_name'], $student['mobile_number'], $student['uid_number'], $student['gender'],
                    $student['date_of_birth'], $student['father_guardian_name'],
                    $student['mother_name'], $student['email'], $student['category'], $student['highest_qualification'],
                    (int) $student['has_disability'], $student['pwd_category'], (int) $student['economically_weaker_section'],
                ]);
                $studentId = (int) $pdo->lastInsertId();
            }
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
            $history = $pdo->prepare(
                "INSERT INTO admission_review_history (admission_id, from_status, to_status, actor_user_id)
                 VALUES (?, NULL, 'PENDING', ?)"
            );
            $history->execute([$admissionId, $session['user_id']]);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('ADMISSION_DUPLICATE', 'A student or registration value already exists.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $admissionId, 'student_id' => $studentId, 'admission_status' => 'PENDING'], 201);
    }

    public function admissionDecision(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $body = $this->validatedBody();
        $decision = $body['decision'] ?? '';
        $noteValue = $body['decision_note'] ?? null;
        $prnValue = $body['prn'] ?? null;
        if (!is_string($decision) || ($noteValue !== null && !is_string($noteValue))
            || ($prnValue !== null && !is_string($prnValue))) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission decision details are invalid.', 422);
        }
        $note = $noteValue === null ? null : trim($noteValue);
        $prn = $prnValue === null ? null : trim($prnValue);
        $noteLength = $note === null ? null : Text::length($note);
        $prnLength = $prn === null ? null : Text::length($prn);
        if (!in_array($decision, ['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED'], true)
            || ($note !== null && ($noteLength === false || $noteLength > 500))
            || ($decision === 'CORRECTION_REQUIRED' && ($note === null || $note === ''))
            || ($decision === 'APPROVED' && ($prn === null || $prn === '' || $prnLength === false || $prnLength > 30))) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission decision details are invalid.', 422);
        }

        $pdo = $this->db;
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
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            $canDecideFromCurrent = $admission['admission_status'] === 'PENDING'
                || ($admission['admission_status'] === 'CORRECTION_REQUIRED'
                    && in_array($decision, ['WITHDRAWN','CANCELLED'], true));
            if (!$canDecideFromCurrent) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_ADMISSION_TRANSITION', 'This admission cannot receive the requested decision from its current status.', 409);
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
                'SELECT a.admission_status, a.student_id, a.batch_id, g.is_dst_affiliated
                 FROM admissions a
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 WHERE a.id = ? AND a.institute_id = ? FOR UPDATE'
            );
            $query->execute([$admissionId, $instituteId]);
            $current = $query->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            if ($current['admission_status'] !== 'CORRECTION_REQUIRED') {
                $pdo->rollBack();
                ApiResponse::error('INVALID_ADMISSION_TRANSITION', 'Only an admission requiring correction can be resubmitted.', 409);
            }
            if ((int) $current['batch_id'] !== $admission['batch_id']) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_BATCH_IMMUTABLE', 'The original admission batch cannot be changed.', 409);
            }
            if ((int) $current['is_dst_affiliated'] !== (int) $admission['is_dual_mode']) {
                $pdo->rollBack();
                ApiResponse::error('DUAL_MODE_MISMATCH', 'Dual Mode must match the ITSU DST affiliation.', 422);
            }

            $student = $admission['student'];
            $updateStudent = $pdo->prepare(
                'UPDATE students SET full_name = ?, mobile_number = ?, uid_number = ?, gender = ?, date_of_birth = ?,
                        father_guardian_name = ?, mother_name = ?, email = ?, category = ?, highest_qualification = ?,
                        has_disability = ?, pwd_category = ?, economically_weaker_section = ?
                 WHERE id = ? AND institute_id = ?'
            );
            $updateStudent->execute([
                $student['full_name'], $student['mobile_number'], $student['uid_number'], $student['gender'],
                $student['date_of_birth'], $student['father_guardian_name'], $student['mother_name'], $student['email'],
                $student['category'], $student['highest_qualification'], (int) $student['has_disability'],
                $student['pwd_category'], (int) $student['economically_weaker_section'],
                $current['student_id'], $instituteId,
            ]);

            $updateAdmission = $pdo->prepare(
                "UPDATE admissions SET state_registration_number = ?, dgt_session_code = ?, admitted_on = ?,
                        trainee_type = ?, is_dual_mode = ?, admission_status = 'PENDING',
                        verification_status = 'PENDING', prn = NULL, decision_on = NULL, decision_note = NULL
                 WHERE id = ? AND institute_id = ? AND admission_status = 'CORRECTION_REQUIRED'"
            );
            $updateAdmission->execute([
                $admission['state_registration_number'], $admission['dgt_session_code'], $admission['admitted_on'],
                $admission['trainee_type'], (int) $admission['is_dual_mode'], $admissionId, $instituteId,
            ]);
            if ($updateAdmission->rowCount() !== 1) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_TRANSITION_CONFLICT', 'Admission changed before resubmission was saved.', 409);
            }

            $history = $pdo->prepare(
                "INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                 VALUES (?, 'CORRECTION_REQUIRED', 'PENDING', ?, ?)"
            );
            $history->execute([$admissionId, $note, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_RESUBMITTED', 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('ADMISSION_DUPLICATE', 'A student or registration value already exists.', 409);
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
                    u.display_name AS actor_name
             FROM admission_review_history h
             JOIN admissions a ON a.id = h.admission_id
             JOIN users u ON u.id = h.actor_user_id
             WHERE h.admission_id = ? AND a.institute_id = ?
             ORDER BY h.occurred_at, h.id'
        );
        $stmt->execute([$admissionId, $instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function batchCourseYears(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            'SELECT cy.id, cy.batch_id, b.batch_code, cy.course_year, cy.academic_year_id,
                    y.year_code AS academic_year, cy.planning_status,
                    cy.training_start_date, cy.expected_end_date
             FROM batch_course_years cy
             JOIN batches b ON b.id = cy.batch_id AND b.institute_id = cy.institute_id
             JOIN academic_years y ON y.id = cy.academic_year_id
             WHERE cy.institute_id = ? ORDER BY b.batch_code, cy.course_year'
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createBatchCourseYear(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        $body = $this->validatedBody();
        $batchId = filter_var($body['batch_id'] ?? null, FILTER_VALIDATE_INT);
        $courseYear = filter_var($body['course_year'] ?? null, FILTER_VALIDATE_INT);
        $academicYearId = filter_var($body['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
        $status = $body['planning_status'] ?? 'PLANNED';
        $start = $body['training_start_date'] ?? null;
        $end = $body['expected_end_date'] ?? null;
        if (!$batchId || !in_array($courseYear, [1, 2], true) || !$academicYearId
            || !in_array($status, ['PLANNED','CONFIRMED','COMPLETED'], true)
            || ($start !== null && !DateValue::isValid($start)) || ($end !== null && !DateValue::isValid($end))
            || (($start === null) !== ($end === null))
            || ($start !== null && $end < $start)
            || ($status !== 'PLANNED' && ($start === null || $end === null))) {
            ApiResponse::error('VALIDATION_FAILED', 'Course Year plan details are invalid.', 422);
        }

        $pdo = $this->db;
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
        if (!$context) ApiResponse::error('BATCH_NOT_FOUND', 'Batch was not found in this institute.', 404);
        if ($courseYear === 2 && (int) $context['duration_months'] <= 12) {
            ApiResponse::error('COURSE_YEAR_NOT_ALLOWED', 'Only a two-year trade can have Course Year 2.', 422);
        }

        $academicYear = $pdo->prepare('SELECT year_code FROM academic_years WHERE id = ?');
        $academicYear->execute([$academicYearId]);
        $yearCode = $academicYear->fetchColumn();
        if (!$yearCode) ApiResponse::error('ACADEMIC_YEAR_NOT_FOUND', 'Academic Year was not found.', 422);
        if ($courseYear === 1 && (int) $academicYearId !== (int) $context['academic_year_id']) {
            ApiResponse::error('COURSE_YEAR_ACADEMIC_YEAR_INVALID', 'Course Year 1 must use the batch admission Academic Year.', 422);
        }
        if ($courseYear === 2) {
            $firstYear = $pdo->prepare(
                'SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 1'
            );
            $firstYear->execute([$instituteId, $batchId]);
            if (!$firstYear->fetchColumn()) {
                ApiResponse::error('COURSE_YEAR_ONE_REQUIRED', 'Create Course Year 1 before planning Course Year 2.', 409);
            }
            $first = [];
            $second = [];
            if (!preg_match('/^([0-9]{4})-([0-9]{4})$/', $context['admission_year'], $first)
                || !preg_match('/^([0-9]{4})-([0-9]{4})$/', $yearCode, $second)
                || (int) $first[2] !== (int) $second[1]
                || (int) $second[2] !== (int) $second[1] + 1) {
                ApiResponse::error('COURSE_YEAR_ACADEMIC_YEAR_INVALID', 'Course Year 2 must use the next consecutive Academic Year.', 422);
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
                ApiResponse::error('COURSE_YEAR_EXISTS', 'This batch already has a record for that Course Year.', 409);
            }
            throw $error;
        }
        ApiResponse::json(['id' => (int) $pdo->lastInsertId()], 201);
    }

    public function updateBatchCourseYearDates(array $session, int $instituteId, int $courseYearId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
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
            $query = $pdo->prepare(
                'SELECT training_start_date, expected_end_date, planning_status
                 FROM batch_course_years WHERE id = ? AND institute_id = ? FOR UPDATE'
            );
            $query->execute([$courseYearId, $instituteId]);
            $current = $query->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_NOT_FOUND', 'Course Year was not found in this institute.', 404);
            }
            $newStatus = $status ?? $current['planning_status'];
            if ($start === null && $newStatus !== 'PLANNED') {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_DATES_REQUIRED', 'Confirmed and completed Course Years need training dates.', 422);
            }
            if ($start === $current['training_start_date'] && $end === $current['expected_end_date']
                && $newStatus === $current['planning_status']) {
                $pdo->commit();
                ApiResponse::json(['ok' => true, 'no_change' => true]);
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
        ApiResponse::json(['ok' => true]);
    }

    public function batchCourseYearDateHistory(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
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
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function academicAdmissionRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-years$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->batchCourseYears($session, (int) $m[1]);
            if ($method === 'POST') $this->createBatchCourseYear($session, (int) $m[1]);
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
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->enrollments($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/batches/([1-9][0-9]*)/status$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'POST') $this->updateBatchStatus($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/status$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->enrollmentStatus($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(academic-years|batches|admissions)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $instituteId = (int) $m[1];
            if ($m[2] === 'academic-years') {
                if ($method === 'GET') $this->academicYears($session, $instituteId);
                if ($method === 'POST') $this->createAcademicYear($session, $instituteId);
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
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/resubmit$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->resubmitAdmission($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->admissionReviewHistory($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
