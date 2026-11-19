<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function api_exam_list(array $session, int $instituteId, int $enrollmentId): never
{
    api_authorize_institute($session, $instituteId, 'examination.view');
    $pdo = api_db();
    $owner = $pdo->prepare("SELECT id FROM enrollments WHERE id = ? AND institute_id = ?");
    $owner->execute([$enrollmentId, $instituteId]);
    if (!$owner->fetchColumn()) api_error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found.', 404);

    $attempts = $pdo->prepare(
        'SELECT id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, remarks
         FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ?
         ORDER BY course_year, attempt_number'
    );
    $attempts->execute([$instituteId, $enrollmentId]);
    $results = $pdo->prepare(
        'SELECT r.id, r.exam_attempt_id, r.subject_name, r.maximum_marks, r.marks_obtained, r.result_status
         FROM student_exam_subject_results r JOIN student_exam_attempts a
           ON a.id = r.exam_attempt_id AND a.institute_id = r.institute_id
         WHERE r.institute_id = ? AND a.enrollment_id = ?
         ORDER BY a.course_year, a.attempt_number, r.subject_name'
    );
    $results->execute([$instituteId, $enrollmentId]);
    $cert = $pdo->prepare(
        'SELECT id, certificate_type, issue_status, certificate_number, issued_on, remarks
         FROM student_certificates WHERE institute_id = ? AND enrollment_id = ?'
    );
    $cert->execute([$instituteId, $enrollmentId]);
    $corrections = $pdo->prepare(
        'SELECT c.id, c.exam_attempt_id, c.before_snapshot, c.after_snapshot, c.reason, c.corrected_by, c.corrected_at
         FROM student_exam_result_corrections c
         JOIN student_exam_attempts a ON a.id = c.exam_attempt_id AND a.institute_id = c.institute_id
         WHERE c.institute_id = ? AND a.enrollment_id = ?
         ORDER BY c.corrected_at DESC, c.id DESC'
    );
    $corrections->execute([$instituteId, $enrollmentId]);
    api_json(['attempts' => $attempts->fetchAll(), 'subjects' => $results->fetchAll(), 'corrections' => $corrections->fetchAll(), 'certificate' => $cert->fetch() ?: null]);
}

