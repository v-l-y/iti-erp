<?php
declare(strict_types=1);
// Brings an existing database up to the regulatory columns used by admission and exam rules:
//  - cts_trades: entry_qualification, entry_subjects, minimum_age_years (DGT trade curriculum)
//  - students: address and 10th/SSC details, tenth_science_mathematics, Bihar EBC/BC categories
//  - student_exam_attempts: attendance_percentage, attendance_relaxation_reason (AITT eligibility)
// Existing rows keep NULL values. Preview by default; run with --apply after taking a backup.
// Afterwards record each trade's entry rules: php backend/bin/global-master.php trade entry <id> ...
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';
try {
    $db = Database::connection();
    $name = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    // The final admission form replaced the old address/tenth columns and narrowed category to the four
    // SIDH values. On such a database this legacy script must be a no-op for students; without this guard a
    // re-run re-adds the retired columns and widens category again (only the later official-fields script
    // would clean that up).
    $finalForm = (bool) $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'perm_address_line'"
    )->fetchColumn();
    $plan = [
        'cts_trades' => ['unit_strength', [
            'entry_qualification' => "ENUM('8TH','10TH') NULL",
            'entry_subjects' => "ENUM('ANY','SCIENCE_MATHEMATICS') NULL",
            'minimum_age_years' => 'TINYINT UNSIGNED NULL',
        ]],
        'students' => ['apaar_id', [
            'address_line' => 'VARCHAR(255) NULL',
            'address_district' => 'VARCHAR(100) NULL',
            'address_state' => 'VARCHAR(100) NULL',
            'address_pin_code' => 'CHAR(6) NULL',
            'tenth_board' => 'VARCHAR(150) NULL',
            'tenth_roll_number' => 'VARCHAR(50) NULL',
            'tenth_passing_year' => 'SMALLINT UNSIGNED NULL',
            'tenth_marks_percentage' => 'DECIMAL(5,2) NULL',
            'tenth_science_mathematics' => 'BOOLEAN NULL',
            'tenth_subject_basis' => "ENUM('SCIENCE_MATHEMATICS','SAME_SECTOR_VOCATIONAL','NEITHER') NULL",
        ]],
        'student_exam_attempts' => ['result_declared_on', [
            'attendance_percentage' => 'DECIMAL(5,2) NULL',
            'attendance_relaxation_reason' => 'VARCHAR(255) NULL',
        ]],
    ];
    if ($finalForm) unset($plan['students']);
    $statements = [];
    foreach ($plan as $table => [$after, $wanted]) {
        $existing = array_column($db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(), 'Field');
        $changes = [];
        foreach ($wanted as $column => $definition) {
            if (!in_array($column, $existing, true)) $changes[] = "ADD COLUMN `{$column}` {$definition} AFTER `{$after}`";
            $after = $column;
        }
        if ($changes) $statements[] = "ALTER TABLE `{$table}` " . implode(', ', $changes);
    }
    $category = $db->query("SHOW COLUMNS FROM students LIKE 'category'")->fetch();
    if (!$finalForm && $category && !str_contains((string) $category['Type'], "'EBC'")) {
        $statements[] = "ALTER TABLE students MODIFY category ENUM('GENERAL','OBC','SC','ST','EBC','BC') NOT NULL";
    }
    $check = $db->prepare("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'cts_trades' AND CONSTRAINT_NAME = 'chk_cts_minimum_age'");
    $check->execute();
    if (!$check->fetchColumn()) {
        $statements[] = 'ALTER TABLE cts_trades ADD CONSTRAINT chk_cts_minimum_age CHECK (minimum_age_years IS NULL OR minimum_age_years BETWEEN 14 AND 25)';
    }
    echo "Target database: {$name}\n";
    if (!$statements) { echo "Regulatory columns already present; no changes.\n"; exit(0); }
    foreach ($statements as $sql) echo "  {$sql}\n";
    if (($argv[1] ?? '') !== '--apply') { echo "Preview only. Back up the database, then run with --apply.\n"; exit(0); }
    foreach ($statements as $sql) $db->exec($sql);
    echo "Regulatory columns added; existing rows unchanged.\n";
    echo "Next: record each trade's entry rules with php backend/bin/global-master.php trade entry <id> <8TH|10TH> <ANY|SCIENCE_MATHEMATICS> <minimum-age>.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Regulatory schema upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
