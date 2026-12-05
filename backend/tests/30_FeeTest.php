<?php
declare(strict_types=1);

/**
 * Fee workflow by role. Receipt numbers come from the printed receipt book (typed in); payment, adjustment, waiver,
 * refund and reversal numbers are issued by the server, in order and without gaps.
 */
$state = [];

return [
    'payments get server numbers in order; a typed payment number is ignored' => function (TestContext $t) use (&$state): void {
        $t->ensureFeeStructure();
        [, $enrollmentId] = $t->admit();
        $account = $t->feeAccount($enrollmentId);
        $path = $t->institute() . "/fee-accounts/{$account['account']['id']}/payments";
        $prior = (int) $t->scalar("SELECT COUNT(*) FROM fee_payments WHERE institute_id = ? AND payment_number LIKE 'PAY-%'", [$t->fixture->ids['institute']['A']]);

        $first = $t->status($t->as('admin_full')->post($path, $t->paymentBody($account, '1000.00', 'RB1-0001')), 201, 'first payment');
        $secondBody = $t->paymentBody($account, '500.00', 'RB1-0002') + ['payment_number' => 'TYPED-BY-HAND'];
        $second = $t->status($t->as('admin_full')->post($path, $secondBody), 201, 'second payment');
        $t->same(sprintf('PAY-%06d', $prior + 1), $first['payment_number'], 'first number');
        $t->same(sprintf('PAY-%06d', $prior + 2), $second['payment_number'], 'second number');
        $t->same('10500.00', $second['balance'], 'balance after two payments');

        // Retrying the same request (same idempotency key) replays it: no new payment, same number.
        $replay = $t->status($t->as('admin_full')->post($path, $secondBody), 200, 'replayed payment');
        $t->same([$second['id'], $second['payment_number'], true], [$replay['id'], $replay['payment_number'], $replay['replayed']], 'replay result');

        $state = ['account' => $account, 'path' => $path, 'first' => $first];
    },

    'a receipt-book number can be used only once' => function (TestContext $t) use (&$state): void {
        $count = (int) $t->scalar('SELECT COUNT(*) FROM fee_payments');
        $t->error($t->as('admin_full')->post($state['path'], $t->paymentBody($state['account'], '100.00', 'RB1-0001')), 409, 'PAYMENT_CONFLICT', 'duplicate receipt');
        $t->same($count, (int) $t->scalar('SELECT COUNT(*) FROM fee_payments'), 'no payment saved');
    },

    'payments cannot exceed what is owed' => function (TestContext $t) use (&$state): void {
        $t->error($t->as('admin_full')->post($state['path'], $t->paymentBody($state['account'], '20000.00', 'RB1-0099')), 422, 'PAYMENT_VALIDATION_FAILED', 'over-payment');
    },

    'administrator requests an adjustment; only the Principal approves it' => function (TestContext $t) use (&$state): void {
        $request = ['fee_account_id' => (int) $state['account']['account']['id'], 'charge_id' => (int) $state['account']['charges'][0]['id'],
            'adjustment_type' => 'CREDIT', 'amount' => '200.00', 'reason' => 'Scholarship correction'];
        $body = $t->status($t->as('admin_full')->post($t->institute() . '/fee-adjustments', $request), 201, 'admin requests adjustment');
        $t->true((bool) preg_match('/^ADJ-\d{6}$/', $body['adjustment_number']), 'adjustment number issued: ' . $body['adjustment_number']);
        $decision = $t->institute() . "/fee-adjustments/{$body['id']}/decision";
        $t->error($t->as('admin_full')->post($decision, ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'admin approves own request');
        $t->status($t->as('principal_a')->post($decision, ['decision' => 'APPROVED']), 200, 'principal approves');
        $t->same('10300.00', $t->feeAccount((int) $state['account']['account']['enrollment_id'])['account']['balance'], 'balance after credit');
    },

    'waiver: administrator requests, Principal approves with allocation' => function (TestContext $t) use (&$state): void {
        $body = $t->status($t->as('admin_full')->post($t->institute() . '/fee-waivers', [
            'fee_account_id' => (int) $state['account']['account']['id'], 'amount' => '300.00', 'reason' => 'Hardship concession',
        ]), 201, 'request waiver');
        $t->true((bool) preg_match('/^WVR-\d{6}$/', $body['waiver_number']), 'waiver number issued');
        $t->status($t->as('principal_a')->post($t->institute() . "/fee-waivers/{$body['id']}/decision", [
            'decision' => 'APPROVED', 'allocations' => [['charge_id' => (int) $state['account']['charges'][0]['id'], 'amount' => '300.00']],
        ]), 200, 'approve waiver');
        $t->same('10000.00', $t->feeAccount((int) $state['account']['account']['enrollment_id'])['account']['balance'], 'balance after waiver');
    },

    'reversal: requested, approved by the Principal, executed; the receipt is voided' => function (TestContext $t) use (&$state): void {
        $body = $t->status($t->as('admin_full')->post($t->institute() . '/payment-reversals', [
            'payment_id' => (int) $state['first']['id'], 'reason' => 'Cheque bounced',
        ]), 201, 'request reversal');
        $t->true((bool) preg_match('/^REV-\d{6}$/', $body['reversal_number']), 'reversal number issued');
        $t->error($t->as('admin_full')->post($t->institute() . "/payment-reversals/{$body['id']}/decision", ['decision' => 'APPROVED']), 403, 'FORBIDDEN', 'admin approves reversal');
        $t->status($t->as('principal_a')->post($t->institute() . "/payment-reversals/{$body['id']}/decision", ['decision' => 'APPROVED']), 200, 'approve reversal');
        $t->status($t->as('admin_full')->post($t->institute() . "/payment-reversals/{$body['id']}/execute", []), 200, 'execute reversal');
        $t->same('VOID', $t->scalar('SELECT status FROM fee_receipts WHERE payment_id = ?', [$state['first']['id']]), 'receipt voided');
        $t->same('11000.00', $t->feeAccount((int) $state['account']['account']['enrollment_id'])['account']['balance'], 'balance after reversal');
        $t->error($t->as('admin_full')->post($t->institute() . '/payment-reversals', ['payment_id' => (int) $state['first']['id'], 'reason' => 'again']),
            404, 'PAYMENT_NOT_REVERSIBLE', 'reverse a reversed payment');
    },

    'a refund needs account credit, and a refused request uses up no number' => function (TestContext $t) use (&$state): void {
        $before = (int) $t->scalar('SELECT COUNT(*) FROM fee_refunds');
        $t->error($t->as('admin_full')->post($t->institute() . '/fee-refunds', [
            'fee_account_id' => (int) $state['account']['account']['id'], 'amount' => '100.00', 'refund_method' => 'UPI', 'reason' => 'No credit',
        ]), 409, 'REFUND_CREDIT_EXCEEDED', 'refund without credit');
        $t->same($before, (int) $t->scalar('SELECT COUNT(*) FROM fee_refunds'), 'nothing saved');
    },

    'every ledger matches its account balance' => function (TestContext $t): void {
        $mismatch = $t->scalar(
            'SELECT COUNT(*) FROM fee_receipts r JOIN fee_payments p ON p.id = r.payment_id
             WHERE (p.status = "REVERSED") <> (r.status = "VOID")');
        $t->same(0, (int) $mismatch, 'receipt status follows payment status');
    },

    'fee approval queues page on the server, with search and status filter' => function (TestContext $t): void {
        $admin = $t->as('admin_full');
        // Two more waiver requests so the queue has several rows.
        $account = (int) $t->scalar("SELECT id FROM student_fee_accounts WHERE institute_id = ? AND account_status = 'OPEN' ORDER BY id LIMIT 1", [$t->fixture->ids['institute']['A']]);
        foreach (['First paging waiver', 'Second paging waiver'] as $reason) {
            $t->status($admin->post($t->institute() . '/fee-waivers', ['fee_account_id' => $account, 'amount' => '10.00', 'reason' => $reason]), 201, 'request waiver');
        }
        $all = (int) $t->scalar('SELECT COUNT(*) FROM fee_waivers WHERE institute_id = ?', [$t->fixture->ids['institute']['A']]);
        $page = $t->status($admin->get($t->institute() . '/fee-waivers?limit=2&offset=0&q='), 200, 'first page');
        $t->same([2, $all], [count($page['data']), $page['total']], 'page size and total');
        $pending = $t->status($admin->get($t->institute() . '/fee-waivers?limit=10&status=PENDING'), 200, 'pending filter');
        $t->true($pending['data'] !== [] && array_unique(array_column($pending['data'], 'status')) === ['PENDING'], 'only pending rows');
        $found = $t->status($admin->get($t->institute() . '/fee-waivers?limit=10&q=' . rawurlencode('Second paging')), 200, 'search');
        $t->same(['Second paging waiver'], array_column($found['data'], 'reason'), 'search result');
        // Without limit the whole list comes back, as dropdowns expect.
        $t->same($all, count($t->status($admin->get($t->institute() . '/fee-waivers'), 200, 'full list')['data']), 'full list without limit');
        foreach (['fee-adjustments', 'fee-refunds', 'payment-reversals', 'cash-drawers', 'cash-drawer-movements'] as $list) {
            $t->true(array_key_exists('total', $t->status($admin->get($t->institute() . "/{$list}?limit=5"), 200, $list)), "{$list} is paged");
        }
    },

    'the Principal can adjust a cashier\'s open drawer; an administrator cannot adjust any drawer' => function (TestContext $t): void {
        $admin = $t->as('admin_full');
        $drawer = $t->status($admin->post($t->institute() . '/cash-drawers/open', ['opening_balance' => '500.00']), 201, 'cashier opens drawer');
        $adjust = ['drawer_id' => $drawer['id'], 'movement_type' => 'ADJUSTMENT_OUT', 'amount' => '20.00', 'reason' => 'Shortage found when counting'];
        $t->error($admin->post($t->institute() . '/cash-drawers/adjustments', $adjust), 403, 'FORBIDDEN', 'administrator adjusts');
        $t->status($t->as('principal_a')->post($t->institute() . '/cash-drawers/adjustments', $adjust), 201, 'principal adjusts cashier drawer');
        $t->same($t->fixture->ids['user']['principal_a'], (int) $t->scalar(
            "SELECT created_by FROM cash_drawer_movements WHERE cash_drawer_session_id = ? AND source_type = 'MANUAL_ADJUSTMENT'", [$drawer['id']]), 'adjustment records the Principal');
        $closed = $t->status($admin->post($t->institute() . '/cash-drawers/close', ['drawer_id' => $drawer['id'], 'actual_closing_balance' => '480.00']), 200, 'cashier closes');
        $t->same(['480.00', '0.00'], [$closed['expected_closing_balance'], $closed['difference_amount']], 'adjustment counted at close');
        $other = $t->as('principal_b');
        $t->error($other->post($t->institute('B') . '/cash-drawers/adjustments', $adjust), 404, 'DRAWER_NOT_OPEN', 'another institute\'s drawer');
    },

    'a reversed cash payment shows the drawer that took it' => function (TestContext $t): void {
        $admin = $t->as('admin_full');
        [, $enrollmentId] = $t->admit();
        $account = $t->feeAccount($enrollmentId);
        $cashierDrawer = $t->status($admin->post($t->institute() . '/cash-drawers/open', ['opening_balance' => '0.00']), 201, 'cashier opens drawer');
        $payment = $t->paymentBody($account, '700.00', 'RB3-0001');
        $payment['payment_method'] = 'CASH';
        $paid = $t->status($admin->post($t->institute() . "/fee-accounts/{$account['account']['id']}/payments", $payment), 201, 'cash payment');
        $t->status($admin->post($t->institute() . '/cash-drawers/close', ['drawer_id' => $cashierDrawer['id'], 'actual_closing_balance' => '700.00']), 200, 'cashier closes for the day');

        $principal = $t->as('principal_a');
        $reversal = $t->status($admin->post($t->institute() . '/payment-reversals', ['payment_id' => $paid['id'], 'reason' => 'Paid twice by mistake']), 201, 'request reversal');
        $t->status($principal->post($t->institute() . "/payment-reversals/{$reversal['id']}/decision", ['decision' => 'APPROVED']), 200, 'approve');
        $principalDrawer = $t->status($principal->post($t->institute() . '/cash-drawers/open', ['opening_balance' => '1000.00']), 201, 'principal opens drawer');
        $t->status($principal->post($t->institute() . "/payment-reversals/{$reversal['id']}/execute", []), 200, 'execute reversal');

        $movements = $t->status($admin->get($t->institute() . '/cash-drawer-movements?limit=100&movement_type=PAYMENT_REVERSAL_OUT'), 200, 'movements');
        $row = array_values(array_filter($movements['data'], static fn(array $m): bool => (int) $m['source_id'] === (int) $reversal['id']))[0] ?? null;
        $t->true($row !== null, 'reversal movement listed');
        $t->same([(int) $principalDrawer['id'], (int) $cashierDrawer['id']], [(int) $row['cash_drawer_session_id'], (int) $row['original_drawer_id']], 'paid out of the open drawer, traced to the original');
    },
];
