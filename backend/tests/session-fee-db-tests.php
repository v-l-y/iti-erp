<?php
declare(strict_types=1);

// Fee of a trade and session: which structure an admission gets and what its account is charged.
// Run after the API suite on the same dedicated TEST_DB_NAME disposable database. Everything is rolled back.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Fees/FeeApi.php';
require_once __DIR__ . '/../src/Modules/Fees/FeeReminders.php';
require_once __DIR__ . '/../src/Modules/Fees/LeaverFee.php';

$name = (string) ApiConfig::get('DB_NAME');
if (ApiConfig::get('APP_ENV') !== 'testing' || getenv('TEST_DB_DISPOSABLE') !== '1' || $name !== getenv('TEST_DB_NAME')
    || preg_match('/\Aiti_erp_test(?:_[a-z0-9]+)?\z/i', $name) !== 1) {
    fwrite(STDERR, "Category fee tests require APP_ENV=testing and the matching dedicated TEST_DB_NAME.\n");
    exit(2);
}
$db = Database::connection();
$passed = $failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo $ok ? '  PASS ' : '  FAIL ', $label, $ok || $detail === '' ? '' : " - {$detail}", "\n";
};
$db->beginTransaction();
$case = $db->query("SELECT e.id enrollment_id, e.institute_id, a.batch_id, a.admitted_on, u.cts_trade_id, y.id session_id
    FROM enrollments e JOIN admissions a ON a.id = e.admission_id JOIN batches b ON b.id = a.batch_id
    JOIN itsu_register g ON g.id = b.itsu_register_id JOIN trade_units u ON u.id = g.trade_unit_id
    JOIN academic_intakes i ON i.id = b.academic_intake_id JOIN academic_sessions y ON y.id = i.academic_session_id
    LEFT JOIN student_fee_accounts f ON f.enrollment_id = e.id WHERE f.id IS NULL ORDER BY e.id LIMIT 1")->fetch();
if (!$case) {
    fwrite(STDERR, "No enrollment without a fee account: run the API suite first.\n");
    exit(1);
}
$institute = (int) $case['institute_id'];
$batch = (int) $case['batch_id'];
$user = (int) $db->query("SELECT MIN(id) FROM users")->fetchColumn();
$applies = static fn(string $date): ?int => FeeApi::structureForBatch($db, $institute, $batch, $date);
$session = static fn(int $year) => $db->prepare('UPDATE academic_sessions SET session_year = ? WHERE id = ?')->execute([$year, $case['session_id']]);
$structure = static function (?int $year, int $version, string $status, string $from, string $training) use ($db, $institute, $case, $user): int {
    static $heads = null;
    if ($heads === null) {
        foreach ([['T-CAT', 'TRAINING'], ['E-CAT', 'EVERY_YEAR'], ['A-CAT', 'FIRST_YEAR']] as [$code, $basis]) {
            $db->prepare('INSERT INTO fee_heads (institute_id, head_code, head_name, charge_basis) VALUES (?, ?, ?, ?)')->execute([$institute, $code, $code, $basis]);
            $heads[] = (int) $db->lastInsertId();
        }
    }
    $db->prepare('INSERT INTO fee_structures (institute_id, cts_trade_id, session_year, structure_code, structure_name, version_no, effective_from, status, activated_by, activated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($status === 'DRAFT' ? 'NULL' : 'UTC_TIMESTAMP()') . ')')
        ->execute([$institute, $case['cts_trade_id'], $year, "CAT-{$year}", 'x', $version, $from, $status, $user]);
    $id = (int) $db->lastInsertId();
    foreach ([[$heads[0], $training], [$heads[1], '413.00'], ...($year === 2025 ? [[$heads[2], '2000.00']] : [])] as [$head, $amount]) {
        $db->prepare('INSERT INTO fee_structure_items (institute_id, fee_structure_id, fee_head_id, amount) VALUES (?, ?, ?, ?)')->execute([$institute, $id, $head, $amount]);
    }
    return $id;
};
// The database is kept out of the way of earlier suites: sessions far ahead, no other activated structure.
$db->exec('UPDATE academic_sessions SET session_year = session_year + 50');
$db->exec("UPDATE fee_structures SET status = 'INACTIVE', activated_at = NULL");

$session(2024);
$old = $structure(null, 901, 'INACTIVE', '2023-04-01', '44000.00');
$check($applies('2024-08-01') === $old, 'Before any session fee, the whole-course fee of the admission date applies');
$year2025 = $structure(2025, 902, 'INACTIVE', '2025-04-01', '28665.00');
$year2026 = $structure(2026, 903, 'INACTIVE', '2026-04-01', '30000.00');
$check($applies('2024-08-01') === $old, 'A session before the first session fee keeps the whole-course fee');
$session(2025);
$check($applies('2025-08-01') === $year2025 && $applies('2026-07-01') === $year2025, 'The batch session decides, not the admission date');
$session(2026);
$second = $structure(2026, 904, 'ACTIVE', '2026-04-01', '30098.00');
$structure(2026, 905, 'DRAFT', '2026-04-01', '1.00');
$check($applies('2026-05-06') === $second, 'The latest activated version applies and a draft does not');
$session(2027);
$check($applies('2027-08-01') === null, 'A session without its own fee gets none, not an older rate');

$charged = static function (int $structureId, int $months) use ($db, $institute, $case, $user): array {
    $db->exec('SAVEPOINT one');
    $db->prepare('UPDATE cts_trades SET duration_months = ? WHERE id = ?')->execute([$months, $case['cts_trade_id']]);
    $account = FeeApi::postFeeAccount($db, $institute, (int) $case['enrollment_id'], $structureId, $user);
    $charges = $db->query("SELECT description, amount FROM student_fee_charges WHERE student_fee_account_id = {$account} ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    $ledger = $db->query("SELECT SUM(debit_amount) FROM student_fee_ledger_entries WHERE student_fee_account_id = {$account}")->fetchColumn();
    $db->exec('ROLLBACK TO SAVEPOINT one');
    return [$ledger, $charges];
};
[$total, $lines] = $charged($second, 24);
$check($total === '61022.00' && array_column($lines, 0) === ['T-CAT - Year 1', 'E-CAT - Year 1', 'T-CAT - Year 2', 'E-CAT - Year 2'],
    'A two-year trade is charged for both years, first year first', $total . ' ' . json_encode($lines));
[$total] = $charged($year2025, 24);
$check($total === '60156.00', 'A first-year head is charged once', $total);
// A reminder asks for a course year's fee once that year's training starts.
$laterYear = [];
$reminded = static function (int $structureId, int $months, string $yearTwoStart, string $credit = '0.00', string $offYearTwo = '0.00') use ($db, $institute, $case, $batch, $user, &$laterYear): ?array {
    $db->exec('SAVEPOINT remind');
    $db->prepare('UPDATE cts_trades SET duration_months = ? WHERE id = ?')->execute([$months, $case['cts_trade_id']]);
    $db->prepare("UPDATE batch_course_years SET planning_status = 'PLANNED', training_start_date = NULL, expected_end_date = NULL WHERE batch_id = ?")->execute([$batch]);
    $db->prepare('UPDATE academic_intakes i JOIN batches b ON b.academic_intake_id = i.id
        SET i.training_start_date = DATE_SUB(?, INTERVAL 1 YEAR), i.training_period_end_date = ? WHERE b.id = ?')->execute([$yearTwoStart, $yearTwoStart, $batch]);
    $laterBefore = Money::parseCents(FeeReminders::laterYearFee($db, $institute));
    $account = FeeApi::postFeeAccount($db, $institute, (int) $case['enrollment_id'], $structureId, $user);
    if ($credit !== '0.00') $db->prepare("INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
        VALUES (?, ?, 'PAYMENT', 'PAYMENT', 999999999, 0, ?, UTC_TIMESTAMP(), ?)")->execute([$institute, $account, $credit, $user]);
    if ($offYearTwo !== '0.00') $db->prepare("INSERT INTO student_fee_charge_adjustments (institute_id, student_fee_account_id, student_fee_charge_id, adjustment_number, adjustment_type, amount, reason, status, requested_by, approved_by, approved_at)
        SELECT institute_id, student_fee_account_id, id, 'T-ADJ', 'CREDIT', ?, 'x', 'APPROVED', ?, ?, UTC_TIMESTAMP() FROM student_fee_charges
        WHERE student_fee_account_id = ? AND description = 'T-CAT - Year 2'")->execute([$offYearTwo, $user, $user, $account]);
    $row = FeeReminders::owing($db, $institute, $account)[0] ?? null;
    $laterYear[] = Money::formatCents(Money::parseCents(FeeReminders::laterYearFee($db, $institute)) - $laterBefore);
    $db->exec('ROLLBACK TO SAVEPOINT remind');
    return $row === null ? null : [$row['balance'], $row['total_balance']];
};
$day = static fn(int $offset): string => (new DateTimeImmutable("{$offset} days", new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
foreach ([
    ['The second year is not asked for before it starts', $reminded($second, 24, $day(1)), ['30511.00', '61022.00']],
    ['It is asked for from the day it starts', $reminded($second, 24, $day(0)), ['61022.00', '61022.00']],
    ['A part payment lowers what is due now', $reminded($second, 24, $day(1), '10000.00'), ['20511.00', '51022.00']],
    ['With the first year paid there is no reminder yet', $reminded($second, 24, $day(1), '30511.00'), null],
    ['A second-year fee paid and then taken off lowers what is due now', $reminded($second, 24, $day(1), '60196.00', '60196.00'), ['413.00', '826.00']],
    ['A one-year trade is asked for in full', $reminded($second, 12, $day(1)), ['30511.00', '30511.00']],
    ['An older whole-course fee is asked for in full', $reminded($old, 24, $day(1)), ['44413.00', '44413.00']],
] as [$label, $got, $want]) $check($got === $want, $label, json_encode($got));
$check($laterYear === ['30511.00', '0.00', '30511.00', '30511.00', '413.00', '0.00', '0.00'],
    'The Fee Report counts the rest as the fee of a later course year', json_encode($laterYear));
// A trainee who left does not owe the course years that had not started on that day (India time).
$leaver = static function (int $structureId, string $yearTwoStart, ?string $leftAt, string $status = 'WITHDRAWN') use ($db, $institute, $case, $batch, $user): array {
    $db->exec('SAVEPOINT leaver');
    $db->prepare('UPDATE cts_trades SET duration_months = 24 WHERE id = ?')->execute([$case['cts_trade_id']]);
    $db->prepare("UPDATE batch_course_years SET planning_status = 'PLANNED', training_start_date = NULL, expected_end_date = NULL WHERE batch_id = ?")->execute([$batch]);
    $db->prepare('UPDATE academic_intakes i JOIN batches b ON b.academic_intake_id = i.id
        SET i.training_start_date = DATE_SUB(?, INTERVAL 1 YEAR), i.training_period_end_date = ? WHERE b.id = ?')->execute([$yearTwoStart, $yearTwoStart, $batch]);
    $account = FeeApi::postFeeAccount($db, $institute, (int) $case['enrollment_id'], $structureId, $user);
    $db->prepare("INSERT INTO student_fee_charge_adjustments (institute_id, student_fee_account_id, student_fee_charge_id, adjustment_number, adjustment_type, amount, reason, status, requested_by, approved_by, approved_at)
        SELECT institute_id, student_fee_account_id, id, 'T-LEFT', 'CREDIT', 100, 'x', 'APPROVED', ?, ?, UTC_TIMESTAMP() FROM student_fee_charges
        WHERE student_fee_account_id = ? AND description = 'T-CAT - Year 2'")->execute([$user, $user, $account]);
    if ($leftAt !== null) $db->prepare("UPDATE enrollments SET status = ?, ended_at = ?, ended_by = ?, ended_reason = 'x' WHERE id = ?")->execute([$status, $leftAt, $user, $case['enrollment_id']]);
    $charges = LeaverFee::charges($db, $institute, $account);
    $listed = $db->query('SELECT ' . LeaverFee::COLUMN . " FROM student_fee_accounts a JOIN enrollments e ON e.id = a.enrollment_id WHERE a.id = {$account}")->fetchColumn();
    $db->exec('ROLLBACK TO SAVEPOINT leaver');
    return [$charges === null ? null : Money::formatCents(array_sum($charges)), Money::formatCents(Money::parseCents((string) $listed))];
};
foreach ([
    ['A trainee who left before the second year does not owe it, less what was taken off already', $leaver($second, $day(-10), $day(-20) . ' 05:00:00'), ['30411.00', '30411.00']],
    ['One who left after it started owes it', $leaver($second, $day(-10), $day(-5) . ' 05:00:00'), ['0.00', '0.00']],
    ['The leaving day is the day in India', $leaver($second, $day(-10), $day(-11) . ' 19:00:00'), ['0.00', '0.00']],
    ['A cancelled enrollment is the same', $leaver($second, $day(30), $day(-1) . ' 05:00:00', 'CANCELLED'), ['30411.00', '30411.00']],
    ['A trainee on the course keeps the whole fee', $leaver($second, $day(30), null), [null, '0.00']],
    ['An older whole-course fee is not split', $leaver($old, $day(30), $day(-1) . ' 05:00:00'), ['0.00', '0.00']],
] as [$label, $got, $want]) $check($got === $want, $label, json_encode($got));

[$total, $lines] = $charged($second, 12);
$check($total === '30511.00' && array_column($lines, 0) === ['T-CAT', 'E-CAT'], 'A one-year trade is charged one year', $total);
[$total] = $charged($second, 6);
$check($total === '15462.00', 'A six-month trade pays half the training fee and the full examination fee', $total);
[$total, $lines] = $charged($old, 24);
$check($total === '44413.00' && count($lines) === 2, 'A whole-course fee is still charged once for the whole course', $total);
// Waivers: by percent, on the training fee or one year, and the institute's concessions for a trainee's group.
$student = $db->query("SELECT student_id FROM enrollments WHERE id = {$case['enrollment_id']}")->fetchColumn();
$db->prepare("UPDATE students SET gender = 'FEMALE', category = 'SC', state_reservation_category = 'SC', bihar_domicile = 1 WHERE id = ?")->execute([$student]);
$db->prepare('UPDATE cts_trades SET duration_months = 24 WHERE id = ?')->execute([$case['cts_trade_id']]);
$concession = static fn(string $name, string $group, string $percent, ?int $year = null) => $db->prepare(
    "INSERT INTO fee_concessions (institute_id, concession_name, applies_to, percent, course_year) VALUES (?, ?, ?, ?, ?)")->execute([$institute, $name, $group, $percent, $year]);
$concession('T Girls', 'FEMALE', '10.00', 1);
$concession('T SC ST', 'SC_ST', '10.00');
$concession('T PwD', 'PWD', '50.00');
$concession('T Staff', 'CHOSEN', '90.00');
$account = FeeApi::postFeeAccount($db, $institute, (int) $case['enrollment_id'], $second, $user);
$made = $db->query("SELECT w.amount, w.status, c.concession_name FROM fee_waivers w JOIN fee_concessions c ON c.id = w.fee_concession_id WHERE w.student_fee_account_id = {$account}")->fetchAll(PDO::FETCH_NUM);
$check($made === [['6020.00', 'PENDING', 'T SC ST']], 'A new account asks once, for the highest concession of the trainee', json_encode($made));
$splitOf = static function (int $amount, string $scope, ?int $year, array $pending = [], bool $nextYear = false) use ($db, $institute, $account): array|string {
    try {
        $split = FeePosting::waiverSplit($db, $institute, $account, $amount, $pending, $scope, $year, $nextYear);
    } catch (FeePostingException $error) {
        return $error->errorCode;
    }
    $names = $db->query("SELECT id, description FROM student_fee_charges WHERE student_fee_account_id = {$account}")->fetchAll(PDO::FETCH_KEY_PAIR);
    return array_combine(array_map(static fn(int $id): string => $names[$id], array_keys($split)), array_values($split));
};
foreach ([
    ['A waiver on the training fee of the first year', $splitOf(500000, 'TRAINING', 1), ['T-CAT - Year 1' => 500000]],
    ['A waiver on the training fee is shared by both years', $splitOf(500000, 'TRAINING', null), ['T-CAT - Year 1' => 250000, 'T-CAT - Year 2' => 250000]],
    ['An odd amount is shared in whole rupees', $splitOf(573300, 'TRAINING', null), ['T-CAT - Year 1' => 286700, 'T-CAT - Year 2' => 286600]],
    ['The whole fee of the second year can be waived', $splitOf(3051100, 'ALL', 2), ['T-CAT - Year 2' => 3009800, 'E-CAT - Year 2' => 41300]],
    ['What does not fit in the first year goes to the second year on approval', $splitOf(3100000, 'TRAINING', 1, [], true), ['T-CAT - Year 1' => 3009800, 'T-CAT - Year 2' => 90200]],
    ['A second request cannot count on fee that a waiting one takes', $splitOf(2000000, 'TRAINING', 1, [['amount' => '20000.00', 'charge_scope' => 'TRAINING', 'course_year' => 1]]), 'WAIVER_VALIDATION_FAILED'],
    ['A request that still fits beside a waiting one is taken', $splitOf(1009800, 'TRAINING', 1, [['amount' => '20000.00', 'charge_scope' => 'TRAINING', 'course_year' => 1]]), ['T-CAT - Year 1' => 1009800]],
    ['A waiver above the fee it covers is refused', $splitOf(3009801, 'TRAINING', 1), 'WAIVER_VALIDATION_FAILED'],
] as [$label, $got, $want]) $check($got === $want, $label, json_encode($got));
// Once the first year is paid, the due date moves to the day the second year starts.
$db->prepare("UPDATE batch_course_years SET planning_status = 'PLANNED', training_start_date = NULL, expected_end_date = NULL WHERE batch_id = ?")->execute([$batch]);
$db->prepare('UPDATE academic_intakes i JOIN batches b ON b.academic_intake_id = i.id
    SET i.training_start_date = DATE_SUB(?, INTERVAL 1 YEAR), i.training_period_end_date = ? WHERE b.id = ?')->execute([$day(100), $day(100), $batch]);
$dueAfter = static fn(int $balance, ?string $requested, ?string $recorded): ?string => FeePosting::dueDateAfter($db, $institute, $account, $balance, $requested, $recorded);
$check($dueAfter(3051101, null, $day(-5)) === $day(-5), 'The due date stays while some of the first year is unpaid');
$check($dueAfter(3051100, null, $day(-5)) === $day(100), 'With the first year paid the due date moves to the start of the second year');
$check($dueAfter(3051100, $day(10), null) === $day(100) && $dueAfter(3051100, null, null) === $day(100), 'So does a date given with the payment, or none');
$check($dueAfter(3051100, null, $day(130)) === $day(130) && $dueAfter(0, null, $day(130)) === null, 'A later date stays, and a paid account has none');
$moved = static fn(?string $from) => $db->prepare("INSERT INTO fee_due_updates (institute_id, student_fee_account_id, previous_due_date, next_due_date, change_source, updated_by) VALUES (?, ?, ?, ?, 'PAYMENT', ?)")
    ->execute([$institute, $account, $from, $day(100), $user]);
$moved($day(-5));
$check($dueAfter(6102200, null, $day(100)) === $day(-5), 'A reversal that makes the first year due again brings the old date back');
$moved(null);
$check($dueAfter(6102200, null, $day(100)) === $day(0), 'Without an old date it is due from today');
$percent = static fn(string $value, string $scope, ?int $year): int => FeePosting::percentAmount($db, $institute, $account, ['percent' => $value, 'charge_scope' => $scope, 'course_year' => $year]);
$check($percent('10.00', 'TRAINING', 1) === 301000 && $percent('100.00', 'ALL', null) === 6102200, 'A percent is of the fee it covers, to the nearest rupee');
$db->rollBack();

echo "Passed: {$passed}  Failed: {$failed}\n";
exit($failed ? 1 : 0);
