<?php
declare(strict_types=1);

// Checks who gets a fee reminder. Uses one fee account of the disposable database (run the API suite first) inside
// a transaction that is rolled back.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
require_once __DIR__ . '/../src/Modules/Fees/FeeReminders.php';

$databaseName = ApiConfig::get('DB_NAME');
if (ApiConfig::get('APP_ENV') !== 'testing' || getenv('TEST_DB_DISPOSABLE') !== '1'
    || !is_string($databaseName) || $databaseName !== getenv('TEST_DB_NAME')
    || preg_match('/\Aiti_erp_test(?:_[a-z0-9]+)?\z/i', $databaseName) !== 1) {
    fwrite(STDERR, "Fee reminder tests require APP_ENV=testing and the matching dedicated TEST_DB_NAME.\n");
    exit(2);
}

$pdo = Database::connection();
$failed = 0;
$account = $pdo->query(
    'SELECT a.id, a.institute_id, a.created_at, e.student_id FROM student_fee_accounts a JOIN enrollments e ON e.id = a.enrollment_id ORDER BY a.id LIMIT 1'
)->fetch() ?: throw new RuntimeException('No fee account exists; run the API suite before this test.');
[$id, $institute] = [(int) $account['id'], (int) $account['institute_id']];
$actor = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
$day = static fn(int $offset): string => (new DateTimeImmutable("{$offset} days", new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$run = static function (string $sql, array $params) use ($pdo): int {
    $pdo->prepare($sql)->execute($params);
    return (int) $pdo->lastInsertId();
};
$sequence = 0;
// $minutesAgo orders the steps; a payment that names a due date records it as the payment screen does.
$pay = static function (int $minutesAgo, ?string $from, ?string $to, string $status = 'POSTED') use ($pdo, $run, $institute, $id, $actor, &$sequence): void {
    $key = 'reminder-test-' . ++$sequence;
    $at = gmdate('Y-m-d H:i:s', time() - 60 * $minutesAgo);
    $current = $pdo->prepare('SELECT next_due_date FROM student_fee_accounts WHERE id = ?');
    $current->execute([$id]);
    $agreedDue = $to ?? $current->fetchColumn();
    $payment = $run("INSERT INTO fee_payments (institute_id, student_fee_account_id, payment_number, idempotency_key, amount, payment_method, reference_number, payment_date, status, collected_by, created_at, agreed_due_date)
        VALUES (?, ?, ?, ?, 1, 'UPI', ?, ?, ?, ?, ?, ?)", [$institute, $id, $key, $key, $key, $at, $status, $actor, $at, $agreedDue]);
    if ($to !== null) $run("INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, updated_by, created_at)
        VALUES (?, ?, ?, ?, ?, 'PAYMENT', ?, ?)", [$institute, $id, $payment, $from, $to, $actor, $at]);
};
$principalChanges = static fn(int $minutesAgo, string $from, string $to) => $run(
    "INSERT INTO fee_due_updates (institute_id, student_fee_account_id, previous_due_date, next_due_date, change_source, updated_by, created_at) VALUES (?, ?, ?, ?, 'MANUAL', ?, ?)",
    [$institute, $id, $from, $to, $actor, gmdate('Y-m-d H:i:s', time() - 60 * $minutesAgo)]);
$remind = static fn(string $status, string $createdAt) => $run(
    "INSERT INTO email_outbox (kind, institute_id, student_fee_account_id, recipient_email, status, created_at, expires_at) VALUES ('FEE_REMINDER', ?, ?, 'a@test.local', ?, ?, UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)",
    [$institute, $id, $status, $createdAt]);

/** Runs one case on the account: owes 500, email on record, no payment and no history unless the case adds it. */
$case = static function (string $label, ?string $expected, ?string $due, callable $setup, float $balance = 500, ?string $email = 'trainee@test.local', string $channel = 'EMAIL') use ($pdo, $run, $institute, $id, $account, $actor, &$failed): void {
    $pdo->beginTransaction();
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['fee_due_updates', 'student_fee_ledger_entries', 'fee_payments', 'email_outbox'] as $table) {
            $run("DELETE FROM {$table} WHERE institute_id = ? AND student_fee_account_id = ?", [$institute, $id]);
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $run('UPDATE students SET email = ? WHERE id = ?', [$email, $account['student_id']]);
        $run('UPDATE student_fee_accounts SET next_due_date = ? WHERE id = ?', [$due, $id]);
        $run("INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
            VALUES (?, ?, 'CHARGE', 'CHARGE', 1, ?, ?, UTC_TIMESTAMP(), ?)", [$institute, $id, max($balance, 0), max(-$balance, 0), $actor]);
        $setup();
        $state = FeeReminders::owing($pdo, $institute, $id)[0]['states'][$channel] ?? null;
        $ok = $state === $expected;
    } finally {
        $pdo->rollBack();
    }
    if (!$ok) $failed++;
    echo $ok ? '  PASS ' : '  FAIL ', $label, $ok ? '' : ' - got ' . var_export($state, true), PHP_EOL;
};

$none = static function (): void {};
echo "\n=== FEE REMINDER RULE ===\n";
$case('owes and never paid', 'READY', null, $none);
$case('owes and never paid, even with a due date still ahead', 'READY', $day(20), $none);
$case('nothing to pay', null, null, $none, -1);
$case('last payment agreed a date still ahead', 'DUE_LATER', $day(20), fn() => $pay(10, $day(-5), $day(20)));
$case('the agreed date is today', 'READY', $day(0), fn() => $pay(10, null, $day(0)));
$case('the agreed date has passed', 'READY', $day(-1), fn() => $pay(10, null, $day(-1)));
$case('last payment kept the date agreed earlier, still ahead', 'DUE_LATER', $day(20), function () use ($pay, $day) { $pay(20, null, $day(20)); $pay(10, null, null); });
$case('last payment kept a date that has passed', 'READY', $day(-1), function () use ($pay, $day) { $pay(20, null, $day(-1)); $pay(10, null, null); });
$case('two payments in the same second: the last payment leaves its own later date', 'DUE_LATER', $day(20),
    function () use ($pay, $day) { $pay(10, null, $day(10)); $pay(10, $day(10), $day(20)); });
$case('legacy last payment without a due-date snapshot uses the history fallback', 'DUE_LATER', $day(20),
    function () use ($pay, $day, $pdo, $id) {
        $pay(10, null, $day(20));
        $pdo->prepare('UPDATE fee_payments SET agreed_due_date = NULL WHERE student_fee_account_id = ?')->execute([$id]);
    });
$case('the payment that agreed the date was reversed', 'READY', $day(20), fn() => $pay(10, $day(-5), $day(20), 'REVERSED'));
$case('reversed payment, and the payment before it agreed a passed date', 'READY', $day(20),
    function () use ($pay, $day) { $pay(20, null, $day(-5)); $pay(10, $day(-5), $day(20), 'REVERSED'); });
$case('Principal brought the agreed date forward to a passed day', 'READY', $day(-1),
    function () use ($pay, $principalChanges, $day) { $pay(20, null, $day(20)); $principalChanges(10, $day(20), $day(-1)); });
$case('Principal extended a passed date after the payment', 'READY', $day(20),
    function () use ($pay, $principalChanges, $day) { $pay(20, null, $day(-1)); $principalChanges(10, $day(-1), $day(20)); });
$case('no email on record', 'NO_EMAIL', null, $none, 500, null);
$case('a blank email counts as none', 'NO_EMAIL', null, $none, 500, ' ');
$midnight = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'));
$case('already queued today', 'WAITING', null, fn() => $remind('PENDING', $midnight->format('Y-m-d H:i:s')));
$case('queued yesterday and still waiting', 'WAITING', null, fn() => $remind('PENDING', $midnight->modify('-1 second')->format('Y-m-d H:i:s')));
$case('sent today', 'SENT_TODAY', null, fn() => $remind('SENT', $midnight->format('Y-m-d H:i:s')));
$case('no clear answer today', 'UNCLEAR', null, fn() => $remind('UNCLEAR', gmdate('Y-m-d H:i:s')));
$case('sent yesterday, India time', 'READY', null, fn() => $remind('SENT', $midnight->modify('-1 second')->format('Y-m-d H:i:s')));
$case('today\'s reminder failed', 'FAILED', null, fn() => $remind('FAILED', gmdate('Y-m-d H:i:s')));
$case('an email today does not stop an SMS', 'READY', null, fn() => $remind('SENT', gmdate('Y-m-d H:i:s')), 500, null, 'SMS');
$case('WhatsApp also waits for the agreed date', 'DUE_LATER', $day(20), fn() => $pay(10, null, $day(20)), 500, null, 'WHATSAPP');

echo $failed === 0 ? "\nAll fee reminder checks passed.\n" : "\n{$failed} fee reminder check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
