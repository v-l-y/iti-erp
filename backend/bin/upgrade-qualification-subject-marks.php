<?php
declare(strict_types=1);

// Qualification records take optional subject-wise marks as on the marksheet (subject, maximum marks, marks
// obtained), stored as JSON text. Records saved before this upgrade have none. Re-runnable; back up first.
//   php backend/bin/upgrade-qualification-subject-marks.php --database=<name> [--apply]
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

    $exists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_qualifications' AND COLUMN_NAME = 'subject_marks'")->fetchColumn();
    if ($exists) {
        echo "Nothing to do.\n";
        exit(0);
    }
    $steps = ['ALTER TABLE student_qualifications ADD COLUMN subject_marks TEXT NULL AFTER obtained_marks',
        'ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_subject_marks CHECK (subject_marks IS NULL OR JSON_VALID(subject_marks))'];
    foreach ($steps as $step) {
        echo $step, ";\n";
        if ($apply) $db->exec($step);
    }
    echo $apply ? "Qualification subject-wise marks upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Qualification subject-wise marks upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
