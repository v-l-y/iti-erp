<?php
declare(strict_types=1);

// Admission review fixes (4 December 2026): Aadhaar stored encrypted with a keyed hash and the last four digits
// (the clear uid_number column is encrypted, checked and then dropped), equivalent and same-sector vocational
// qualifications with their details, qualification records kept (removed, never deleted) with a change history,
// and the Principal's eligibility verification on the admission. Re-runnable; back up first.
//   php backend/bin/upgrade-admission-review-fixes.php --database=<name> [--apply]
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
    AadhaarVault::lookup('999999999999'); // fails early when AUTH_HMAC_KEY is missing

    $column = function (string $table, string $name) use ($db): ?array {
        $q = $db->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $q->execute([$table, $name]);
        $row = $q->fetch();
        return $row ?: null;
    };
    $constraint = function (string $table, string $name) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
        $q->execute([$table, $name]);
        return (bool) $q->fetchColumn();
    };
    $check = function (string $table, string $name) use ($db): ?string {
        $q = $db->prepare('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
        $q->execute([$table, $name]);
        $clause = $q->fetchColumn();
        return $clause === false ? null : (string) $clause;
    };
    $tableExists = function (string $table) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $q->execute([$table]);
        return (bool) $q->fetchColumn();
    };

    /** @var list<string|array{0: string, 1: callable}> $steps SQL, or [description, action] */
    $steps = [];

    // 1. Aadhaar
    $previous = 'mobile_number';
    foreach (['uid_cipher' => 'VARCHAR(120)', 'uid_hash' => 'CHAR(64)', 'uid_last4' => 'CHAR(4)'] as $name => $type) {
        if ($column('students', $name) === null) $steps[] = "ALTER TABLE students ADD COLUMN {$name} {$type} NULL AFTER {$previous}";
        $previous = $name;
    }
    $uidCheckDropped = false;
    if ($column('students', 'uid_number') !== null) {
        $count = (int) $db->query('SELECT COUNT(*) FROM students WHERE uid_number IS NOT NULL')->fetchColumn();
        $steps[] = ["-- encrypt {$count} stored Aadhaar number(s) and verify each one decrypts back", function () use ($db): void {
            $db->beginTransaction();
            $rows = $db->query('SELECT id, uid_number FROM students WHERE uid_number IS NOT NULL AND uid_cipher IS NULL FOR UPDATE')->fetchAll();
            $update = $db->prepare('UPDATE students SET uid_cipher = ?, uid_hash = ?, uid_last4 = ? WHERE id = ?');
            foreach ($rows as $row) {
                $protected = AadhaarVault::protect((string) $row['uid_number']);
                $update->execute([$protected['uid_cipher'], $protected['uid_hash'], $protected['uid_last4'], $row['id']]);
            }
            $mismatch = 0;
            foreach ($db->query('SELECT uid_number, uid_cipher, uid_hash FROM students WHERE uid_number IS NOT NULL')->fetchAll() as $row) {
                if ($row['uid_cipher'] === null || AadhaarVault::reveal((string) $row['uid_cipher']) !== $row['uid_number']
                    || !hash_equals(AadhaarVault::lookup((string) $row['uid_number']), (string) $row['uid_hash'])) $mismatch++;
            }
            if ($mismatch > 0) {
                $db->rollBack();
                throw new RuntimeException("{$mismatch} Aadhaar number(s) did not verify after encryption; nothing was dropped.");
            }
            $db->commit();
            echo '-- ', count($rows), " encrypted and verified\n";
        }];
        if ($check('students', 'chk_student_uid') !== null) {
            $steps[] = 'ALTER TABLE students DROP CONSTRAINT chk_student_uid';
            $uidCheckDropped = true;
        }
        if ($constraint('students', 'uq_student_uid')) $steps[] = 'ALTER TABLE students DROP INDEX uq_student_uid';
        $steps[] = 'ALTER TABLE students DROP COLUMN uid_number';
    }
    $uidCheck = $check('students', 'chk_student_uid');
    $uidCheckIncomplete = $uidCheck !== null && (
        preg_match('/uid_hash`?\s+is\s+not\s+null/i', $uidCheck) !== 1
        || preg_match('/uid_last4`?\s+is\s+not\s+null/i', $uidCheck) !== 1
    );
    if ($uidCheck === null || !str_contains($uidCheck, 'uid_cipher') || $uidCheckIncomplete) {
        if ($uidCheck !== null && !$uidCheckDropped && $column('students', 'uid_number') === null) $steps[] = 'ALTER TABLE students DROP CONSTRAINT chk_student_uid';
        $steps[] = "ALTER TABLE students ADD CONSTRAINT chk_student_uid CHECK ((uid_cipher IS NULL AND uid_hash IS NULL AND uid_last4 IS NULL) OR (uid_cipher IS NOT NULL AND uid_hash IS NOT NULL AND CHAR_LENGTH(uid_hash) = 64 AND uid_last4 IS NOT NULL AND uid_last4 REGEXP '^[0-9]{4}\$'))";
    }
    if ($column('students', 'uid_number') !== null || !$constraint('students', 'uq_student_uid')) {
        $steps[] = 'ALTER TABLE students ADD UNIQUE KEY uq_student_uid (institute_id, uid_hash)';
    }

    // 2. Qualification records
    if (!str_contains($column('student_qualifications', 'subject_basis')['COLUMN_TYPE'] ?? '', 'EQUIVALENT')) {
        $steps[] = "ALTER TABLE student_qualifications MODIFY subject_basis ENUM('SCIENCE_MATHEMATICS','VOCATIONAL_SAME_SECTOR','EQUIVALENT','OTHER') NOT NULL";
    }
    $previous = 'subject_basis';
    foreach (['vocational_subject' => 'VARCHAR(150)', 'vocational_sector' => 'VARCHAR(100)', 'equivalence_basis' => 'VARCHAR(200)'] as $name => $type) {
        if ($column('student_qualifications', $name) === null) $steps[] = "ALTER TABLE student_qualifications ADD COLUMN {$name} {$type} NULL AFTER {$previous}";
        $previous = $name;
    }
    if ($column('student_qualifications', 'removed_at') === null) $steps[] = 'ALTER TABLE student_qualifications ADD COLUMN removed_at DATETIME NULL AFTER obtained_marks';
    if ($column('student_qualifications', 'removed_by') === null) $steps[] = 'ALTER TABLE student_qualifications ADD COLUMN removed_by BIGINT UNSIGNED NULL AFTER removed_at';
    if ($check('student_qualifications', 'chk_student_qualification_basis') === null) {
        // Same-sector vocational records saved before this upgrade have no subject or sector; they are listed so the
        // institute can correct them, and the check is added once none remain.
        $missing = $column('student_qualifications', 'vocational_subject') === null
            ? (int) $db->query("SELECT COUNT(*) FROM student_qualifications WHERE subject_basis = 'VOCATIONAL_SAME_SECTOR'")->fetchColumn()
            : (int) $db->query("SELECT COUNT(*) FROM student_qualifications WHERE subject_basis = 'VOCATIONAL_SAME_SECTOR' AND (vocational_subject IS NULL OR vocational_sector IS NULL)")->fetchColumn();
        if ($missing > 0) {
            echo "-- {$missing} same-sector vocational record(s) need their vocational subject and sector; the basis check is added on a later run.\n";
        } else {
            $steps[] = "ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_basis CHECK ((subject_basis = 'VOCATIONAL_SAME_SECTOR') = (vocational_subject IS NOT NULL AND vocational_sector IS NOT NULL) AND (subject_basis = 'EQUIVALENT') = (equivalence_basis IS NOT NULL))";
        }
    }
    if (!$tableExists('student_qualification_history')) {
        $steps[] = "CREATE TABLE student_qualification_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    qualification_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NULL,
    qualification_level ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE') NOT NULL,
    action ENUM('ADDED','CHANGED','REMOVED','RESTORED') NOT NULL,
    before_values JSON NULL,
    after_values JSON NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_qualification_history_student (institute_id, student_id),
    CONSTRAINT fk_qualification_history_record FOREIGN KEY (institute_id, qualification_id, student_id)
        REFERENCES student_qualifications(institute_id, id, student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_qualification_history_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    // 3. Eligibility verification on the admission
    if ($column('admissions', 'eligibility_verified_by') === null) $steps[] = 'ALTER TABLE admissions ADD COLUMN eligibility_verified_by BIGINT UNSIGNED NULL AFTER eligibility_qualification_id';
    if ($column('admissions', 'eligibility_verified_on') === null) $steps[] = 'ALTER TABLE admissions ADD COLUMN eligibility_verified_on DATE NULL AFTER eligibility_verified_by';
    if ($check('admissions', 'chk_admission_eligibility_verified') === null) {
        $steps[] = 'ALTER TABLE admissions ADD CONSTRAINT chk_admission_eligibility_verified CHECK ((eligibility_verified_by IS NULL) = (eligibility_verified_on IS NULL))';
    }
    if (!$constraint('admissions', 'fk_admission_eligibility_verified_by')) {
        $steps[] = 'ALTER TABLE admissions ADD CONSTRAINT fk_admission_eligibility_verified_by FOREIGN KEY (eligibility_verified_by) REFERENCES users(id) ON DELETE RESTRICT';
    }

    // 4. Trade entry qualification 12th, and certificate numbers unique across institutes (review of 4 December 2026)
    if (!str_contains($column('cts_trades', 'entry_qualification_level')['COLUMN_TYPE'] ?? '', '12TH')) {
        $steps[] = "ALTER TABLE cts_trades MODIFY entry_qualification_level ENUM('8TH','10TH','12TH') NULL";
    }
    if (!$constraint('student_certificates', 'uq_certificate_number')) {
        $repeated = (int) $db->query('SELECT COUNT(*) FROM (SELECT certificate_number FROM student_certificates WHERE certificate_number IS NOT NULL GROUP BY certificate_number HAVING COUNT(*) > 1) d')->fetchColumn();
        if ($repeated > 0) throw new RuntimeException("{$repeated} certificate number(s) are recorded more than once; correct them before this upgrade.");
        $steps[] = 'ALTER TABLE student_certificates ADD UNIQUE KEY uq_certificate_number (certificate_number)';
    }

    foreach ($steps as $step) {
        if (is_array($step)) {
            echo $step[0], PHP_EOL;
            if ($apply) ($step[1])();
        } else {
            echo $step, ";\n";
            if ($apply) $db->exec($step);
        }
    }
    echo $steps === [] ? "Nothing to do.\n" : ($apply ? "Admission review fixes upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Admission review fixes upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
