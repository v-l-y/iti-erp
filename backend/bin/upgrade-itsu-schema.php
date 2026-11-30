<?php
declare(strict_types=1);
// Remove only the retired per-mapping approval columns; preserve every mapping.
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';
try {
    $db = Database::connection();
    $name = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    $retired = ['shift_approval_status', 'shift_approval_reference', 'shift_approved_by', 'shift_approved_at', 'shift_suspension_reason'];
    $existing = array_column($db->query('SHOW COLUMNS FROM itsu_register')->fetchAll(), 'Field');
    $columns = array_values(array_intersect($retired, $existing));
    echo "Target database: {$name}\n";
    if (!$columns) { echo "No retired ITSU approval columns; no changes.\n"; exit(0); }
    echo 'Columns to remove: ' . implode(', ', $columns) . PHP_EOL;
    if (($argv[1] ?? '') !== '--apply') {
        echo "Preview only. Run with --apply to back up the retired values and remove these columns.\n";
        exit(0);
    }
    $backup = tempnam(sys_get_temp_dir(), 'iti-itsu-retired-');
    if ($backup === false) throw new RuntimeException('Cannot create private backup.');
    chmod($backup, 0600);
    $fields = '`id`, `' . implode('`, `', $columns) . '`';
    $values = $db->query('SELECT ' . $fields . ' FROM itsu_register ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $json = json_encode(['database' => $name, 'columns' => $columns, 'rows' => $values], JSON_THROW_ON_ERROR);
    if (file_put_contents($backup, $json, LOCK_EX) !== strlen($json)) throw new RuntimeException('Cannot back up retired values.');
    echo "Retired values backup: {$backup}\n";
    $changes = array_map(static fn(string $column): string => "DROP COLUMN `{$column}`", $columns);
    $db->exec('ALTER TABLE itsu_register ' . implode(', ', $changes));
    echo "ITSU approval columns removed; mappings and remaining fields retained.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'ITSU upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
