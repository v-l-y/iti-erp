<?php
declare(strict_types=1);

// Read-only preflight for consolidated schema table inventory and critical definitions.
// Never applies migrations or changes student/financial records.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $db = Database::connection();
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schema === false || preg_match_all('/^CREATE TABLE\s+`?([A-Za-z0-9_]+)`?/mi', $schema, $matches) === false) {
        throw new RuntimeException('Could not read the consolidated schema table list.');
    }
    $expectedTables = array_values(array_unique($matches[1]));
    $actualTables = $db->query(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    )->fetchAll(PDO::FETCH_COLUMN);
    $missingTables = array_values(array_diff($expectedTables, $actualTables));
    $allGood = $missingTables === [];
    echo ($allGood ? '[OK] ' : '[UPGRADE NEEDED] ')
        . 'schema table inventory (' . count($expectedTables) . ' expected)'
        . ($missingTables ? ': missing ' . implode(', ', $missingTables) : '') . PHP_EOL;

    $indexQuery = $db->prepare(
        'SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
         ORDER BY INDEX_NAME, SEQ_IN_INDEX'
    );
    $indexQuery->execute(['students']);
    $indexes = [];
    foreach ($indexQuery->fetchAll() as $row) {
        $name = (string) $row['INDEX_NAME'];
        $indexes[$name]['columns'][] = (string) $row['COLUMN_NAME'];
        $indexes[$name]['non_unique'] = (int) $row['NON_UNIQUE'];
    }
    $indexChecks = [
        'uq_student_mobile' => [0, ['mobile_number']],
        'uq_student_email' => [0, ['email']],
        'uq_student_uid' => [0, ['institute_id', 'uid_number']],
        'uq_student_apaar' => [0, ['institute_id', 'apaar_id']],
    ];
    foreach ($indexChecks as $name => [$nonUnique, $columns]) {
        $good = isset($indexes[$name])
            && $indexes[$name]['non_unique'] === $nonUnique
            && $indexes[$name]['columns'] === $columns;
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . $name . PHP_EOL;
        $allGood = $allGood && $good;
    }

    $columnQuery = $db->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $columnQuery->execute(['fee_payments']);
    $paymentCols = [];
    foreach ($columnQuery->fetchAll() as $row) {
        $paymentCols[$row['COLUMN_NAME']] = $row['COLUMN_TYPE'];
    }
    foreach (['idempotency_key', 'request_fingerprint', 'posting_balance'] as $name) {
        $good = isset($paymentCols[$name]);
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_payments.' . $name . PHP_EOL;
        $allGood = $allGood && $good;
    }
    $indexQuery->execute(['fee_payments']);
    $paymentIndexes = [];
    foreach ($indexQuery->fetchAll() as $row) {
        $name = (string) $row['INDEX_NAME'];
        $paymentIndexes[$name]['columns'][] = (string) $row['COLUMN_NAME'];
        $paymentIndexes[$name]['non_unique'] = (int) $row['NON_UNIQUE'];
    }
    $good = isset($paymentIndexes['uq_payment_idempotency'])
        && $paymentIndexes['uq_payment_idempotency']['non_unique'] === 0
        && $paymentIndexes['uq_payment_idempotency']['columns'] === ['institute_id', 'idempotency_key'];
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_payments.uq_payment_idempotency' . PHP_EOL;
    $allGood = $allGood && $good;
    $paymentKeyNullability = $db->prepare(
        "SELECT IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fee_payments' AND COLUMN_NAME = 'idempotency_key'"
    );
    $paymentKeyNullability->execute();
    $good = $paymentKeyNullability->fetchColumn() === 'NO';
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_payments.idempotency_key NOT NULL' . PHP_EOL;
    $allGood = $allGood && $good;

    $columnQuery->execute(['fee_due_updates']);
    $dueCols = [];
    foreach ($columnQuery->fetchAll() as $row) {
        $dueCols[$row['COLUMN_NAME']] = $row['COLUMN_TYPE'];
    }
    $source = (string) ($dueCols['change_source'] ?? '');
    $good = str_contains($source, "'WAIVER'") && str_contains($source, "'ADJUSTMENT'");
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_due_updates.change_source' . PHP_EOL;
    $allGood = $allGood && $good;

    $columnQuery->execute(['admissions']);
    $admissionColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
    foreach (['active_admission_undertaking_received', 'recorded_admission_reference',
        'portal_status', 'portal_reference', 'portal_updated_at', 'portal_updated_by'] as $name) {
        $good = in_array($name, $admissionColumns, true);
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . "admissions.{$name}" . PHP_EOL;
        $allGood = $allGood && $good;
    }



    foreach ([
        'students' => ['address_line', 'address_district', 'address_state', 'address_pin_code', 'tenth_board',
            'tenth_roll_number', 'tenth_passing_year', 'tenth_marks_percentage', 'tenth_science_mathematics', 'tenth_subject_basis'],
        'cts_trades' => ['entry_qualification', 'entry_subjects', 'minimum_age_years'],
        'student_exam_attempts' => ['attendance_percentage', 'attendance_relaxation_reason'],
    ] as $table => $names) {
        $columnQuery->execute([$table]);
        $tableColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
        foreach ($names as $name) {
            $good = in_array($name, $tableColumns, true);
            echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . "{$table}.{$name} (bin/upgrade-regulatory-schema.php)" . PHP_EOL;
            $allGood = $allGood && $good;
        }
    }

    $columnQuery->execute(['users']);
    $userCols = [];
    foreach ($columnQuery->fetchAll() as $row) {
        $userCols[$row['COLUMN_NAME']] = true;
    }
    foreach (['username', 'must_change_password'] as $name) {
        $good = isset($userCols[$name]);
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'users.' . $name . PHP_EOL;
        $allGood = $allGood && $good;
    }

    if (!$allGood) {
        fwrite(STDERR, "Back up first. Inspect SHOW INDEX/SHOW COLUMNS and apply only missing upgrades; do not reset the database.\n");
        exit(2);
    }
    echo "Schema upgrade preflight: all expected definitions present.\n";
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Schema preflight failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
