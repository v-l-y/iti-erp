<?php
declare(strict_types=1);

// Read-only preflight for the consolidated schema and the dated upgrade scripts.
// Never applies migrations or changes student/financial records.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $db = Database::connection();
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
        'idx_student_mobile' => [1, ['institute_id', 'mobile_number']],
        'idx_student_email' => [1, ['institute_id', 'email']],
        'uq_student_uid' => [0, ['institute_id', 'uid_number']],
        'uq_student_apaar' => [0, ['institute_id', 'apaar_id']],
    ];
    $allGood = true;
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
    foreach (['request_fingerprint', 'posting_balance'] as $name) {
        $good = isset($paymentCols[$name]);
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_payments.' . $name . PHP_EOL;
        $allGood = $allGood && $good;
    }

    $columnQuery->execute(['fee_due_updates']);
    $dueCols = [];
    foreach ($columnQuery->fetchAll() as $row) {
        $dueCols[$row['COLUMN_NAME']] = $row['COLUMN_TYPE'];
    }
    $source = (string) ($dueCols['change_source'] ?? '');
    $good = str_contains($source, "'WAIVER'") && str_contains($source, "'ADJUSTMENT'");
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_due_updates.change_source' . PHP_EOL;
    $allGood = $allGood && $good;

    $tableQuery = $db->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admission_review_history'"
    );
    $good = (int) $tableQuery->fetchColumn() === 1;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'admission_review_history' . PHP_EOL;
    $allGood = $allGood && $good;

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
