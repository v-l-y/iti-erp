<?php
declare(strict_types=1);

// Builds a disposable pre-0024 schema (baseline + migrations 0001..0023), verifies migration 0024 applies to it,
// and checks that table row counts and sentinel data are unchanged. It only drops its own iti_erp_test_* databases.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/Migrations.php';

$legacy = 'iti_erp_test_rehearsal_0024_legacy';
$migrationName = '0024_payment_agreed_due_date';
foreach ([$legacy] as $name) {
    if (preg_match('/\Aiti_erp_test_rehearsal_0024_[a-z0-9_]+\z/', $name) !== 1) {
        throw new RuntimeException('Unexpected rehearsal database name.');
    }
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
        // The migration register gains the applied migration row by design; compare the data tables only.
        if ($table === 'schema_migrations') continue;
        $counts[$table] = (int) $db->query("SELECT COUNT(*) FROM `{$database}`.`{$table}`")->fetchColumn();
    }
    return $counts;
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
    foreach (array_keys(Migrations::files()) as $name) {
        if ($name !== $migrationName) $migrations->apply($name);
    }

    $column = $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='fee_payments' AND COLUMN_NAME='agreed_due_date'"
    )->fetchColumn();
    if ((int) $column !== 0) throw new RuntimeException('Legacy rehearsal schema already contains the 0024 column.');
    $countsBefore = tableCounts($db, $legacy);
    $sentinelTables = ['roles', 'shifts', 'cts_trades', 'global_fees', 'academic_sessions'];
    $sentinelsBefore = [];
    foreach ($sentinelTables as $table) {
        $sentinelsBefore[$table] = md5(json_encode($db->query("SELECT * FROM `{$table}` ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC)));
    }

    $preview = rehearsalProcess('migrate.php', $legacy, ['--database=' . $legacy]);
    if (!str_contains($preview, $migrationName . '') || !str_contains($preview, 'pending: 1')) {
        throw new RuntimeException("Migration preview did not report exactly the 0024 migration:\n{$preview}");
    }
    $applied = rehearsalProcess('migrate.php', $legacy, ['--database=' . $legacy, '--apply']);
    if (!str_contains($applied, 'Migrations complete.')) {
        throw new RuntimeException("Migration apply did not complete:\n{$applied}");
    }

    $column = $db->query(
        "SELECT DATA_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='fee_payments' AND COLUMN_NAME='agreed_due_date'"
    )->fetch(PDO::FETCH_ASSOC);
    if (($column['DATA_TYPE'] ?? null) !== 'date' || ($column['IS_NULLABLE'] ?? null) !== 'YES') {
        throw new RuntimeException('Migration 0024 did not create a nullable DATE column.');
    }
    if (!in_array($migrationName, $migrations->applied(), true)) throw new RuntimeException('Migration 0024 is not recorded.');
    if (tableCounts($db, $legacy) !== $countsBefore) throw new RuntimeException('Migration changed table row counts.');
    foreach ($sentinelTables as $table) {
        $hash = md5(json_encode($db->query("SELECT * FROM `{$table}` ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC)));
        if ($hash !== $sentinelsBefore[$table]) throw new RuntimeException("Sentinel data changed in {$table}.");
    }
    $nonNull = (int) $db->query('SELECT COUNT(*) FROM fee_payments WHERE agreed_due_date IS NOT NULL')->fetchColumn();
    if ($nonNull !== 0) throw new RuntimeException('Existing legacy payments were unexpectedly given an agreed due date.');
    $again = rehearsalProcess('migrate.php', $legacy, ['--database=' . $legacy]);
    if (!str_contains($again, 'pending: 0') || !str_contains($again, 'Nothing to do.')) {
        throw new RuntimeException("Migration preview after apply is not clean:\n{$again}");
    }
    echo "Migration 0024 rehearsal passed: pre-0024 schema upgraded, ", count($countsBefore), " table counts and sentinel data unchanged, rerun clean.\n";
    $exit = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    $exit = 1;
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$legacy}`");
}
exit($exit);
