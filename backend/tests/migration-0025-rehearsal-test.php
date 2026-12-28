<?php
declare(strict_types=1);

// Builds a disposable pre-0025 schema (baseline + migrations 0001..0024), verifies the migrations after 0024
// (fee_extra_charges, EXTRA_CHARGE due source, extra-charge indexes) apply to it, and checks that table row
// counts, sentinel data and an existing fee_due_updates row are unchanged. It only drops its own iti_erp_test_* database.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/Migrations.php';

$legacy = 'iti_erp_test_rehearsal_0025_legacy';
if (preg_match('/\Aiti_erp_test_rehearsal_0025_[a-z0-9_]+\z/', $legacy) !== 1) {
    throw new RuntimeException('Unexpected rehearsal database name.');
}

function rehearsalProcess(string $script, string $database, array $args = []): string
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../bin/' . $script, ...$args],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        [...getenv(), 'DB_NAME' => $database]
    );
    $output = stream_get_contents($pipes[1]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException("{$script} failed on {$database}:\n{$output}");
    }
    return $output;
}

function tableCounts(PDO $db, string $database): array
{
    $tables = $db->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote($database) . " AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME"
    )->fetchAll(PDO::FETCH_COLUMN);
    $counts = [];
    foreach ($tables as $table) {
        // The migration register gains the applied migration rows by design; compare the data tables only.
        if ($table === 'schema_migrations') continue;
        $counts[$table] = (int) $db->query("SELECT COUNT(*) FROM `{$database}`.`{$table}`")->fetchColumn();
    }
    return $counts;
}

$files = Migrations::files();
$legacyMigrations = array_values(array_filter(array_keys($files), static fn(string $name): bool => substr($name, 0, 4) <= '0024'));
$expectedPending = array_values(array_filter(array_keys($files), static fn(string $name): bool => substr($name, 0, 4) > '0024'));
foreach (['0025_fee_extra_charges', '0026_extra_charge_due_source', '0027_fee_extra_charge_indexes'] as $required) {
    if (!in_array($required, $expectedPending, true)) {
        throw new RuntimeException("Expected migration {$required} is missing.");
    }
}

