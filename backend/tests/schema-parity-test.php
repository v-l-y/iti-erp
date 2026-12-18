<?php
declare(strict_types=1);

// Builds one database from schema.sql and one from baseline.sql plus every migration, and fails when they differ.
// Creates and drops its own two databases (iti_erp_test_parity_fresh / _upgraded); no other database is used.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';

const FRESH = 'iti_erp_test_parity_fresh';
const UPGRADED = 'iti_erp_test_parity_upgraded';

function runScript(string $script, string $database, string ...$args): void
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/' . $script, ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes,
        null, [...getenv(), 'DB_NAME' => $database]);
    $output = stream_get_contents($pipes[1]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException("{$script} failed on {$database}:\n{$output}");
    }
}

/** Everything that defines the schema, without column or key order. @return list<string> */
function definition(PDO $db, string $database): array
{
    $queries = [
        'table' => 'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?',
        'column' => 'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION, COLLATION_NAME
                     FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?',
        'index' => 'SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ?',
        'foreign key' => 'SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                                 r.UPDATE_RULE, r.DELETE_RULE
                          FROM information_schema.KEY_COLUMN_USAGE k
                          JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                            ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
                          WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL',
        'check' => 'SELECT t.TABLE_NAME, c.CONSTRAINT_NAME, c.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS c
                    JOIN information_schema.TABLE_CONSTRAINTS t
                      ON t.CONSTRAINT_SCHEMA = c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME = c.CONSTRAINT_NAME AND t.CONSTRAINT_TYPE = \'CHECK\'
                    WHERE c.CONSTRAINT_SCHEMA = ?',
    ];
    $lines = [];
    foreach ($queries as $kind => $sql) {
        $query = $db->prepare($sql);
        $query->execute([$database]);
        foreach ($query->fetchAll(PDO::FETCH_NUM) as $row) {
            $lines[] = "{$kind}: " . implode(' | ', array_map(static fn(mixed $value): string => $value === null ? 'NULL' : (string) $value, $row));
        }
    }
    foreach ($db->query("SELECT code, name, status FROM `{$database}`.roles")->fetchAll(PDO::FETCH_NUM) as $row) {
        $lines[] = 'role: ' . implode(' | ', $row);
    }
    foreach ($db->query("SELECT name FROM `{$database}`.schema_migrations")->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $lines[] = "recorded migration: {$name}";
    }
    $lines = array_values(array_unique($lines));
    sort($lines);
    return $lines;
}

$db = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', ApiConfig::get('DB_HOST', '127.0.0.1'), ApiConfig::get('DB_PORT', '3306')),
    ApiConfig::get('DB_USER', 'root'),
    ApiConfig::get('DB_PASSWORD', ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$exitCode = 1;
try {
    foreach ([FRESH, UPGRADED] as $name) {
        $db->exec("DROP DATABASE IF EXISTS `{$name}`");
        runScript('create-db.php', $name, "--database={$name}");
    }
    runScript('apply-schema.php', FRESH, '--database=' . FRESH, '--yes');
    runScript('apply-schema.php', UPGRADED, '--database=' . UPGRADED, '--yes', '--baseline');
    runScript('schema-upgrade-check.php', UPGRADED, '--baseline');
    runScript('migrate.php', UPGRADED, '--database=' . UPGRADED, '--apply');

    $fresh = definition($db, FRESH);
    $upgraded = definition($db, UPGRADED);
    foreach (array_diff($fresh, $upgraded) as $line) echo "only in schema.sql:            {$line}\n";
    foreach (array_diff($upgraded, $fresh) as $line) echo "only in baseline + migrations: {$line}\n";
    $exitCode = $fresh === $upgraded ? 0 : 1;
    echo $exitCode === 0 ? 'Schema parity: ' . count($fresh) . " definitions match.\n" : "Schema parity FAILED.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Schema parity: ' . $error->getMessage() . PHP_EOL);
} finally {
    foreach ([FRESH, UPGRADED] as $name) {
        $db->exec("DROP DATABASE IF EXISTS `{$name}`");
    }
}
exit($exitCode);
