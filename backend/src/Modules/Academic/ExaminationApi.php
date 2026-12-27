<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class ExaminationApi extends ApiModule
{

    public function examList(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'examination.view');
        $pdo = $this->db;
        $owner = $pdo->prepare("SELECT id FROM enrollments WHERE id = ? AND institute_id = ?");
        $owner->execute([$enrollmentId, $instituteId]);
        if (!$owner->fetchColumn()) ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found.', 404);

        $attempts = $pdo->prepare(
            'SELECT id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, attendance_relaxation_reason, remarks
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
        ApiResponse::json(['attempts' => $attempts->fetchAll(), 'subjects' => $results->fetchAll(), 'corrections' => $corrections->fetchAll(), 'certificate' => $cert->fetch() ?: null]);
    }

    /** SQL condition: attempt %1$s has no later attempt for the same enrollment and course year. */
    private const LATEST_ATTEMPT = 'NOT EXISTS (SELECT 1 FROM student_exam_attempts later WHERE later.institute_id = %1$s.institute_id
        AND later.enrollment_id = %1$s.enrollment_id AND later.course_year = %1$s.course_year AND later.attempt_number > %1$s.attempt_number)';

    /** One page of paper results: ?limit=&offset=&q= (search) and ?batch_id=. */
    public function examRegistry(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'examination.view');
        [$where, $params] = $this->registerScope('a', $instituteId);
        $this->respondList(
            'SELECT a.id, a.enrollment_id, ad.application_number, e.status AS enrollment_status, st.full_name, ad.batch_id, b.batch_code, a.course_year, a.attempt_number,
                    a.attempt_type, a.result_status, a.exam_date, a.result_declared_on,
                    r.id AS subject_result_id, r.subject_name, r.maximum_marks, r.marks_obtained, r.result_status AS subject_result,
                    ' . sprintf(self::LATEST_ATTEMPT, 'a') . " AS is_latest_attempt,
                    EXISTS (SELECT 1 FROM student_certificates c WHERE c.institute_id = a.institute_id AND c.enrollment_id = a.enrollment_id
                            AND c.issue_status = 'ISSUED') AS certificate_issued",
            'FROM student_exam_attempts a
             JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
             JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
             JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
             JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
             LEFT JOIN student_exam_subject_results r
               ON r.exam_attempt_id = a.id AND r.institute_id = a.institute_id',
            $where, $params, 'st.full_name, a.enrollment_id, a.course_year, a.attempt_number, r.subject_name, r.id',
            ['st.full_name', 'b.batch_code', 'r.subject_name', 'r.result_status', 'a.result_status', 'a.attempt_type', 'ad.application_number'],
        );
    }

    /** One page of certificate records, with the facts the screen needs to say whether each one can be issued. */
    public function certificateRegistry(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'examination.view');
        [$where, $params] = $this->registerScope('c', $instituteId);
        $this->respondList(
            "SELECT c.id, c.enrollment_id, ad.application_number, st.full_name, ad.batch_id, b.batch_code, c.certificate_type,
                    c.issue_status, c.certificate_number, c.issued_on, c.remarks, c.draft_certificate_number, c.draft_issued_on,
                    e.status AS enrollment_status, IF(t.duration_months > 12, 2, 1) AS required_years,
                    (SELECT COUNT(*) FROM student_exam_attempts x WHERE x.institute_id = c.institute_id AND x.enrollment_id = c.enrollment_id
                       AND x.course_year <= IF(t.duration_months > 12, 2, 1) AND x.result_status = 'PASS'
                       AND " . sprintf(self::LATEST_ATTEMPT, 'x') . ') AS passed_years',
            'FROM student_certificates c
             JOIN enrollments e ON e.id = c.enrollment_id AND e.institute_id = c.institute_id
             JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
             JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
             JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id',
            $where, $params, 'st.full_name, c.id',
            ['st.full_name', 'b.batch_code', 'c.certificate_number', 'c.draft_certificate_number', 'c.issue_status', 'c.remarks', 'ad.application_number'],
        );
    }

    /** @return array{0: string, 1: list<int>} the institute, and the batch when ?batch_id= is given */
    private function registerScope(string $alias, int $instituteId): array
    {
        $batchId = $this->request->integerQuery('batch_id');
        return $batchId === null
            ? ["{$alias}.institute_id = ?", [$instituteId]]
            : ["{$alias}.institute_id = ? AND ad.batch_id = ?", [$instituteId, $batchId]];
    }

    /**
     * CTS assessment subjects and minimum pass percentage (DGT trade curriculum, e.g. Electrician CTS 2.0:
     * "The minimum pass percent for Trade Practical and Formative assessment is 60% & for all other subjects is 33%").
     */
    public const AITT_PASS_PERCENT = ['trade practical' => 60, 'formative assessment' => 60, 'trade theory' => 33,
        'employability skills' => 33, 'workshop calculation and science' => 33, 'engineering drawing' => 33];
    /**
     * Results every main attempt must carry. DGT holds one Trade Theory paper of 100 marks, which for engineering trades
     * includes Workshop Calculation and Science and Engineering Drawing (AITT guidelines of 20.06.2025, para 11, and of
     * July 2026, para 5d). Admission years whose AITT had these two as separate papers may still record them.
     */
    public const AITT_REQUIRED_SUBJECTS = ['trade practical', 'formative assessment', 'trade theory', 'employability skills'];

    /** One spelling for a CTS subject name: case, spacing and "&" / "and" do not change the subject. */
    private static function subjectKey(string $name): string
    {
        return preg_replace('/\s+/', ' ', str_replace('&', ' and ', strtolower(trim($name)))) ?? '';
    }

    public function createExamAttempt(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'examination.manage');
        $body = $this->validatedBody();
        $attendance = $body['attendance_percentage'] ?? null;
        $relaxation = $this->bodyText($body, 'attendance_relaxation_reason') ?? '';
        $relaxation = $relaxation === '' ? null : $relaxation;
        if (($attendance !== null && (!is_numeric($attendance) || (float) $attendance < 0 || (float) $attendance > 100))
            || ($relaxation !== null && Text::length($relaxation) > 255)) {
            ApiResponse::error('VALIDATION_FAILED', 'Attendance must be a percentage from 0 to 100.', 422);
        }
        $courseYear = filter_var($body['course_year'] ?? null, FILTER_VALIDATE_INT);
        $examDate = $body['exam_date'] ?? null;
        $remarks = $this->bodyText($body, 'remarks');
        $subjects = $body['subjects'] ?? null;
        if (!in_array($courseYear, [1,2], true) || !DateValue::isValid($examDate)
            || ($remarks !== null && Text::length($remarks) > 500) || !is_array($subjects) || count($subjects) < 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Exam attempt details are invalid.', 422);
        }
        // The ERP records declared official AITT outcomes only; undeclared (PENDING) attempts are not stored.
        $overall = $body['result_status'] ?? null;
        $declared = $body['result_declared_on'] ?? null;
        if (!in_array($overall, ['PASS','FAIL','ABSENT'], true) || !DateValue::isValid($declared)
            || $declared > (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')
            || ($examDate !== null && $declared < $examDate)) {
            ApiResponse::error('RESULT_NOT_DECLARED', 'Record a declared result (PASS, FAIL or ABSENT) with its declaration date, not before the exam date or in the future.', 422);
        }

        $aggregate = 'PASS';
        $subjectNames = [];
        foreach ($subjects as $subject) {
            if (!is_array($subject) || !isset($subject['subject_name']) || !is_string($subject['subject_name'])
                || trim($subject['subject_name']) === '' || Text::length($subject['subject_name']) > 150
                || !in_array($subject['result_status'] ?? null, ['PASS','FAIL','ABSENT'], true)) {
                ApiResponse::error('VALIDATION_FAILED', 'Each subject needs a declared result: PASS, FAIL or ABSENT.', 422);
            }
            $subjectKey = self::subjectKey($subject['subject_name']);
            if (isset($subjectNames[$subjectKey])) {
                ApiResponse::error('DUPLICATE_SUBJECT_RESULT', 'A subject can be recorded only once per attempt.', 422);
            }
            $subjectNames[$subjectKey] = true;
            if (($subject['result_status'] ?? '') === 'FAIL') $aggregate = 'FAIL';
            if (($subject['result_status'] ?? '') === 'ABSENT' && $aggregate === 'PASS') $aggregate = 'ABSENT';
            foreach (['maximum_marks','marks_obtained'] as $field) {
                if (!$this->validMarks($subject[$field] ?? null)) {
                    ApiResponse::error('VALIDATION_FAILED', 'Subject marks must be numbers between 0 and 99999.99.', 422);
                }
            }
            if (isset($subject['maximum_marks'], $subject['marks_obtained'])
                && (float) $subject['marks_obtained'] > (float) $subject['maximum_marks']) {
                ApiResponse::error('VALIDATION_FAILED', 'Obtained marks cannot exceed maximum marks.', 422);
            }
            if (($subject['result_status'] ?? '') === 'ABSENT' && isset($subject['marks_obtained'])) {
                ApiResponse::error('VALIDATION_FAILED', 'Absent subjects cannot have obtained marks.', 422);
            }
            if (!isset(self::AITT_PASS_PERCENT[$subjectKey])) {
                ApiResponse::error('SUBJECT_NOT_IN_CTS_SCHEME', 'Use the CTS assessment subjects: ' . implode(', ', array_map('ucwords', array_keys(self::AITT_PASS_PERCENT))) . '.', 422);
            }
            $this->requirePassMark($subject['subject_name'], $subject['result_status'], $subject['maximum_marks'] ?? null, $subject['marks_obtained'] ?? null);
        }
        if ($overall !== $aggregate) {
            ApiResponse::error('RESULT_MISMATCH', 'Overall result must match the recorded subject outcomes.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // Lock only the enrollment row. JOIN ... FOR UPDATE would also hold batch/admission rows and create
            // lock-order cycles with batch date edits and SIDH confirmation.
            $lock = $pdo->prepare("SELECT id, admission_id FROM enrollments WHERE id = ? AND institute_id = ? AND status = 'ACTIVE' FOR UPDATE");
            $lock->execute([$enrollmentId, $instituteId]);
            $locked = $lock->fetch();
            if (!$locked) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_OR_YEAR_INVALID', 'A SIDH-confirmed active enrollment or the Course Year was not found.', 422);
            }
            $context = $pdo->prepare(
                "SELECT e.id, b.id AS batch_id, t.duration_months, ad.prn, ad.trainee_type, ad.admitted_on FROM enrollments e
                 JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
                 JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 WHERE e.id = ? AND e.institute_id = ? AND e.status = 'ACTIVE'
                   AND ad.admission_status = 'APPROVED'"
            );
            $context->execute([$enrollmentId, $instituteId]);
            $row = $context->fetch();
            if (!$row || ($courseYear === 2 && (int) $row['duration_months'] <= 12)) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_OR_YEAR_INVALID', 'A SIDH-confirmed active enrollment or the Course Year was not found.', 422);
            }
            if ($examDate < $row['admitted_on']) {
                $pdo->rollBack();
                ApiResponse::error('EXAM_BEFORE_ADMISSION',
                    'The exam date cannot be before the admission date ' . date('d/m/Y', strtotime($row['admitted_on'])) . '.', 422);
            }
            // NCVET/DGT AITT: only SIDH-verified trainees with a PRN are registered for the exam.
            if (trim((string) ($row['prn'] ?? '')) === '') {
                $pdo->rollBack();
                ApiResponse::error('PRN_REQUIRED', 'Record the SIDH verification and PRN for this trainee before recording exam results.', 409);
            }
            $plan = $pdo->prepare(
                'SELECT id, training_start_date, expected_end_date FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = ?'
            );
            $plan->execute([$instituteId, $row['batch_id'], $courseYear]);
            $yearPlan = $plan->fetch();
            if (!$yearPlan) {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_PLAN_REQUIRED', 'Create the batch Course Year plan before recording exam results.', 422);
            }
            // The AITT for a course year follows the end of its training period: DGT CTS calendar 2026 rows 12 and 14
            // (training closes 29.05.2027, AITT June/July 2027); AITT 2026 schedule (MSDE-18011/08/CTS/CTS/Dec-21/2021-TTC):
            // training session ended 16.06.2026, practicals 06-10.07.2026, CBT 09.07-03.08.2026, results 10.08.2026.
            if ($yearPlan['expected_end_date'] === null) {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_DATES_REQUIRED', "Record the Course Year {$courseYear} training dates before recording its AITT result.", 409);
            }
            if ($examDate <= $yearPlan['expected_end_date']) {
                $pdo->rollBack();
                ApiResponse::error('EXAM_BEFORE_TRAINING_END',
                    "The AITT for Course Year {$courseYear} is held after its training period ends on "
                        . DateValue::display($yearPlan['expected_end_date']) . '.', 422);
            }

            $last = $pdo->prepare(
                'SELECT id, attempt_number, result_status, result_declared_on FROM student_exam_attempts
                 WHERE institute_id = ? AND enrollment_id = ? AND course_year = ?
                 ORDER BY attempt_number DESC LIMIT 1 FOR UPDATE'
            );
            $last->execute([$instituteId, $enrollmentId, $courseYear]);
            $prior = $last->fetch();
            $attemptNumber = $prior ? (int) $prior['attempt_number'] + 1 : 1;
            if ($prior && !in_array($prior['result_status'], ['FAIL','ABSENT'], true)) {
                $pdo->rollBack();
                ApiResponse::error('SUPPLEMENTARY_NOT_ALLOWED', 'A supplementary attempt requires a prior failed or absent attempt.', 409);
            }
            // "the three permissible number of supplementary attempts": the main AITT plus at most three supplementary
            // attempts per course year (DGT order File No. DGT-18011/4/2023-O/o DIR (TT), FTS E-62494, dated 14.11.2025, para 1).
            if ($attemptNumber > 4) {
                $pdo->rollBack();
                ApiResponse::error('SUPPLEMENTARY_LIMIT_REACHED', 'All three permissible supplementary attempts for this course year have been used.', 409);
            }
            // A supplementary examination is scheduled after the earlier result is declared (DGT order DGT-18011/4/2023,
            // 14.11.2025: the leftover/supplementary examination follows the AITT mains result).
            if ($prior && ($prior['result_declared_on'] === null || $examDate <= $prior['result_declared_on'])) {
                $pdo->rollBack();
                ApiResponse::error('SUPPLEMENTARY_BEFORE_RESULT', 'A supplementary exam must be held after the previous result was declared on ' . ($prior['result_declared_on'] ?? 'its declaration date') . '.', 422);
            }
            if ($prior) {
                $failedQuery = $pdo->prepare("SELECT subject_name FROM student_exam_subject_results WHERE institute_id=? AND exam_attempt_id=? AND result_status IN ('FAIL','ABSENT')");
                $failedQuery->execute([$instituteId,$prior['id']]);
                $eligibleSubjects = array_map(
                    static fn(array $subject): string => self::subjectKey($subject['subject_name']),
                    $failedQuery->fetchAll()
                );
                $requestedSubjects = array_keys($subjectNames);
                sort($eligibleSubjects);
                sort($requestedSubjects);
                if (!$eligibleSubjects || $requestedSubjects !== $eligibleSubjects) {
                    $pdo->rollBack();
                    ApiResponse::error('SUPPLEMENTARY_SUBJECT_INVALID', 'A supplementary attempt must include every subject still failed or absent from the previous attempt, and no other subjects.', 422);
                }
            }
            $type = $attemptNumber === 1 ? 'MAIN' : 'SUPPLEMENTARY';
            if ($type === 'MAIN') {
                $missing = array_diff(self::AITT_REQUIRED_SUBJECTS, array_keys($subjectNames));
                if ($missing) {
                    $pdo->rollBack();
                    ApiResponse::error('CTS_SUBJECTS_REQUIRED', 'A main attempt must record ' . implode(', ', array_map('ucwords', $missing)) . '.', 422);
                }
                // DGT AITT eligibility: regular trainees need >= 80% attendance; only the Principal may relax it
                // (MSDE order MSDE-19/01/2017-CD dated 05.07.2017).
                if ($row['trainee_type'] === 'TRAINEE') {
                    if ($attendance === null) {
                        $pdo->rollBack();
                        ApiResponse::error('ATTENDANCE_REQUIRED', 'Enter the trainee attendance percentage for this course year.', 422);
                    }
                    if ((float) $attendance < 80 && $relaxation === null) {
                        $pdo->rollBack();
                        ApiResponse::error('ATTENDANCE_BELOW_80', 'Attendance below 80% needs the Principal\'s recorded relaxation before the AITT.', 409);
                    }
                }
            }
            // A relaxation is a Principal-only decision and applies only to a main attempt of a regular trainee
            // below 80%. Anything else must not be persisted, whatever the caller supplied.
            if ($relaxation !== null && ($access['role'] ?? '') !== 'PRINCIPAL') {
                $pdo->rollBack();
                ApiResponse::error('RELAXATION_PRINCIPAL_ONLY', 'Only the Principal can record an attendance relaxation.', 403);
            }
            if ($relaxation !== null
                && ($type !== 'MAIN' || $row['trainee_type'] !== 'TRAINEE' || $attendance === null || (float) $attendance >= 80)) {
                $relaxation = null;
            }
            $insert = $pdo->prepare(
                'INSERT INTO student_exam_attempts
                 (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on,
                  attendance_percentage, attendance_relaxation_reason, remarks, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([$instituteId, $enrollmentId, $courseYear, $attemptNumber, $type, $overall, $examDate, $declared,
                $attendance === null ? null : number_format((float) $attendance, 2, '.', ''), $relaxation, $remarks, $session['user_id']]);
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
            $this->audit((int) $session['user_id'], null, $instituteId, 'EXAM_ATTEMPT_RECORDED', 'SUCCESS', 'exam_attempt', $attemptId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('EXAM_ATTEMPT_EXISTS', 'This exam attempt conflicts with an existing record.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $attemptId, 'attempt_number' => $attemptNumber, 'attempt_type' => $type, 'result_status' => $overall], 201);
    }

    public function correctExamSubjectResult(array $session, int $instituteId, int $enrollmentId, int $attemptId, int $subjectResultId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'examination.correct');
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        $status = $body['result_status'] ?? '';
        $declared = $body['result_declared_on'] ?? null;
        $hasMaximum = array_key_exists('maximum_marks', $body);
        $hasMarks = array_key_exists('marks_obtained', $body);
        $maximum = $body['maximum_marks'] ?? null;
        $marks = $body['marks_obtained'] ?? null;
        $fields = [];
        if ($reason === '' || Text::length($reason) > 500) $fields['reason'] = 'Enter a reason of up to 500 characters.';
        if (!in_array($status, ['PASS','FAIL','ABSENT'], true)) $fields['result_status'] = 'Choose PASS, FAIL or ABSENT.';
        if ($hasMaximum && !$this->validMarks($maximum)) $fields['maximum_marks'] = 'Enter valid maximum marks.';
        if ($hasMarks && (!$this->validMarks($marks)
            || ($hasMaximum && $maximum !== null && $marks !== null && (float) $marks > (float) $maximum)
            || ($status === 'ABSENT' && $marks !== null))) $fields['marks_obtained'] = 'Enter obtained marks valid for this result.';
        if ($fields !== []) {
            ApiResponse::error('VALIDATION_FAILED', 'Correction details and a reason are required.', 422, ['fields' => $fields]);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $enrollmentQuery = $pdo->prepare(
                'SELECT status FROM enrollments WHERE id = ? AND institute_id = ? FOR UPDATE'
            );
            $enrollmentQuery->execute([$enrollmentId, $instituteId]);
            $enrollmentStatus = $enrollmentQuery->fetchColumn();
            if (!in_array($enrollmentStatus, ['ACTIVE', 'COMPLETED'], true)) {
                $pdo->rollBack();
                ApiResponse::error('EXAM_CORRECTION_UNAVAILABLE', 'Only an active or completed enrollment can be corrected.', 409);
            }
            $attemptQuery = $pdo->prepare(
                'SELECT id, course_year, result_status, result_declared_on, exam_date
                 FROM student_exam_attempts
                 WHERE id = ? AND institute_id = ? AND enrollment_id = ? FOR UPDATE'
            );
            $attemptQuery->execute([$attemptId, $instituteId, $enrollmentId]);
            $attempt = $attemptQuery->fetch();
            if (!$attempt) {
                $pdo->rollBack();
                ApiResponse::error('EXAM_ATTEMPT_NOT_FOUND', 'Exam attempt was not found.', 404);
            }

            $latest = $pdo->prepare(
                'SELECT id FROM student_exam_attempts
                 WHERE institute_id = ? AND enrollment_id = ? AND course_year = ?
                 ORDER BY attempt_number DESC LIMIT 1 FOR UPDATE'
            );
            $latest->execute([$instituteId, $enrollmentId, $attempt['course_year']]);
            if ((int) $latest->fetchColumn() !== $attemptId) {
                $pdo->rollBack();
                ApiResponse::error('EXAM_CORRECTION_NOT_LATEST', 'Only the latest attempt can be corrected.', 409);
            }
            $issued = $pdo->prepare(
                "SELECT id FROM student_certificates
                 WHERE institute_id = ? AND enrollment_id = ? AND issue_status = 'ISSUED' LIMIT 1"
            );
            $issued->execute([$instituteId, $enrollmentId]);
            if ($issued->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('EXAM_CORRECTION_CERTIFICATE_ISSUED', 'Results cannot be changed after certificate issue.', 409);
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
                ApiResponse::error('EXAM_SUBJECT_NOT_FOUND', 'Subject result was not found for this attempt.', 404);
            }

            // A correction may send only the changed fields. An omitted mark keeps its recorded value; sending
            // null explicitly is how a caller clears it. ABSENT cannot carry obtained marks, so it clears them.
            $maximum = $hasMaximum ? $maximum : $subjects[$index]['maximum_marks'];
            $marks = $hasMarks ? $marks : ($status === 'ABSENT' ? null : $subjects[$index]['marks_obtained']);
            $fields = [];
            if (!$this->validMarks($maximum)) $fields['maximum_marks'] = 'Enter valid maximum marks.';
            if (!$this->validMarks($marks)
                || ($maximum !== null && $marks !== null && (float) $marks > (float) $maximum)
                || ($status === 'ABSENT' && $marks !== null)) $fields['marks_obtained'] = 'Enter obtained marks valid for this result.';
            if ($fields !== []) {
                $pdo->rollBack();
                ApiResponse::error('VALIDATION_FAILED', 'Correction details and a reason are required.', 422, ['fields' => $fields]);
            }
            $before = [
                'attempt' => ['result_status' => $attempt['result_status'], 'result_declared_on' => $attempt['result_declared_on']],
                'subjects' => $subjects,
            ];
            $this->requirePassMark($subjects[$index]['subject_name'], $status, $maximum, $marks);
            $subjects[$index]['maximum_marks'] = $maximum;
            $subjects[$index]['marks_obtained'] = $marks;
            $subjects[$index]['result_status'] = $status;

            $aggregate = 'PASS';
            foreach ($subjects as $subject) {
                if ($subject['result_status'] === 'PENDING') $aggregate = 'PENDING';
                if ($subject['result_status'] === 'FAIL' && $aggregate !== 'PENDING') $aggregate = 'FAIL';
                if ($subject['result_status'] === 'ABSENT' && $aggregate === 'PASS') $aggregate = 'ABSENT';
            }
            if ($aggregate === 'PENDING') {
                // Older rows may still hold PENDING subjects. The schema requires a pending attempt to have
                // no declaration date; leave it unset until the remaining subject results are corrected.
                $declared = null;
            } elseif (!DateValue::isValid($declared)
                || ($attempt['exam_date'] !== null && $declared < $attempt['exam_date'])
                || $declared > (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')) {
                $pdo->rollBack();
                ApiResponse::error('RESULT_DATE_MISMATCH', 'The declaration date is required, cannot precede the exam date and cannot be in the future.', 422);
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
            // A completed enrollment is complete because every year passed. If a correction makes this latest
            // attempt fail or absent, completion is no longer valid: reopen the enrollment so the result can be
            // corrected or a supplementary recorded. Nothing is reopened after the certificate is issued (checked
            // above). Correcting a still-passing result leaves the enrollment COMPLETED.
            if ($enrollmentStatus === 'COMPLETED' && $aggregate !== 'PASS') {
                $pdo->prepare(
                    "UPDATE enrollments SET status = 'ACTIVE', ended_at = NULL, ended_by = NULL, ended_reason = NULL,
                            seat_released = FALSE
                     WHERE id = ? AND institute_id = ? AND status = 'COMPLETED'"
                )->execute([$enrollmentId, $instituteId]);
                $this->audit((int) $session['user_id'], null, $instituteId, 'ENROLLMENT_REOPENED_AFTER_RESULT_CORRECTION', 'SUCCESS', 'enrollment', $enrollmentId);
            }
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
            $this->audit((int) $session['user_id'], null, $instituteId, 'EXAM_RESULT_CORRECTED', 'SUCCESS', 'exam_attempt', $attemptId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000' && str_contains($error->getMessage(), 'uq_enrollment_live_student')) {
                ApiResponse::error(
                    'ENROLLMENT_REOPEN_CONFLICT',
                    'This correction cannot reopen the completed enrollment because the trainee already has a provisional or active enrollment. Resolve the current live enrollment before correcting this result; no changes were saved.',
                    409
                );
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'result_status' => $aggregate]);
    }

    public function createCertificateRecord(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'examination.manage');
        $body = $this->validatedBody();
        $remarks = $this->bodyText($body, 'remarks');
        if ($remarks !== null && Text::length($remarks) > 500) ApiResponse::error('VALIDATION_FAILED', 'Certificate remarks are too long.', 422);
        $number = $this->bodyText($body, 'certificate_number') ?? '';
        $date = $body['issued_on'] ?? null;
        if ($date !== null && DateValue::isValid($date)
            && $date > (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')) {
            ApiResponse::error('CERTIFICATE_DATE_INVALID', 'The certificate issue date cannot be in the future.', 422,
                ['fields' => ['issued_on' => 'The certificate issue date cannot be in the future.']]);
        }
        if (Text::length($number) > 100 || ($date !== null && !DateValue::isValid($date))) {
            ApiResponse::error('VALIDATION_FAILED', 'Draft certificate details are invalid.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $check = $pdo->prepare("SELECT id FROM enrollments WHERE id=? AND institute_id=? AND status IN ('ACTIVE','COMPLETED') FOR UPDATE");
            $check->execute([$enrollmentId,$instituteId]);
            if (!$check->fetchColumn()) ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found.', 404);
            $query = $pdo->prepare('SELECT id,issue_status FROM student_certificates WHERE enrollment_id=? AND institute_id=? FOR UPDATE');
            $query->execute([$enrollmentId,$instituteId]);
            $record = $query->fetch();
            if ($record && $record['issue_status'] === 'ISSUED') ApiResponse::error('CERTIFICATE_EXISTS', 'Issued certificates cannot be edited as drafts.', 409);
            if ($record) {
                $id = (int) $record['id'];
                $pdo->prepare('UPDATE student_certificates SET draft_certificate_number=?,draft_issued_on=?,remarks=? WHERE id=? AND institute_id=?')->execute([$number ?: null,$date,$remarks,$id,$instituteId]);
            } else {
                $pdo->prepare("INSERT INTO student_certificates (institute_id,enrollment_id,issue_status,remarks,recorded_by,draft_certificate_number,draft_issued_on) VALUES (?,?,'NOT_ISSUED',?,?,?,?)")->execute([$instituteId,$enrollmentId,$remarks,$session['user_id'],$number ?: null,$date]);
                $id = (int) $pdo->lastInsertId();
            }
            $this->audit((int)$session['user_id'],null,$instituteId,'CERTIFICATE_DRAFT_SAVED','SUCCESS', 'certificate', $id);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id'=>$id,'issue_status'=>'NOT_ISSUED'], $record ? 200 : 201);
    }

    public function issueCertificate(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'certificate.issue');
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        ['number' => $number, 'date' => $date, 'remarks' => $remarks] = $this->officialCertificateDetails($body);

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // Lock only the enrollment row; joined rows are read without locks after this point so batch-date
            // edits (batch -> enrollment) and certificate issue (enrollment only) cannot deadlock each other.
            $lock = $pdo->prepare("SELECT id, status FROM enrollments WHERE id = ? AND institute_id = ? AND status IN ('ACTIVE','COMPLETED') FOR UPDATE");
            $lock->execute([$enrollmentId, $instituteId]);
            if (!$lock->fetch()) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Approved enrollment was not found.', 404);
            }
            $enrollment = $pdo->prepare(
                "SELECT e.id, e.status, t.duration_months FROM enrollments e
                 JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
                 JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 WHERE e.id = ? AND e.institute_id = ? AND e.status IN ('ACTIVE','COMPLETED')
                   AND ad.admission_status = 'APPROVED'"
            );
            $enrollment->execute([$enrollmentId, $instituteId]);
            $row = $enrollment->fetch();
            if (!$row) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Approved enrollment was not found.', 404);
            }
            if ($row['status'] !== 'COMPLETED') {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_COMPLETED', 'Mark the enrollment Completed before issuing the certificate.', 409);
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
                    ApiResponse::error('CERTIFICATE_NOT_ELIGIBLE', 'All required Course Years must have a passing result.', 409);
                }
            }
            $this->requireCertificateNumberAndDate($instituteId, $enrollmentId, $number, $date);
            $record = $pdo->prepare("SELECT id FROM student_certificates WHERE institute_id=? AND enrollment_id=? AND certificate_type='CTS_FINAL' AND issue_status='NOT_ISSUED' FOR UPDATE");
            $record->execute([$instituteId,$enrollmentId]);
            $certificateId = $record->fetchColumn();
            if (!$certificateId) {
                // One-step issue: create the NOT_ISSUED record when completion did not already create it.
                // A duplicate key here means the certificate was already issued (handled below as 409).
                $pdo->prepare("INSERT INTO student_certificates (institute_id,enrollment_id,issue_status,recorded_by) VALUES (?,?,'NOT_ISSUED',?)")
                    ->execute([$instituteId, $enrollmentId, $session['user_id']]);
                $certificateId = (int) $pdo->lastInsertId();
            }
            $save = $pdo->prepare("UPDATE student_certificates SET issue_status='ISSUED',certificate_number=?,issued_on=?,remarks=?,issued_by=? WHERE id=? AND institute_id=? AND issue_status='NOT_ISSUED'");
            $save->execute([$number,$date,$remarks,$session['user_id'],$certificateId,$instituteId]);
            // The NTC is the most consequential Principal action: log it like other sensitive actions.
            $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_ISSUED', 'SUCCESS', 'certificate', (int) $certificateId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                if (str_contains($error->getMessage(), 'uq_certificate_number')) {
                    ApiResponse::error('CERTIFICATE_NUMBER_IN_USE', 'This certificate number is already recorded for another trainee.', 409);
                }
                ApiResponse::error('CERTIFICATE_EXISTS', 'A final CTS certificate record already exists for this enrollment.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $certificateId, 'issue_status' => 'ISSUED'], 201);
    }

    /**
     * Corrects the number, date or remarks of an ISSUED certificate, for example after a typing mistake or an official
     * correction. The certificate stays ISSUED, and the old and new values are kept with the reason.
     */
    public function correctCertificate(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'certificate.issue');
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        $details = $this->officialCertificateDetails($body);
        $reason = $this->bodyText($body, 'reason') ?? '';
        if ($reason === '' || Text::length($reason) > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter the reason for the correction (up to 500 characters).', 422,
                ['fields' => ['reason' => 'Enter the reason for the correction (up to 500 characters).']]);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // Same lock order as issue: the enrollment, then its certificate.
            $enrollment = $pdo->prepare('SELECT id FROM enrollments WHERE id = ? AND institute_id = ? FOR UPDATE');
            $enrollment->execute([$enrollmentId, $instituteId]);
            $enrollment->fetchColumn();
            $record = $pdo->prepare(
                "SELECT id, certificate_number, issued_on, remarks FROM student_certificates
                 WHERE institute_id = ? AND enrollment_id = ? AND certificate_type = 'CTS_FINAL' AND issue_status = 'ISSUED' FOR UPDATE"
            );
            $record->execute([$instituteId, $enrollmentId]);
            $current = $record->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('CERTIFICATE_NOT_FOUND', 'No issued certificate was found for this enrollment.', 404);
            }
            $before = ['certificate_number' => $current['certificate_number'], 'issued_on' => $current['issued_on'], 'remarks' => $current['remarks']];
            $after = ['certificate_number' => $details['number'], 'issued_on' => $details['date'], 'remarks' => $details['remarks']];
            if ($before === $after) {
                $pdo->rollBack();
                ApiResponse::error('CERTIFICATE_UNCHANGED', 'Change the certificate number, issue date or remarks before saving.', 409);
            }
            $this->requireCertificateNumberAndDate($instituteId, $enrollmentId, $details['number'], $details['date']);
            $pdo->prepare('UPDATE student_certificates SET certificate_number = ?, issued_on = ?, remarks = ? WHERE id = ? AND institute_id = ?')
                ->execute([$details['number'], $details['date'], $details['remarks'], $current['id'], $instituteId]);
            $pdo->prepare(
                'INSERT INTO student_certificate_corrections
                 (institute_id, student_certificate_id, before_snapshot, after_snapshot, reason, corrected_by) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $instituteId, $current['id'],
                json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $reason, $session['user_id'],
            ]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_CORRECTED', 'SUCCESS', 'certificate', (int) $current['id']);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000' && str_contains($error->getMessage(), 'uq_certificate_number')) {
                ApiResponse::error('CERTIFICATE_NUMBER_IN_USE', 'This certificate number is already recorded for another trainee.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => (int) $current['id'], 'issue_status' => 'ISSUED']);
    }

    public function certificateCorrections(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'examination.view');
        $stmt = $this->db->prepare(
            'SELECT h.id, h.before_snapshot, h.after_snapshot, h.reason, h.corrected_at, u.username AS corrected_by
             FROM student_certificate_corrections h
             JOIN student_certificates c ON c.id = h.student_certificate_id AND c.institute_id = h.institute_id
             JOIN users u ON u.id = h.corrected_by
             WHERE h.institute_id = ? AND c.enrollment_id = ? ORDER BY h.id DESC'
        );
        $stmt->execute([$instituteId, $enrollmentId]);
        $rows = array_map(static function (array $row): array {
            $row['before'] = json_decode((string) $row['before_snapshot'], true);
            $row['after'] = json_decode((string) $row['after_snapshot'], true);
            unset($row['before_snapshot'], $row['after_snapshot']);
            return $row;
        }, $stmt->fetchAll());
        ApiResponse::json(['data' => $rows]);
    }

    /** @return array{number:string,date:string,remarks:?string} the official details, checked before any database work */
    private function officialCertificateDetails(array $body): array
    {
        $number = $this->bodyText($body, 'certificate_number') ?? '';
        $date = $body['issued_on'] ?? '';
        $remarks = $this->bodyText($body, 'remarks');
        if ($number === '' || Text::length($number) > 100) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter the certificate number (up to 100 characters).', 422,
                ['fields' => ['certificate_number' => 'Enter the certificate number (up to 100 characters).']]);
        }
        if (!DateValue::isValid($date)) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter a valid certificate issue date.', 422, ['fields' => ['issued_on' => 'Enter a valid certificate issue date.']]);
        }
        if ($date > (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')) {
            ApiResponse::error('CERTIFICATE_DATE_INVALID', 'The certificate issue date cannot be in the future.', 422,
                ['fields' => ['issued_on' => 'The certificate issue date cannot be in the future.']]);
        }
        if ($remarks !== null && Text::length($remarks) > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Certificate remarks are too long (500 characters at most).', 422);
        }
        return ['number' => $number, 'date' => $date, 'remarks' => $remarks === '' ? null : $remarks];
    }

    /** Call inside a transaction: the date follows the results, and no other trainee holds the number. */
    private function requireCertificateNumberAndDate(int $instituteId, int $enrollmentId, string $number, string $date): void
    {
        $pdo = $this->db;
        $latestResult = $pdo->prepare('SELECT MAX(result_declared_on) FROM student_exam_attempts WHERE institute_id=? AND enrollment_id=?');
        $latestResult->execute([$instituteId, $enrollmentId]);
        if ($date < $latestResult->fetchColumn()) {
            $pdo->rollBack();
            ApiResponse::error('CERTIFICATE_DATE_INVALID', 'Certificate issue date cannot precede the recorded exam results.', 422);
        }
        // The certificate number is unique across every institute (one NTC number, one certificate).
        $duplicateNumber = $pdo->prepare("SELECT 1 FROM student_certificates WHERE certificate_number=? AND NOT (institute_id=? AND enrollment_id=?)");
        $duplicateNumber->execute([$number, $instituteId, $enrollmentId]);
        if ($duplicateNumber->fetchColumn()) {
            $pdo->rollBack();
            ApiResponse::error('CERTIFICATE_NUMBER_IN_USE', 'This certificate number is already recorded for another trainee.', 409);
        }
    }

    /** A PASS/FAIL with marks must agree with the subject's CTS pass percentage. */
    private function requirePassMark(string $name, string $status, mixed $maximum, mixed $marks): void
    {
        $pass = self::AITT_PASS_PERCENT[self::subjectKey($name)] ?? null;
        if ($pass === null || !in_array($status, ['PASS', 'FAIL'], true) || $maximum === null || $marks === null || (float) $maximum <= 0) return;
        $expected = (float) $marks * 100 / (float) $maximum + 1e-9 >= $pass ? 'PASS' : 'FAIL';
        if ($status !== $expected) {
            $message = sprintf('%s needs %d%% to pass; these marks are a %s.', trim($name), $pass, $expected);
            ApiResponse::error('SUBJECT_PASS_MARK_MISMATCH', $message, 422, ['fields' => ['marks_obtained' => $message]]);
        }
    }

    private function validMarks(mixed $value): bool
    {
        // Both result columns are DECIMAL(7,2); reject overflow before any write.
        return $value === null || (is_numeric($value) && is_finite((float) $value)
            && (float) $value >= 0 && (float) $value <= 99999.99);
    }

    /** A text field must really be a string; arrays and other JSON types are a validation error, never a cast. */
    private function bodyText(array $body, string $field): ?string
    {
        if (!array_key_exists($field, $body) || $body[$field] === null) return null;
        if (!is_string($body[$field])) {
            ApiResponse::error('VALIDATION_FAILED', 'Some fields have an invalid type.', 422,
                ['fields' => [$field => 'Enter text for this field.']]);
        }
        return trim($body[$field]);
    }

    public function examRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(exam-records|certificate-records)$#', $path, $m) === 1 && $method === 'GET') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($m[2] === 'exam-records') $this->examRegistry($session, (int) $m[1]);
            $this->certificateRegistry($session, (int) $m[1]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/exams$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->examList($session, (int) $m[1], (int) $m[2]);
            if ($method === 'POST') $this->createExamAttempt($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/exams/([1-9][0-9]*)/subjects/([1-9][0-9]*)/correction$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->correctExamSubjectResult($session, (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/certificate$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->createCertificateRecord($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/certificate/issue$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->issueCertificate($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/certificate/corrections$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->certificateCorrections($session, (int) $m[1], (int) $m[2]);
            if ($method === 'POST') $this->correctCertificate($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