function api_exam_registry(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'examination.view');
    $stmt = api_db()->prepare(
        'SELECT a.id, a.enrollment_id, e.status AS enrollment_status, st.full_name, a.course_year, a.attempt_number,
                a.attempt_type, a.result_status, a.exam_date, a.result_declared_on,
                r.id AS subject_result_id, r.subject_name, r.maximum_marks, r.marks_obtained, r.result_status AS subject_result
         FROM student_exam_attempts a
         JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
         JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
         LEFT JOIN student_exam_subject_results r
           ON r.exam_attempt_id = a.id AND r.institute_id = a.institute_id
         WHERE a.institute_id = ?
         ORDER BY st.full_name, a.course_year, a.attempt_number, r.subject_name'
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_certificate_registry(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'examination.view');
    $stmt = api_db()->prepare(
        'SELECT c.id, c.enrollment_id, st.full_name, c.certificate_type,
                c.issue_status, c.certificate_number, c.issued_on, c.remarks
         FROM student_certificates c
         JOIN enrollments e ON e.id = c.enrollment_id AND e.institute_id = c.institute_id
         JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
         WHERE c.institute_id = ? ORDER BY st.full_name, c.id'
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_create_exam_attempt(array $session, int $instituteId, int $enrollmentId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'examination.manage');
    $body = api_body();
    $courseYear = filter_var($body['course_year'] ?? null, FILTER_VALIDATE_INT);
    $examDate = $body['exam_date'] ?? null;
    $remarks = isset($body['remarks']) ? trim((string) $body['remarks']) : null;
    $subjects = $body['subjects'] ?? null;
    if (!in_array($courseYear, [1,2], true) || ($examDate !== null && !api_valid_date($examDate))
        || ($remarks !== null && strlen($remarks) > 500) || !is_array($subjects) || count($subjects) < 1) {
        api_error('VALIDATION_FAILED', 'Exam attempt details are invalid.', 422);
    }
    $overall = $body['result_status'] ?? 'PENDING';
    $declared = $body['result_declared_on'] ?? null;
    if (!in_array($overall, ['PENDING','PASS','FAIL','ABSENT'], true)
        || ($overall === 'PENDING' && $declared !== null)
        || ($overall !== 'PENDING' && !api_valid_date($declared))) {
        api_error('VALIDATION_FAILED', 'Exam result status and declaration date do not match.', 422);
    }

    $aggregate = 'PASS';
    $subjectNames = [];
    foreach ($subjects as $subject) {
        if (!is_array($subject) || !isset($subject['subject_name']) || !is_string($subject['subject_name'])
            || trim($subject['subject_name']) === '' || strlen($subject['subject_name']) > 150
            || !in_array($subject['result_status'] ?? null, ['PENDING','PASS','FAIL','ABSENT'], true)) {
            api_error('VALIDATION_FAILED', 'Subject result details are invalid.', 422);
        }
        $subjectKey = strtolower(trim($subject['subject_name']));
        if (isset($subjectNames[$subjectKey])) {
            api_error('DUPLICATE_SUBJECT_RESULT', 'A subject can be recorded only once per attempt.', 422);
        }
        $subjectNames[$subjectKey] = true;
        if (($subject['result_status'] ?? '') === 'PENDING') $aggregate = 'PENDING';
        if (($subject['result_status'] ?? '') === 'FAIL' && $aggregate !== 'PENDING') $aggregate = 'FAIL';
        if (($subject['result_status'] ?? '') === 'ABSENT' && $aggregate === 'PASS') $aggregate = 'ABSENT';
        foreach (['maximum_marks','marks_obtained'] as $field) {
            if (isset($subject[$field]) && (!is_numeric($subject[$field]) || (float) $subject[$field] < 0)) {
                api_error('VALIDATION_FAILED', 'Subject marks must be nonnegative numbers.', 422);
            }
        }
        if (isset($subject['maximum_marks'], $subject['marks_obtained'])
            && (float) $subject['marks_obtained'] > (float) $subject['maximum_marks']) {
            api_error('VALIDATION_FAILED', 'Obtained marks cannot exceed maximum marks.', 422);
        }
        if (($subject['result_status'] ?? '') === 'ABSENT' && isset($subject['marks_obtained'])) {
            api_error('VALIDATION_FAILED', 'Absent subjects cannot have obtained marks.', 422);
        }
    }
    if ($overall !== $aggregate) {
        api_error('RESULT_MISMATCH', 'Overall result must match the recorded subject outcomes.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $context = $pdo->prepare(
            "SELECT e.id, b.id AS batch_id, t.duration_months FROM enrollments e
             JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
             JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             WHERE e.id = ? AND e.institute_id = ? AND e.status = 'ACTIVE'
               AND ad.admission_status = 'APPROVED' FOR UPDATE"
        );
        $context->execute([$enrollmentId, $instituteId]);
        $row = $context->fetch();
        if (!$row || ($courseYear === 2 && (int) $row['duration_months'] <= 12)) {
            $pdo->rollBack();
            api_error('ENROLLMENT_OR_YEAR_INVALID', 'Approved enrollment or Course Year was not found.', 422);
        }
        $plan = $pdo->prepare(
            'SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = ?'
        );
        $plan->execute([$instituteId, $row['batch_id'], $courseYear]);
        if (!$plan->fetchColumn()) {
            $pdo->rollBack();
            api_error('COURSE_YEAR_PLAN_REQUIRED', 'Create the batch Course Year plan before recording exam results.', 422);
        }

        $last = $pdo->prepare(
            'SELECT id, attempt_number, result_status FROM student_exam_attempts
             WHERE institute_id = ? AND enrollment_id = ? AND course_year = ?
             ORDER BY attempt_number DESC LIMIT 1 FOR UPDATE'
        );
        $last->execute([$instituteId, $enrollmentId, $courseYear]);
        $prior = $last->fetch();
        $attemptNumber = $prior ? (int) $prior['attempt_number'] + 1 : 1;
        if ($prior && !in_array($prior['result_status'], ['FAIL','ABSENT'], true)) {
            $pdo->rollBack();
            api_error('SUPPLEMENTARY_NOT_ALLOWED', 'A supplementary attempt requires a prior failed or absent attempt.', 409);
        }
        if ($prior) {
            $failedQuery = $pdo->prepare("SELECT subject_name FROM student_exam_subject_results WHERE institute_id=? AND exam_attempt_id=? AND result_status IN ('FAIL','ABSENT')");
            $failedQuery->execute([$instituteId,$prior['id']]);
            $eligibleSubjects = array_map(
                static fn(array $subject): string => strtolower(trim($subject['subject_name'])),
                $failedQuery->fetchAll()
            );
            $requestedSubjects = array_keys($subjectNames);
            sort($eligibleSubjects);
            sort($requestedSubjects);
            if (!$eligibleSubjects || $requestedSubjects !== $eligibleSubjects) {
                $pdo->rollBack();
                api_error('SUPPLEMENTARY_SUBJECT_INVALID', 'A supplementary attempt must include every subject still failed or absent from the previous attempt, and no other subjects.', 422);
            }
        }
        $type = $attemptNumber === 1 ? 'MAIN' : 'SUPPLEMENTARY';
        $insert = $pdo->prepare(
            'INSERT INTO student_exam_attempts
             (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, remarks, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([$instituteId, $enrollmentId, $courseYear, $attemptNumber, $type, $overall, $examDate, $declared, $remarks, $session['user_id']]);
        $attemptId = (int) $pdo->lastInsertId();

        $insertSubject = $pdo->prepare(
            'INSERT INTO student_exam_subject_results
             (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($subjects as $subject) {
            $insertSubject->execute([
                $instituteId, $attemptId, trim($subject['subject_name']),
                $subject['maximum_marks'] ?? null, $subject['marks_obtained'] ?? null,
                $subject['result_status'],
            ]);
        }
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((string) $error->getCode() === '23000') {
            api_error('EXAM_ATTEMPT_EXISTS', 'This exam attempt conflicts with an existing record.', 409);
        }
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['id' => $attemptId, 'attempt_number' => $attemptNumber, 'attempt_type' => $type, 'result_status' => $overall], 201);
}

function api_correct_exam_subject_result(array $session, int $instituteId, int $enrollmentId, int $attemptId, int $subjectResultId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'examination.manage');
    $body = api_body();
    $reason = trim((string) ($body['reason'] ?? ''));
    $status = $body['result_status'] ?? '';
    $declared = $body['result_declared_on'] ?? null;
    $maximum = $body['maximum_marks'] ?? null;
    $marks = $body['marks_obtained'] ?? null;
    if ($reason === '' || strlen($reason) > 500
        || !in_array($status, ['PENDING','PASS','FAIL','ABSENT'], true)
        || ($maximum !== null && (!is_numeric($maximum) || (float) $maximum < 0))
        || ($marks !== null && (!is_numeric($marks) || (float) $marks < 0))
        || ($maximum !== null && $marks !== null && (float) $marks > (float) $maximum)
        || ($status === 'ABSENT' && $marks !== null)) {
        api_error('VALIDATION_FAILED', 'Correction details and a reason are required.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $enrollmentQuery = $pdo->prepare(
            'SELECT status FROM enrollments WHERE id = ? AND institute_id = ? FOR UPDATE'
        );
        $enrollmentQuery->execute([$enrollmentId, $instituteId]);
        if ($enrollmentQuery->fetchColumn() !== 'ACTIVE') {
            $pdo->rollBack();
            api_error('EXAM_CORRECTION_UNAVAILABLE', 'Only an active enrollment can be corrected.', 409);
        }
        $attemptQuery = $pdo->prepare(
            'SELECT id, course_year, result_status, result_declared_on
             FROM student_exam_attempts
             WHERE id = ? AND institute_id = ? AND enrollment_id = ? FOR UPDATE'
        );
        $attemptQuery->execute([$attemptId, $instituteId, $enrollmentId]);
        $attempt = $attemptQuery->fetch();
        if (!$attempt) {
            $pdo->rollBack();
            api_error('EXAM_ATTEMPT_NOT_FOUND', 'Exam attempt was not found.', 404);
        }

        $latest = $pdo->prepare(
            'SELECT id FROM student_exam_attempts
             WHERE institute_id = ? AND enrollment_id = ? AND course_year = ?
             ORDER BY attempt_number DESC LIMIT 1 FOR UPDATE'
        );
        $latest->execute([$instituteId, $enrollmentId, $attempt['course_year']]);
        if ((int) $latest->fetchColumn() !== $attemptId) {
            $pdo->rollBack();
            api_error('EXAM_CORRECTION_NOT_LATEST', 'Only the latest attempt can be corrected.', 409);
        }
        $issued = $pdo->prepare(
            "SELECT id FROM student_certificates
             WHERE institute_id = ? AND enrollment_id = ? AND issue_status = 'ISSUED' LIMIT 1"
        );
        $issued->execute([$instituteId, $enrollmentId]);
        if ($issued->fetchColumn()) {
            $pdo->rollBack();
            api_error('EXAM_CORRECTION_CERTIFICATE_ISSUED', 'Results cannot be changed after certificate issue.', 409);
        }

        $subjectsQuery = $pdo->prepare(
            'SELECT id, subject_name, maximum_marks, marks_obtained, result_status
             FROM student_exam_subject_results
             WHERE institute_id = ? AND exam_attempt_id = ? ORDER BY id FOR UPDATE'
        );
        $subjectsQuery->execute([$instituteId, $attemptId]);
        $subjects = $subjectsQuery->fetchAll();
        $index = null;
        foreach ($subjects as $i => $subject) {
            if ((int) $subject['id'] === $subjectResultId) $index = $i;
        }
        if ($index === null) {
            $pdo->rollBack();
            api_error('EXAM_SUBJECT_NOT_FOUND', 'Subject result was not found for this attempt.', 404);
        }

        $before = [
            'attempt' => ['result_status' => $attempt['result_status'], 'result_declared_on' => $attempt['result_declared_on']],
            'subjects' => $subjects,
        ];
        $subjects[$index]['maximum_marks'] = $maximum;
        $subjects[$index]['marks_obtained'] = $marks;
        $subjects[$index]['result_status'] = $status;

        $aggregate = 'PASS';
        foreach ($subjects as $subject) {
            if ($subject['result_status'] === 'PENDING') $aggregate = 'PENDING';
            if ($subject['result_status'] === 'FAIL' && $aggregate !== 'PENDING') $aggregate = 'FAIL';
            if ($subject['result_status'] === 'ABSENT' && $aggregate === 'PASS') $aggregate = 'ABSENT';
        }
        if (($aggregate === 'PENDING' && $declared !== null)
            || ($aggregate !== 'PENDING' && !api_valid_date($declared))) {
            $pdo->rollBack();
            api_error('RESULT_DATE_MISMATCH', 'A pending result must not have a declaration date; a decided result requires one.', 422);
        }

        $after = [
            'attempt' => ['result_status' => $aggregate, 'result_declared_on' => $declared],
            'subjects' => $subjects,
        ];
        $pdo->prepare(
            "UPDATE student_exam_subject_results
             SET maximum_marks = ?, marks_obtained = ?, result_status = ?
             WHERE id = ? AND institute_id = ? AND exam_attempt_id = ?"
        )->execute([$maximum, $marks, $status, $subjectResultId, $instituteId, $attemptId]);
        $pdo->prepare(
            'UPDATE student_exam_attempts SET result_status = ?, result_declared_on = ?
             WHERE id = ? AND institute_id = ? AND enrollment_id = ?'
        )->execute([$aggregate, $declared, $attemptId, $instituteId, $enrollmentId]);
        $pdo->prepare(
            'INSERT INTO student_exam_result_corrections
             (institute_id, exam_attempt_id, before_snapshot, after_snapshot, reason, corrected_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $instituteId, $attemptId,
            json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $reason, $session['user_id'],
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['ok' => true, 'result_status' => $aggregate]);
}

function api_create_certificate_record(array $session, int $instituteId, int $enrollmentId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'examination.manage');
    $body = api_body();
    $remarks = isset($body['remarks']) ? trim((string) $body['remarks']) : null;
    if ($remarks !== null && strlen($remarks) > 500) api_error('VALIDATION_FAILED', 'Certificate remarks are too long.', 422);
    $check = api_db()->prepare("SELECT id FROM enrollments WHERE id=? AND institute_id=? AND status IN ('ACTIVE','COMPLETED')");
    $check->execute([$enrollmentId,$instituteId]);
    if (!$check->fetchColumn()) api_error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found.', 404);
    try {
        $stmt=api_db()->prepare("INSERT INTO student_certificates (institute_id,enrollment_id,issue_status,remarks,recorded_by) VALUES (?,?,'NOT_ISSUED',?,?)");
        $stmt->execute([$instituteId,$enrollmentId,$remarks,$session['user_id']]);
    } catch(PDOException $error) {
        if ((string)$error->getCode()==='23000') api_error('CERTIFICATE_EXISTS','Certificate record already exists.',409);
        throw $error;
    }
    api_json(['id'=>(int)api_db()->lastInsertId(),'issue_status'=>'NOT_ISSUED'],201);
}

function api_issue_certificate(array $session, int $instituteId, int $enrollmentId): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, 'certificate.issue');
    $body = api_body();
    $number = trim((string) ($body['certificate_number'] ?? ''));
    $date = $body['issued_on'] ?? '';
    $remarks = isset($body['remarks']) ? trim((string) $body['remarks']) : null;
    if ($number === '' || strlen($number) > 100 || !api_valid_date($date)
        || ($remarks !== null && strlen($remarks) > 500)) {
        api_error('VALIDATION_FAILED', 'Certificate issue details are invalid.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $enrollment = $pdo->prepare(
            "SELECT e.id, t.duration_months FROM enrollments e
             JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
             JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             WHERE e.id = ? AND e.institute_id = ? AND e.status IN ('ACTIVE','COMPLETED')
               AND ad.admission_status = 'APPROVED' FOR UPDATE"
        );
        $enrollment->execute([$enrollmentId, $instituteId]);
        $row = $enrollment->fetch();
        if (!$row) {
            $pdo->rollBack();
            api_error('ENROLLMENT_NOT_FOUND', 'Approved enrollment was not found.', 404);
        }
        $years = (int) $row['duration_months'] > 12 ? [1,2] : [1];
        foreach ($years as $year) {
            $result = $pdo->prepare(
                'SELECT result_status FROM student_exam_attempts
                 WHERE institute_id = ? AND enrollment_id = ? AND course_year = ?
                 ORDER BY attempt_number DESC LIMIT 1'
            );
            $result->execute([$instituteId, $enrollmentId, $year]);
            if ($result->fetchColumn() !== 'PASS') {
                $pdo->rollBack();
                api_error('CERTIFICATE_NOT_ELIGIBLE', 'All required Course Years must have a passing result.', 409);
            }
        }
        $record = $pdo->prepare("SELECT id FROM student_certificates WHERE institute_id=? AND enrollment_id=? AND certificate_type='CTS_FINAL' AND issue_status='NOT_ISSUED' FOR UPDATE");
        $record->execute([$instituteId,$enrollmentId]);
        $certificateId = $record->fetchColumn();
        if (!$certificateId) {
            $pdo->rollBack();
            api_error('CERTIFICATE_RECORD_REQUIRED', 'Create the NOT_ISSUED certificate record before issuing it.', 409);
        }
        $save = $pdo->prepare("UPDATE student_certificates SET issue_status='ISSUED',certificate_number=?,issued_on=?,remarks=?,issued_by=? WHERE id=? AND institute_id=? AND issue_status='NOT_ISSUED'");
        $save->execute([$number,$date,$remarks,$session['user_id'],$certificateId,$instituteId]);
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((string) $error->getCode() === '23000') {
            api_error('CERTIFICATE_EXISTS', 'A final CTS certificate record already exists for this enrollment.', 409);
        }
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['id' => $certificateId, 'issue_status' => 'ISSUED'], 201);
}

function api_exam_routes(string $method, string $path, ?array $session): bool
{
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/(exam-records|certificate-records)$#', $path, $m) === 1 && $method === 'GET') {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        if ($m[2] === 'exam-records') api_exam_registry($session, (int) $m[1]);
        api_certificate_registry($session, (int) $m[1]);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/exams$#', $path, $m) === 1) {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        if ($method === 'GET') api_exam_list($session, (int) $m[1], (int) $m[2]);
        if ($method === 'POST') api_create_exam_attempt($session, (int) $m[1], (int) $m[2]);
        api_error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/exams/([1-9][0-9]*)/subjects/([1-9][0-9]*)/correction$#', $path, $m) === 1 && $method === 'POST') {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        api_correct_exam_subject_result($session, (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/certificate$#', $path, $m) === 1 && $method === 'POST') {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        api_create_certificate_record($session, (int) $m[1], (int) $m[2]);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/certificate/issue$#', $path, $m) === 1 && $method === 'POST') {
        if (!$session) api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        api_issue_certificate($session, (int) $m[1], (int) $m[2]);
    }
    return false;
}

