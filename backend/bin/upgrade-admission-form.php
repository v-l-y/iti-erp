<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';
try {
    $apply = in_array('--apply', $argv, true);
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') continue;
        if (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        else throw new InvalidArgumentException('Use --database=<local-db> [--apply].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1','localhost','::1'], true)) throw new RuntimeException('Local databases only.');
    $db = Database::connection();
    $name = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$name}\n";
    if ($apply && $target !== $name) throw new RuntimeException('Apply requires the exact configured database name.');
    $exists = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admissions' AND COLUMN_NAME='form_details'")->fetchColumn();
    if (!$exists) {
        echo "ALTER TABLE admissions ADD COLUMN form_details JSON NULL;\n";
        if ($apply) $db->exec('ALTER TABLE admissions ADD COLUMN form_details JSON NULL');
    }
    echo $apply ? "Admission form upgrade complete; existing records preserved.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
