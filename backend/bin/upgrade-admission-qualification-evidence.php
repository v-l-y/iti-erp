<?php
declare(strict_types=1);

// Admission form Phase 2 (owner instruction, 4 December 2026): Mathematics and Science pass status on a
// Science-and-Mathematics qualification record, and a recorded reason when a board issued no roll number.
// Adds student_qualifications.mathematics_passed, science_passed and roll_number_absent_reason, makes roll_number
// nullable and adds the two checks. Existing rows keep their values; their Mathematics/Science status stays NULL
// (not recorded). Pending applications for a Science-and-Mathematics trade whose eligibility record uses that basis
// are listed: they must be completed through Edit admission before approval (SUBJECT_RESULT_REQUIRED).
//   php backend/bin/upgrade-admission-qualification-evidence.php --database=<name> [--apply]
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

    $columns = $db->query("SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications'")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($columns === []) throw new RuntimeException('student_qualifications is missing: run upgrade-admission-form-baseline.php first.');
    $constraint = static fn(string $name): bool => (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND CONSTRAINT_NAME=" . $db->quote($name))->fetchColumn();

    $statements = [];
    if (($columns['roll_number'] ?? 'NO') !== 'YES') $statements[] = 'ALTER TABLE student_qualifications MODIFY roll_number VARCHAR(50) NULL';
    if (!isset($columns['roll_number_absent_reason'])) $statements[] = 'ALTER TABLE student_qualifications ADD COLUMN roll_number_absent_reason VARCHAR(200) NULL AFTER roll_number';
    if (!isset($columns['mathematics_passed'])) $statements[] = 'ALTER TABLE student_qualifications ADD COLUMN mathematics_passed BOOLEAN NULL AFTER obtained_marks';
    if (!isset($columns['science_passed'])) $statements[] = 'ALTER TABLE student_qualifications ADD COLUMN science_passed BOOLEAN NULL AFTER mathematics_passed';
    if (!$constraint('chk_student_qualification_roll')) $statements[] = 'ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_roll CHECK ((roll_number IS NULL) = (roll_number_absent_reason IS NOT NULL))';
    if (!$constraint('chk_student_qualification_subjects')) $statements[] = "ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_subjects CHECK (subject_basis = 'SCIENCE_MATHEMATICS' OR (mathematics_passed IS NULL AND science_passed IS NULL))";
    foreach ($statements as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }

    // Applications that need the Mathematics/Science result before the Principal can approve them.
    if (isset($columns['mathematics_passed']) || $apply) {
        $pending = $db->query(
            "SELECT a.institute_id, COALESCE(a.application_number, CONCAT('#', a.id)) AS application, st.full_name, t.trade_name
             FROM admissions a
             JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             JOIN student_qualifications q ON q.id = a.eligibility_qualification_id AND q.institute_id = a.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             WHERE a.admission_status IN ('PENDING','CORRECTION_REQUIRED') AND t.entry_subject_rule = 'SCIENCE_MATHEMATICS'
               AND q.subject_basis = 'SCIENCE_MATHEMATICS' AND (q.mathematics_passed IS NULL OR q.science_passed IS NULL)
             ORDER BY a.institute_id, a.id"
        )->fetchAll();
        foreach ($pending as $row) {
            echo "Needs Mathematics/Science result (Edit admission): institute {$row['institute_id']} {$row['application']} {$row['full_name']} ({$row['trade_name']})\n";
        }
    } else {
        echo "Pending applications needing the Mathematics/Science result are listed after --apply.\n";
    }
    echo $statements === [] ? "Nothing to do.\n" : ($apply ? "Qualification evidence upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Qualification evidence upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
