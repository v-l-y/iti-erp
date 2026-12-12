<?php
declare(strict_types=1);

// Qualification card (owner's instruction, 12.12.2026): an OTHER qualification with its name, roll code, result type
// (marks, CGPA, grade, appearing) and grade; the trainee's highest qualification may be blank. Adds empty columns and
// widens three columns; nothing is removed. Existing records get the result type their marks or CGPA show.
// Re-runnable; back up first.
//   php backend/bin/upgrade-qualification-card.php --database=<name> [--apply]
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
    $checks = $db->query("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME IN ('chk_student_qualification_result', 'chk_student_qualification_name')")->fetchAll(PDO::FETCH_COLUMN);
    $type = static function (string $table, string $column) use ($db): array {
        $query = $db->prepare('SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $query->execute([$table, $column]);
        return $query->fetch(PDO::FETCH_NUM) ?: throw new RuntimeException("{$table}.{$column} was not found. Apply the earlier upgrades first.");
    };
    $levels = "ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE','OTHER') NOT NULL";
    $steps = [];
    if ($type('students', 'highest_qualification')[1] !== 'YES') {
        $steps[] = "ALTER TABLE students MODIFY COLUMN highest_qualification ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE') NULL";
    }
    foreach (['student_qualifications', 'student_qualification_history'] as $table) {
        if (!str_contains($type($table, 'qualification_level')[0], "'OTHER'")) $steps[] = "ALTER TABLE {$table} MODIFY COLUMN qualification_level {$levels}";
    }
    foreach ([
        'qualification_name' => 'VARCHAR(100) NULL AFTER qualification_level',
        'roll_code' => 'VARCHAR(20) NULL AFTER institution_name',
        'result_type' => "ENUM('MARKS','CGPA','GRADE','APPEARING') NULL AFTER passing_year",
        'grade' => 'VARCHAR(20) NULL AFTER result_type',
    ] as $name => $definition) {
        if (!in_array($name, $columns, true)) $steps[] = "ALTER TABLE student_qualifications ADD COLUMN {$name} {$definition}";
    }
    $unset = in_array('result_type', $columns, true) ? ' AND result_type IS NULL' : '';
    $backfill = (int) $db->query("SELECT COUNT(*) FROM student_qualifications WHERE (total_marks IS NOT NULL OR cgpa IS NOT NULL){$unset}")->fetchColumn();
    if ($backfill > 0) {
        echo "Existing records that get their result type from their marks or CGPA: {$backfill}\n";
        $steps[] = "UPDATE student_qualifications SET result_type = IF(cgpa IS NULL, 'MARKS', 'CGPA') WHERE result_type IS NULL AND (total_marks IS NOT NULL OR cgpa IS NOT NULL)";
    }
    if (!in_array('chk_student_qualification_result', $checks, true)) {
        $steps[] = "ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_result CHECK (result_type IS NULL OR ((result_type = 'MARKS' OR total_marks IS NULL) AND (result_type = 'CGPA' OR cgpa IS NULL) AND (result_type = 'GRADE' OR grade IS NULL)))";
    }
    if (!in_array('chk_student_qualification_name', $checks, true)) {
        $steps[] = "ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_name CHECK ((qualification_level = 'OTHER') = (qualification_name IS NOT NULL))";
    }
    if ($steps === []) {
        echo "Nothing to do.\n";
        exit(0);
    }
    foreach ($steps as $step) {
        echo $step, ";\n";
        if ($apply) $db->exec($step);
    }
    echo $apply ? "Qualification card upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Qualification card upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
