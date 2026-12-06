<?php
declare(strict_types=1);

// Qualification records name the school or college, as on the usual ITI admission form (examination, board,
// school / college, roll number, year, marks). Records saved before this upgrade keep it empty until the trainee's
// next admission or correction. Re-runnable; back up first.
//   php backend/bin/upgrade-qualification-institution.php --database=<name> [--apply]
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

    $exists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_qualifications' AND COLUMN_NAME = 'institution_name'")->fetchColumn();
    if ($exists) {
        echo "Nothing to do.\n";
        exit(0);
    }
    $step = 'ALTER TABLE student_qualifications ADD COLUMN institution_name VARCHAR(150) NULL AFTER board_university';
    echo $step, ";\n";
    if ($apply) $db->exec($step);
    echo $apply ? "Qualification school / college upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Qualification school / college upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
