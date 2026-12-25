<?php
declare(strict_types=1);

// Fee of a trade category and session: which structure an admission gets and what its account is charged.
// Run after the API suite on the same dedicated TEST_DB_NAME disposable database. Everything is rolled back.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Fees/FeeApi.php';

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
    $db->prepare('INSERT INTO fee_structures (institute_id, cts_trade_id, trade_category, session_year, structure_code, structure_name, version_no, effective_from, status, activated_by, activated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($status === 'DRAFT' ? 'NULL' : 'UTC_TIMESTAMP()') . ')')
        ->execute([$institute, $year === null ? $case['cts_trade_id'] : null, $year === null ? null : 'ENGINEERING', $year, "CAT-{$year}", 'x', $version, $from, $status, $user]);
    $id = (int) $db->lastInsertId();
    foreach ([[$heads[0], $training], [$heads[1], '413.00'], ...($year === 2025 ? [[$heads[2], '2000.00']] : [])] as [$head, $amount]) {
        $db->prepare('INSERT INTO fee_structure_items (institute_id, fee_structure_id, fee_head_id, amount) VALUES (?, ?, ?, ?)')->execute([$institute, $id, $head, $amount]);
    }
    return $id;
};
// The database is kept out of the way of earlier suites: sessions far ahead, no other activated structure.
$db->exec('UPDATE academic_sessions SET session_year = session_year + 50');
$db->exec("UPDATE fee_structures SET status = 'INACTIVE', activated_at = NULL");
$db->prepare("UPDATE cts_trades SET trade_category = 'ENGINEERING' WHERE id = ?")->execute([$case['cts_trade_id']]);

$session(2024);
$old = $structure(null, 901, 'INACTIVE', '2023-04-01', '44000.00');
$check($applies('2024-08-01') === $old, 'Before any category fee, the trade-wise fee of the admission date applies');
$year2025 = $structure(2025, 1, 'INACTIVE', '2025-04-01', '28665.00');
$year2026 = $structure(2026, 1, 'INACTIVE', '2026-04-01', '30000.00');
$check($applies('2024-08-01') === $old, 'A session before the first category fee keeps the trade-wise fee');
$session(2025);
$check($applies('2025-08-01') === $year2025 && $applies('2026-07-01') === $year2025, 'The batch session decides, not the admission date');
$session(2026);
$second = $structure(2026, 2, 'ACTIVE', '2026-04-01', '30098.00');
$structure(2026, 3, 'DRAFT', '2026-04-01', '1.00');
$check($applies('2026-05-06') === $second, 'The latest activated version applies and a draft does not');
$session(2027);
$check($applies('2027-08-01') === null, 'A session without its own fee gets none, not an older rate');
$db->prepare('UPDATE cts_trades SET trade_category = NULL WHERE id = ?')->execute([$case['cts_trade_id']]);
$check($applies('2027-08-01') === $old, 'A trade without a category keeps its trade-wise fee');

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
[$total, $lines] = $charged($second, 12);
$check($total === '30511.00' && array_column($lines, 0) === ['T-CAT', 'E-CAT'], 'A one-year trade is charged one year', $total);
[$total] = $charged($second, 6);
$check($total === '15462.00', 'A six-month trade pays half the training fee and the full examination fee', $total);
[$total, $lines] = $charged($old, 24);
$check($total === '44413.00' && count($lines) === 2, 'A trade-wise fee is still charged once for the whole course', $total);
$db->rollBack();

echo "Passed: {$passed}  Failed: {$failed}\n";
exit($failed ? 1 : 0);
