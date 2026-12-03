<?php
declare(strict_types=1);

// Adds itsu_register.instructor_name (instructor of the unit and shift as on the NCVT MIS seat matrix).
//   php backend/bin/upgrade-itsu-instructor.php --database=<name> [--apply]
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
    $exists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='itsu_register' AND COLUMN_NAME='instructor_name'")->fetchColumn();
    if (!$exists) {
        $sql = 'ALTER TABLE itsu_register ADD COLUMN instructor_name VARCHAR(99) NULL AFTER is_dst_affiliated';
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $exists ? "Nothing to do.\n" : ($apply ? "ITSU instructor upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'ITSU instructor upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
