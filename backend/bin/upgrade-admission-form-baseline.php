<?php
declare(strict_types=1);

// Final admission form baseline (owner decision 4 December 2026): email optional, permanent and correspondence
// address, APAAR ID with its separate consent, qualification records (one per level) with the record used for
// trade eligibility, the application number, the admission undertaking and the declaration. Every step is
// additive and can be re-run; existing rows keep their values (new admission columns stay empty for them).
//   php backend/bin/upgrade-admission-form-baseline.php --database=<name> [--apply]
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

    $column = function (string $table, string $name) use ($db): ?array {
        $q = $db->prepare('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $q->execute([$table, $name]);
        $row = $q->fetch();
        return $row ?: null;
    };
    $constraint = function (string $table, string $name) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
        $q->execute([$table, $name]);
        return (bool) $q->fetchColumn();
    };
    $tableExists = function (string $table) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $q->execute([$table]);
        return (bool) $q->fetchColumn();
    };

    $statements = [];
    if (($column('students', 'email')['IS_NULLABLE'] ?? 'YES') === 'NO') {
        $statements[] = 'ALTER TABLE students MODIFY email VARCHAR(254) NULL';
    }
    $previous = 'mother_name';
    foreach ([
        'perm_address_line' => 'VARCHAR(255)', 'perm_village_city' => 'VARCHAR(150)', 'perm_block_locality' => 'VARCHAR(150)',
        'perm_district' => 'VARCHAR(100)', 'perm_state' => 'VARCHAR(100)', 'perm_pin_code' => 'CHAR(6)',
        'corr_same_as_permanent' => 'BOOLEAN', 'corr_address_line' => 'VARCHAR(255)', 'corr_village_city' => 'VARCHAR(150)',
        'corr_block_locality' => 'VARCHAR(150)', 'corr_district' => 'VARCHAR(100)', 'corr_state' => 'VARCHAR(100)', 'corr_pin_code' => 'CHAR(6)',
    ] as $name => $type) {
        if ($column('students', $name) === null) $statements[] = "ALTER TABLE students ADD COLUMN {$name} {$type} NULL AFTER " . ($previous === 'mother_name' ? 'email' : $previous);
        $previous = $name;
    }
    if ($column('students', 'apaar_consent') === null) $statements[] = 'ALTER TABLE students ADD COLUMN apaar_consent BOOLEAN NULL AFTER apaar_id';
    // APAAR could not be saved before this form (no consent field), so existing APAAR values block the stricter check.
    $apaarWithoutConsent = (int) $db->query(
        $column('students', 'apaar_consent') === null
            ? 'SELECT COUNT(*) FROM students WHERE apaar_id IS NOT NULL'
            : 'SELECT COUNT(*) FROM students WHERE apaar_id IS NOT NULL AND (apaar_consent IS NULL OR apaar_consent <> TRUE)'
    )->fetchColumn();
    if ($apaarWithoutConsent > 0) throw new RuntimeException("{$apaarWithoutConsent} trainee(s) have an APAAR ID without recorded consent; resolve them first.");
    $apaarCheck = $db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND CONSTRAINT_NAME = 'chk_student_apaar'")->fetchColumn();
    if ($apaarCheck === false || !str_contains((string) $apaarCheck, 'apaar_consent')
        || preg_match('/apaar_consent`?\s+is\s+not\s+null/i', (string) $apaarCheck) !== 1) {
        if ($apaarCheck !== false) $statements[] = 'ALTER TABLE students DROP CONSTRAINT chk_student_apaar';
        $statements[] = "ALTER TABLE students ADD CONSTRAINT chk_student_apaar CHECK (apaar_id IS NULL OR (apaar_consent IS NOT NULL AND apaar_consent = TRUE AND CHAR_LENGTH(apaar_id) = 12 AND apaar_id NOT REGEXP '[^0-9]'))";
    }
    if (!$constraint('students', 'chk_student_pin')) {
        $statements[] = "ALTER TABLE students ADD CONSTRAINT chk_student_pin CHECK ((perm_pin_code IS NULL OR perm_pin_code REGEXP '^[1-9][0-9]{5}\$') AND (corr_pin_code IS NULL OR corr_pin_code REGEXP '^[1-9][0-9]{5}\$'))";
    }
    $qualificationsExisted = $tableExists('student_qualifications');
    if (!$qualificationsExisted) {
        $statements[] = "CREATE TABLE student_qualifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    qualification_level ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE') NOT NULL,
    subject_basis ENUM('SCIENCE_MATHEMATICS','VOCATIONAL_SAME_SECTOR','OTHER') NOT NULL,
    board_university VARCHAR(150) NOT NULL,
    roll_number VARCHAR(50) NOT NULL,
    passing_year SMALLINT UNSIGNED NOT NULL,
    total_marks DECIMAL(7,2) NULL,
    obtained_marks DECIMAL(7,2) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_qualification_level (institute_id, student_id, qualification_level),
    UNIQUE KEY uq_student_qualification_tenant (institute_id, id, student_id),
    CONSTRAINT fk_student_qualification_student FOREIGN KEY (institute_id, student_id)
        REFERENCES students(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_student_qualification_marks CHECK
        ((total_marks IS NULL AND obtained_marks IS NULL)
         OR (total_marks IS NOT NULL AND obtained_marks IS NOT NULL
             AND total_marks > 0 AND obtained_marks >= 0 AND obtained_marks <= total_marks))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    } else {
        $marksCheck = $db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'student_qualifications' AND CONSTRAINT_NAME = 'chk_student_qualification_marks'")->fetchColumn();
        if ($marksCheck === false) {
            $statements[] = 'ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_marks CHECK ((total_marks IS NULL AND obtained_marks IS NULL) OR (total_marks IS NOT NULL AND obtained_marks IS NOT NULL AND total_marks > 0 AND obtained_marks >= 0 AND obtained_marks <= total_marks))';
        } elseif (preg_match('/obtained_marks`?\s+is\s+not\s+null/i', (string) $marksCheck) !== 1) {
            $statements[] = 'ALTER TABLE student_qualifications DROP CONSTRAINT chk_student_qualification_marks';
            $statements[] = 'ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_marks CHECK ((total_marks IS NULL AND obtained_marks IS NULL) OR (total_marks IS NOT NULL AND obtained_marks IS NOT NULL AND total_marks > 0 AND obtained_marks >= 0 AND obtained_marks <= total_marks))';
        }
    }
    if ($column('admissions', 'application_number') === null) $statements[] = 'ALTER TABLE admissions ADD COLUMN application_number VARCHAR(30) NULL AFTER batch_id';
    $previous = 'prn';
    foreach ([
        'eligibility_qualification_id' => 'BIGINT UNSIGNED NULL', 'admission_undertaking' => 'BOOLEAN NOT NULL DEFAULT FALSE',
        'declaration_accepted' => 'BOOLEAN NOT NULL DEFAULT FALSE', 'declared_by' => "ENUM('APPLICANT','GUARDIAN') NULL",
        'declared_by_name' => 'VARCHAR(99) NULL', 'declared_on' => 'DATE NULL',
    ] as $name => $type) {
        if ($column('admissions', $name) === null) $statements[] = "ALTER TABLE admissions ADD COLUMN {$name} {$type} AFTER {$previous}";
        $previous = $name;
    }
    if (!$constraint('admissions', 'uq_admission_application_number')) {
        $statements[] = 'ALTER TABLE admissions ADD UNIQUE KEY uq_admission_application_number (institute_id, application_number)';
    }
    if (!$constraint('admissions', 'fk_admission_eligibility_qualification')) {
        $statements[] = 'ALTER TABLE admissions ADD CONSTRAINT fk_admission_eligibility_qualification FOREIGN KEY (institute_id, eligibility_qualification_id, student_id) REFERENCES student_qualifications(institute_id, id, student_id) ON DELETE RESTRICT';
    }
    if (!$constraint('admissions', 'chk_admission_declaration')) {
        $statements[] = 'ALTER TABLE admissions ADD CONSTRAINT chk_admission_declaration CHECK (declaration_accepted = FALSE OR (declared_by IS NOT NULL AND declared_by_name IS NOT NULL AND declared_on IS NOT NULL))';
    }

    // upgrade-admission-official-fields.php staged the legacy address and 10th/SSC values before dropping
    // those columns. Move them into the final structures rather than losing them (the staging table is
    // written only when the old columns exist, so an upgraded database with nothing staged is a no-op).
    $legacyExists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'legacy_student_admission_data'")->fetchColumn();
    if ($legacyExists) {
        $statements[] = "UPDATE students s
            JOIN legacy_student_admission_data l ON l.student_id = s.id AND l.institute_id = s.institute_id
            SET s.perm_address_line = COALESCE(s.perm_address_line, NULLIF(TRIM(l.address_line), '')),
                s.perm_district = COALESCE(s.perm_district, NULLIF(TRIM(l.address_district), '')),
                s.perm_state = COALESCE(s.perm_state, NULLIF(TRIM(l.address_state), '')),
                s.perm_pin_code = COALESCE(s.perm_pin_code, NULLIF(TRIM(l.address_pin_code), ''))
            WHERE l.address_line IS NOT NULL OR l.address_district IS NOT NULL OR l.address_state IS NOT NULL OR l.address_pin_code IS NOT NULL";
        $statements[] = "INSERT IGNORE INTO student_qualifications
            (institute_id, student_id, qualification_level, subject_basis, board_university, roll_number, passing_year, total_marks, obtained_marks)
            SELECT l.institute_id, l.student_id, '10TH',
                CASE l.tenth_subject_basis
                    WHEN 'SCIENCE_MATHEMATICS' THEN 'SCIENCE_MATHEMATICS'
                    WHEN 'SAME_SECTOR_VOCATIONAL' THEN 'VOCATIONAL_SAME_SECTOR'
                    WHEN 'NEITHER' THEN 'OTHER'
                    ELSE CASE WHEN l.tenth_science_mathematics = 1 THEN 'SCIENCE_MATHEMATICS' ELSE 'OTHER' END
                END,
                l.tenth_board, l.tenth_roll_number, l.tenth_passing_year,
                CASE WHEN l.tenth_marks_percentage IS NOT NULL AND l.tenth_marks_percentage BETWEEN 0 AND 100 THEN 100.00 ELSE NULL END,
                CASE WHEN l.tenth_marks_percentage IS NOT NULL AND l.tenth_marks_percentage BETWEEN 0 AND 100 THEN l.tenth_marks_percentage ELSE NULL END
            FROM legacy_student_admission_data l
            WHERE l.tenth_board IS NOT NULL AND TRIM(l.tenth_board) <> ''
              AND l.tenth_roll_number IS NOT NULL AND TRIM(l.tenth_roll_number) <> ''
              AND l.tenth_passing_year IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM student_qualifications q
                  WHERE q.institute_id = l.institute_id AND q.student_id = l.student_id AND q.qualification_level = '10TH')";
        $statements[] = 'DROP TABLE legacy_student_admission_data';
        echo "Legacy student address and 10th/SSC data will be moved into the final columns and student_qualifications.\n";
    }

    foreach ($statements as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $statements === [] ? "Nothing to do.\n" : ($apply ? "Admission form baseline upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Admission form baseline upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
