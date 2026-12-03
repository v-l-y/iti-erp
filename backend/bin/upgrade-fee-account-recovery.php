<?php
declare(strict_types=1);

// Adds student_fee_accounts.opening_reason, recorded when the Principal opens a fee account for an enrollment that
// ended before its account existed (no fee structure at approval). Additive; existing accounts keep NULL.
//   php backend/bin/upgrade-fee-account-recovery.php --database=<name> [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $apply = false;
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        else throw new InvalidArgumentException('Use --database=<name> [--apply].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('This upgrade supports local databases only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    $exists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_fee_accounts' AND COLUMN_NAME='opening_reason'")->fetchColumn();
    if (!$exists) {
        $sql = 'ALTER TABLE student_fee_accounts ADD COLUMN opening_reason VARCHAR(255) NULL AFTER next_due_date';
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $exists ? "Nothing to do.\n" : ($apply ? "Fee account recovery upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Fee account recovery upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
