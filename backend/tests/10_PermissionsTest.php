<?php
declare(strict_types=1);

/**
 * Role-wise access: what an Administrator may and may not do, Principal-only actions, institute boundaries and CSRF.
 * Every refused request must change nothing.
 */
return [
    'enrollment register needs a trainee-screen permission, not just "View institute"' => function (TestContext $t): void {
        $t->error($t->as('admin_view')->get($t->institute() . '/enrollments'), 403, 'FORBIDDEN', 'admin with institute.view only');
        $t->status($t->as('admin_exam')->get($t->institute() . '/enrollments'), 200, 'admin with examination.view');
        $t->status($t->as('admin_full')->get($t->institute() . '/enrollments'), 200, 'admin with admission.view');
        $t->status($t->as('principal_a')->get($t->institute() . '/enrollments'), 200, 'principal');
    },

    'administrator can apply but cannot decide an admission' => function (TestContext $t): void {
        $id = $t->apply();
        $t->error($t->as('admin_full')->post($t->institute() . "/admissions/{$id}/decision", ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'admin approves');
        $t->same('PENDING', $t->scalar('SELECT admission_status FROM admissions WHERE id = ?', [$id]), 'admission unchanged');
        $t->error($t->as('admin_full')->get($t->institute() . "/admissions/{$id}/aadhaar"), 403, 'FORBIDDEN', 'admin reads full Aadhaar');
    },

    'administrator with "View institute" only cannot read or create admissions' => function (TestContext $t): void {
        $t->error($t->as('admin_view')->get($t->institute() . '/admissions'), 403, 'FORBIDDEN', 'list admissions');
        $t->error($t->as('admin_view')->post($t->institute() . '/admissions', Fixture::application($t->fixture->ids['batch']['A'], 900)), 403, 'FORBIDDEN', 'create admission');
    },

    'Principal-only codes granted to an Administrator in the database are ignored' => function (TestContext $t): void {
        $id = $t->apply();
        $admin = $t->as('admin_forged');
        $t->error($admin->post($t->institute() . "/admissions/{$id}/decision", ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'forged admission.review');
        $t->error($admin->post($t->institute() . '/fee-heads', ['head_code' => 'X', 'head_name' => 'X']), 403, 'FORBIDDEN', 'forged fees.sensitive');
        $t->error($admin->post($t->institute() . '/enrollments/1/certificate/issue', ['certificate_number' => 'N1', 'issued_on' => Fixture::day(0)]), 403, 'FORBIDDEN', 'forged certificate.issue');
        $t->error($admin->post($t->institute() . '/fee-structures/1/activate'), 403, 'FORBIDDEN', 'forged fees.approve');
    },

    'administrator cannot do Principal-only exam, certificate, enrollment and fee actions' => function (TestContext $t): void {
        $admin = $t->as('admin_full');
        $base = $t->institute();
        $t->error($admin->post("{$base}/enrollments/1/status", ['status' => 'COMPLETED', 'ended_reason' => 'x']), 403, 'FORBIDDEN', 'end enrollment');
        $t->error($admin->post("{$base}/enrollments/1/certificate/issue", ['certificate_number' => 'N1', 'issued_on' => Fixture::day(0)]), 403, 'FORBIDDEN', 'issue certificate');
        $t->error($admin->post("{$base}/enrollments/1/exams/1/subjects/1/correction", ['reason' => 'x', 'result_status' => 'PASS', 'result_declared_on' => Fixture::day(0)]), 403, 'FORBIDDEN', 'correct result');
        $t->error($admin->post("{$base}/fee-heads", ['head_code' => 'X', 'head_name' => 'X']), 403, 'FORBIDDEN', 'create fee head');
        $t->error($admin->post("{$base}/fee-structures/1/activate"), 403, 'FORBIDDEN', 'activate fee structure');
        $t->error($admin->post("{$base}/fee-waivers/1/decision", ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'approve waiver');
        $t->error($admin->post("{$base}/fee-refunds/1/approve", ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'approve refund');
        $t->error($admin->post("{$base}/payment-reversals/1/decision", ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'approve reversal');
        $t->error($admin->post("{$base}/fee-adjustments/1/decision", ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'approve adjustment');
        $t->error($admin->post("{$base}/fee-accounts/1/due-date", ['next_due_date' => Fixture::day(10), 'reason' => 'x']), 403, 'FORBIDDEN', 'move due date');
    },

    'exam viewer cannot record an exam attempt' => function (TestContext $t): void {
        $t->error($t->as('admin_exam')->post($t->institute() . '/enrollments/1/exams', ['course_year' => 1]), 403, 'FORBIDDEN', 'exam viewer records attempt');
    },

    'a Principal cannot read or write another institute' => function (TestContext $t): void {
        $b = $t->as('principal_b');
        $t->error($b->get($t->institute('A') . '/admissions'), 403, 'FORBIDDEN', 'list A admissions');
        $t->error($b->get($t->institute('A') . '/enrollments'), 403, 'FORBIDDEN', 'list A enrollments');
        $t->error($b->post($t->institute('A') . '/admissions', Fixture::application($t->fixture->ids['batch']['A'], 901)), 403, 'FORBIDDEN', 'create in A');
        // Institute B's batch id is not valid in institute A's path either.
        $t->error($t->as('admin_full')->post($t->institute('A') . '/admissions', Fixture::application($t->fixture->ids['batch']['B'], 902)), 422, 'BATCH_NOT_READY', 'A admission on B batch');
    },

    'signed-in writes without a valid CSRF token are refused' => function (TestContext $t): void {
        $principal = $t->as('principal_a');
        $path = $t->institute() . '/fee-heads';
        $t->error($principal->postWithToken($path, ['head_code' => 'NOCSRF', 'head_name' => 'x'], ''), 403, 'CSRF_FAILED', 'missing token');
        $t->error($principal->postWithToken($path, ['head_code' => 'NOCSRF', 'head_name' => 'x'], str_repeat('0', 64)), 403, 'CSRF_FAILED', 'wrong token');
        $t->same(0, (int) $t->scalar("SELECT COUNT(*) FROM fee_heads WHERE head_code = 'NOCSRF'"), 'no fee head created');
    },
];
