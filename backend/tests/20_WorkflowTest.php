<?php
declare(strict_types=1);

/**
 * One trainee through the whole institute workflow, each step by the role that is meant to do it:
 * admission (Administrator) -> SIDH/PRN (Administrator) -> approval, enrollment and fee account (Principal)
 * -> main and supplementary AITT results (Administrator) -> completion and NTC issue (Principal).
 */
$state = [];

$mainAttempt = static fn(): array => [
    'course_year' => 1, 'exam_date' => Fixture::day(-10), 'result_declared_on' => Fixture::day(-5),
    'attendance_percentage' => 90, 'result_status' => 'FAIL',
    'subjects' => [
        ['subject_name' => 'Trade Practical', 'maximum_marks' => 100, 'marks_obtained' => 70, 'result_status' => 'PASS'],
        ['subject_name' => 'Formative Assessment', 'maximum_marks' => 100, 'marks_obtained' => 65, 'result_status' => 'PASS'],
        ['subject_name' => 'Trade Theory', 'maximum_marks' => 100, 'marks_obtained' => 20, 'result_status' => 'FAIL'],
    ],
];

return [
    'approval creates the enrollment and opens the fee account with its charges' => function (TestContext $t) use (&$state): void {
        $t->ensureFeeStructure();
        [$admissionId, $enrollmentId, $approval] = $t->admit();
        $t->same('OPENED', $approval['fee_account']['status'], 'fee account status on approval');
        $account = $t->feeAccount($enrollmentId);
        $t->same('12000.00', $account['account']['balance'], 'opening balance');
        $t->same(1, count($account['charges']), 'one charge posted');
        $t->same('ACTIVE', $t->scalar('SELECT status FROM enrollments WHERE id = ?', [$enrollmentId]), 'enrollment active');
        $state = ['admission' => $admissionId, 'enrollment' => $enrollmentId];
    },

    'an admission cannot be approved twice' => function (TestContext $t) use (&$state): void {
        $t->error($t->as('principal_a')->post($t->institute() . "/admissions/{$state['admission']}/decision", ['decision' => 'APPROVED']),
            409, 'INVALID_ADMISSION_TRANSITION', 'second approval');
        $t->same(1, (int) $t->scalar('SELECT COUNT(*) FROM enrollments WHERE admission_id = ?', [$state['admission']]), 'still one enrollment');
    },

    'exam results need a PRN' => function (TestContext $t) use ($mainAttempt): void {
        $admissionId = $t->apply();
        $t->status($t->as('principal_a')->post($t->institute() . "/admissions/{$admissionId}/decision", ['decision' => 'APPROVED']), 200, 'approve without SIDH');
        $enrollmentId = (int) $t->scalar('SELECT id FROM enrollments WHERE admission_id = ?', [$admissionId]);
        $t->error($t->as('admin_full')->post($t->institute() . "/enrollments/{$enrollmentId}/exams", $mainAttempt()), 409, 'PRN_REQUIRED', 'exam without PRN');
    },

    'administrator records the main attempt; marks must match the pass mark' => function (TestContext $t) use (&$state, $mainAttempt): void {
        $path = $t->institute() . "/enrollments/{$state['enrollment']}/exams";
        $wrong = $mainAttempt();
        $wrong['subjects'][2]['result_status'] = 'PASS';   // 20/100 in Trade Theory is below 33%
        $wrong['result_status'] = 'PASS';
        $t->error($t->as('admin_full')->post($path, $wrong), 422, 'SUBJECT_PASS_MARK_MISMATCH', 'PASS below pass mark');
        $body = $t->status($t->as('admin_full')->post($path, $mainAttempt()), 201, 'record main attempt');
        $t->same('MAIN', $body['attempt_type'], 'attempt type');
    },

    'a supplementary attempt covers exactly the failed papers' => function (TestContext $t) use (&$state): void {
        $path = $t->institute() . "/enrollments/{$state['enrollment']}/exams";
        $supplementary = [
            'course_year' => 1, 'exam_date' => Fixture::day(-3), 'result_declared_on' => Fixture::day(-1), 'result_status' => 'PASS',
            'subjects' => [['subject_name' => 'Trade Theory', 'maximum_marks' => 100, 'marks_obtained' => 40, 'result_status' => 'PASS']],
        ];
        $extra = $supplementary;
        $extra['subjects'][] = ['subject_name' => 'Trade Practical', 'maximum_marks' => 100, 'marks_obtained' => 80, 'result_status' => 'PASS'];
        $t->error($t->as('admin_full')->post($path, $extra), 422, 'SUPPLEMENTARY_SUBJECT_INVALID', 'passed paper repeated');
        $body = $t->status($t->as('admin_full')->post($path, $supplementary), 201, 'record supplementary');
        $t->same(['SUPPLEMENTARY', 2], [$body['attempt_type'], $body['attempt_number']], 'second attempt is supplementary');
        $t->same('FAIL', $t->scalar("SELECT result_status FROM student_exam_attempts WHERE enrollment_id = ? AND attempt_number = 1", [$state['enrollment']]), 'main attempt kept as FAIL');
    },

    'only the Principal completes the enrollment, which creates the certificate record' => function (TestContext $t) use (&$state): void {
        $path = $t->institute() . "/enrollments/{$state['enrollment']}/status";
        $t->error($t->as('admin_full')->post($path, ['status' => 'COMPLETED', 'ended_reason' => 'Passed AITT']), 403, 'FORBIDDEN', 'admin completes');
        $body = $t->status($t->as('principal_a')->post($path, ['status' => 'COMPLETED', 'ended_reason' => 'Passed AITT']), 200, 'principal completes');
        $t->same('COMPLETED', $body['status'], 'enrollment status');
        $t->same('NOT_ISSUED', $t->scalar('SELECT issue_status FROM student_certificates WHERE enrollment_id = ?', [$state['enrollment']]), 'certificate record');
    },

    'only the Principal issues the NTC; results are then locked' => function (TestContext $t) use (&$state): void {
        $path = $t->institute() . "/enrollments/{$state['enrollment']}/certificate/issue";
        $certificate = ['certificate_number' => 'NTC/TEST/0001', 'issued_on' => Fixture::day(0)];
        $t->error($t->as('admin_full')->post($path, $certificate), 403, 'FORBIDDEN', 'admin issues');
        $t->status($t->as('principal_a')->post($path, $certificate), 201, 'principal issues');
        $t->same('ISSUED', $t->scalar('SELECT issue_status FROM student_certificates WHERE enrollment_id = ?', [$state['enrollment']]), 'certificate issued');
        $attempt = (int) $t->scalar('SELECT id FROM student_exam_attempts WHERE enrollment_id = ? AND attempt_number = 2', [$state['enrollment']]);
        $subject = (int) $t->scalar('SELECT id FROM student_exam_subject_results WHERE exam_attempt_id = ?', [$attempt]);
        $t->error($t->as('principal_a')->post($t->institute() . "/enrollments/{$state['enrollment']}/exams/{$attempt}/subjects/{$subject}/correction",
            ['reason' => 'late change', 'result_status' => 'FAIL', 'maximum_marks' => 100, 'marks_obtained' => 10, 'result_declared_on' => Fixture::day(0)]),
            409, 'EXAM_CORRECTION_UNAVAILABLE', 'correction after completion and issue');
    },

    'exam entry, result correction and NTC issue are written to the audit log' => function (TestContext $t) use (&$state): void {
        $count = static fn(string $event): int => (int) $t->scalar(
            'SELECT COUNT(*) FROM auth_audit_logs WHERE institute_id = ? AND event_code = ? AND outcome = "SUCCESS"', [$t->fixture->ids['institute']['A'], $event]);
        $t->same(2, $count('EXAM_ATTEMPT_RECORDED'), 'main and supplementary attempts logged');
        $t->same(1, $count('CERTIFICATE_ISSUED'), 'NTC issue logged');
        $t->same($t->fixture->ids['user']['principal_a'], (int) $t->scalar(
            'SELECT actor_user_id FROM auth_audit_logs WHERE event_code = "CERTIFICATE_ISSUED" ORDER BY id DESC LIMIT 1'), 'NTC issue actor');

        // A correction on a fresh active trainee's latest attempt.
        [, $enrollmentId] = $t->admit();
        $attempt = $t->status($t->as('admin_full')->post($t->institute() . "/enrollments/{$enrollmentId}/exams", [
            'course_year' => 1, 'exam_date' => Fixture::day(-10), 'result_declared_on' => Fixture::day(-5), 'attendance_percentage' => 85, 'result_status' => 'PASS',
            'subjects' => [
                ['subject_name' => 'Trade Practical', 'maximum_marks' => 100, 'marks_obtained' => 70, 'result_status' => 'PASS'],
                ['subject_name' => 'Formative Assessment', 'maximum_marks' => 100, 'marks_obtained' => 70, 'result_status' => 'PASS'],
                ['subject_name' => 'Trade Theory', 'maximum_marks' => 100, 'marks_obtained' => 50, 'result_status' => 'PASS'],
            ],
        ]), 201, 'record attempt');
        $subject = (int) $t->scalar("SELECT id FROM student_exam_subject_results WHERE exam_attempt_id = ? AND subject_name = 'Trade Theory'", [$attempt['id']]);
        $t->status($t->as('principal_a')->post($t->institute() . "/enrollments/{$enrollmentId}/exams/{$attempt['id']}/subjects/{$subject}/correction",
            ['reason' => 'Marks entered wrongly', 'result_status' => 'PASS', 'maximum_marks' => 100, 'marks_obtained' => 55, 'result_declared_on' => Fixture::day(-5)]), 200, 'correct result');
        $t->same(1, $count('EXAM_RESULT_CORRECTED'), 'correction logged');
    },
];