$admin = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', ApiConfig::get('DB_HOST', '127.0.0.1'), ApiConfig::get('DB_PORT', '3306')),
    ApiConfig::get('DB_USER', 'root'),
    ApiConfig::get('DB_PASSWORD', ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

try {
    $admin->exec("DROP DATABASE IF EXISTS `{$legacy}`");
    $admin->exec("CREATE DATABASE `{$legacy}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    rehearsalProcess('apply-schema.php', $legacy, ['--database=' . $legacy, '--baseline', '--yes']);
    rehearsalProcess('schema-upgrade-check.php', $legacy, ['--baseline']);

    $db = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', ApiConfig::get('DB_HOST', '127.0.0.1'), ApiConfig::get('DB_PORT', '3306'), $legacy),
        ApiConfig::get('DB_USER', 'root'),
        ApiConfig::get('DB_PASSWORD', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $migrations = new Migrations($db);
    foreach ($legacyMigrations as $name) {
        $migrations->apply($name);
    }

    $extraTable = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='fee_extra_charges'"
    )->fetchColumn();
    if ($extraTable !== 0) throw new RuntimeException('Legacy rehearsal schema already contains fee_extra_charges.');
    $sourceType = (string) $db->query(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='fee_due_updates' AND COLUMN_NAME='change_source'"
    )->fetchColumn();
    if (str_contains($sourceType, 'EXTRA_CHARGE')) throw new RuntimeException('Legacy rehearsal schema already has the EXTRA_CHARGE due source.');

    // A legacy due-date history row must survive the ENUM change and accept the new source afterwards.
    // Foreign key checks are disabled only in this disposable database so the sentinel needs no full account chain.
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    $db->prepare(
        "INSERT INTO fee_due_updates (institute_id, student_fee_account_id, previous_due_date, next_due_date, change_source, reason, updated_by)
         VALUES (1, 1, '2026-01-01', '2026-02-01', 'MANUAL', 'Legacy sentinel', 1)"
    )->execute();
    $sentinelId = (int) $db->lastInsertId();
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
    $sentinelSql = 'SELECT institute_id, student_fee_account_id, previous_due_date, next_due_date, change_source, reason, updated_by FROM fee_due_updates WHERE id = ?';
    $sentinelBefore = $db->prepare($sentinelSql);
    $sentinelBefore->execute([$sentinelId]);
    $legacyRow = $sentinelBefore->fetch(PDO::FETCH_ASSOC);
    if (!$legacyRow || $legacyRow['change_source'] !== 'MANUAL') throw new RuntimeException('Could not create the legacy fee_due_updates sentinel row.');

    $countsBefore = tableCounts($db, $legacy);
    $sentinelTables = ['roles', 'shifts', 'cts_trades', 'global_fees', 'academic_sessions'];
    $sentinelsBefore = [];
    foreach ($sentinelTables as $table) {
        $sentinelsBefore[$table] = md5(json_encode($db->query("SELECT * FROM `{$table}` ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC)));
    }

    $preview = rehearsalProcess('migrate.php', $legacy, ['--database=' . $legacy]);
    foreach ($expectedPending as $name) {
        if (!str_contains($preview, $name)) throw new RuntimeException("Migration preview did not report {$name}:\n{$preview}");
    }
    if (!str_contains($preview, 'pending: ' . count($expectedPending))) {
        throw new RuntimeException("Migration preview did not report exactly " . count($expectedPending) . " pending migrations:\n{$preview}");
    }
    $applied = rehearsalProcess('migrate.php', $legacy, ['--database=' . $legacy, '--apply']);
    if (!str_contains($applied, 'Migrations complete.')) {
        throw new RuntimeException("Migration apply did not complete:\n{$applied}");
    }

    $extraColumns = $db->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='fee_extra_charges' ORDER BY ORDINAL_POSITION"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach (['institute_id', 'student_fee_account_id', 'fee_head_id', 'student_fee_charge_id', 'extra_charge_number', 'description', 'amount', 'reason', 'status', 'requested_by', 'approved_by', 'approved_at'] as $column) {
        if (!in_array($column, $extraColumns, true)) throw new RuntimeException("Migration 0025 did not create fee_extra_charges.{$column}.");
    }
    $sourceType = (string) $db->query(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='fee_due_updates' AND COLUMN_NAME='change_source'"
    )->fetchColumn();
    if (!str_contains($sourceType, "'EXTRA_CHARGE'")) {
        throw new RuntimeException('Migration 0026 did not add EXTRA_CHARGE to fee_due_updates.change_source.');
    }
    $indexRows = $db->query(
        "SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='fee_extra_charges'
           AND INDEX_NAME IN ('idx_fee_extra_charge_account_status', 'idx_fee_extra_charge_status_created')
         ORDER BY INDEX_NAME, SEQ_IN_INDEX"
    )->fetchAll(PDO::FETCH_ASSOC);
    $indexes = [];
    foreach ($indexRows as $row) {
        $indexes[$row['INDEX_NAME']][] = $row['COLUMN_NAME'];
    }
    if (($indexes['idx_fee_extra_charge_account_status'] ?? null) !== ['institute_id', 'student_fee_account_id', 'status']
        || ($indexes['idx_fee_extra_charge_status_created'] ?? null) !== ['institute_id', 'status', 'created_at']) {
        throw new RuntimeException('Migration 0027 did not create the expected fee_extra_charges indexes.');
    }
    foreach ($expectedPending as $name) {
        if (!in_array($name, $migrations->applied(), true)) throw new RuntimeException("Migration {$name} is not recorded.");
    }

    $countsAfter = tableCounts($db, $legacy);
    if (($countsAfter['fee_extra_charges'] ?? null) !== 0) throw new RuntimeException('The new fee_extra_charges table is not empty.');
    unset($countsAfter['fee_extra_charges']);
    if ($countsAfter !== $countsBefore) throw new RuntimeException('Migration changed table row counts.');
    foreach ($sentinelTables as $table) {
        $hash = md5(json_encode($db->query("SELECT * FROM `{$table}` ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC)));
        if ($hash !== $sentinelsBefore[$table]) throw new RuntimeException("Sentinel data changed in {$table}.");
    }
    $sentinelAfter = $db->prepare($sentinelSql);
    $sentinelAfter->execute([$sentinelId]);
    if ($sentinelAfter->fetch(PDO::FETCH_ASSOC) !== $legacyRow) throw new RuntimeException('The existing fee_due_updates row changed during migration.');
    $db->prepare("UPDATE fee_due_updates SET change_source = 'EXTRA_CHARGE' WHERE id = ?")->execute([$sentinelId]);
    $source = $db->query("SELECT change_source FROM fee_due_updates WHERE id = {$sentinelId}")->fetchColumn();
    if ($source !== 'EXTRA_CHARGE') throw new RuntimeException('The migrated fee_due_updates table did not accept EXTRA_CHARGE.');
    $db->prepare("UPDATE fee_due_updates SET change_source = 'MANUAL' WHERE id = ?")->execute([$sentinelId]);

    $again = rehearsalProcess('migrate.php', $legacy, ['--database=' . $legacy]);
    if (!str_contains($again, 'pending: 0') || !str_contains($again, 'Nothing to do.')) {
        throw new RuntimeException("Migration preview after apply is not clean:\n{$again}");
    }
    echo "Migration 0025-0027 rehearsal passed: pre-0025 schema upgraded (", implode(', ', $expectedPending),
        "), ", count($countsBefore), " table counts and sentinel data unchanged, legacy due row preserved, rerun clean.\n";
    $exit = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    $exit = 1;
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$legacy}`");
}
exit($exit);
