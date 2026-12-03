<?php
declare(strict_types=1);

// Removes itsu_register.instructor_name, added for the retired NCVT MIS seat matrix screen (03.12.2026).
// Preview lists how many ITSU rows hold a name; apply refuses to discard names unless --discard-names is given.
//   php backend/bin/upgrade-remove-itsu-instructor.php --database=<name> [--apply] [--discard-names]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $apply = false;
    $discard = false;
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif ($arg === '--discard-names') $discard = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        else throw new InvalidArgumentException('Use --database=<name> [--apply] [--discard-names].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('This upgrade supports local databases only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    $exists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='itsu_register' AND COLUMN_NAME='instructor_name'")->fetchColumn();
    if (!$exists) {
        echo "Nothing to do.\n";
        exit(0);
    }
    $named = (int) $db->query("SELECT COUNT(*) FROM itsu_register WHERE instructor_name IS NOT NULL")->fetchColumn();
    echo "ITSU rows with an instructor name: {$named}\n";
    $sql = 'ALTER TABLE itsu_register DROP COLUMN instructor_name';
    echo $sql, ";\n";
    if (!$apply) {
        echo "Preview only; no changes made.\n";
        exit(0);
    }
    if ($named > 0 && !$discard) throw new RuntimeException('Instructor names are recorded; rerun with --discard-names to remove them.');
    $db->exec($sql);
    echo "ITSU instructor column removed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Remove ITSU instructor: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
