<?php
declare(strict_types=1);

// Qualification records take a certificate number (the roll number or the certificate number is required) and a CGPA
// out of 10 instead of marks. Adds two empty columns and their checks; existing records are unchanged.
// Re-runnable; back up first.
//   php backend/bin/upgrade-qualification-cgpa-certificate.php --database=<name> [--apply]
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

    $columns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_qualifications'")->fetchAll(PDO::FETCH_COLUMN);
    $checks = $db->query("SELECT CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME IN ('chk_student_qualification_roll', 'chk_student_qualification_cgpa')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $steps = [];
    if (!in_array('certificate_number', $columns, true)) $steps[] = 'ADD COLUMN certificate_number VARCHAR(50) NULL AFTER roll_number';
    if (!in_array('cgpa', $columns, true)) $steps[] = 'ADD COLUMN cgpa DECIMAL(4,2) NULL AFTER obtained_marks';
    if (!str_contains($checks['chk_student_qualification_roll'] ?? '', 'certificate_number')) {
        if (isset($checks['chk_student_qualification_roll'])) $steps[] = 'DROP CONSTRAINT chk_student_qualification_roll';
        $steps[] = 'ADD CONSTRAINT chk_student_qualification_roll CHECK (roll_number IS NOT NULL OR certificate_number IS NOT NULL OR roll_number_absent_reason IS NOT NULL)';
    }
    if (!isset($checks['chk_student_qualification_cgpa'])) {
        $steps[] = 'ADD CONSTRAINT chk_student_qualification_cgpa CHECK (cgpa IS NULL OR (cgpa > 0 AND cgpa <= 10 AND total_marks IS NULL))';
    }
    if ($steps === []) {
        echo "Nothing to do.\n";
        exit(0);
    }
    $steps = array_map(static fn(string $step): string => "ALTER TABLE student_qualifications {$step}", $steps);
    foreach ($steps as $step) {
        echo $step, ";\n";
        if ($apply) $db->exec($step);
    }
    echo $apply ? "Qualification CGPA and certificate number upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Qualification CGPA and certificate number upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
