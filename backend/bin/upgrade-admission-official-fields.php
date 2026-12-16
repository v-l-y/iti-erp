<?php
declare(strict_types=1);

// Admission form = the 22 SIDH upload fields (DGT CTS calendar 2026, Annexure-II), decided by the owner on 3 December 2026.
// Removes the extra trainee columns (address and 10th/SSC details, subject basis) and the admission reference and
// undertaking columns, and limits category to General, OBC, SC and ST (Annexure-II row 10). Resumable; MariaDB DDL
// auto-commits, so take a database backup first.
//   php backend/bin/upgrade-admission-official-fields.php --database=<name>                       preview
//   php backend/bin/upgrade-admission-official-fields.php --database=<name> --apply --backup-dir=<dir>
// --apply first writes every value it will drop to <dir>/admission-official-fields-<time>.json (outside the web root).
// The same apply also copies the legacy address and 10th/SSC values to legacy_student_admission_data before
// dropping them; upgrade-admission-form-baseline.php moves them into the final address columns and
// student_qualifications and removes the staging table. A preview creates nothing.
// It refuses, before any change, while trainees still have the Bihar categories EBC or BC: their SIDH category must be
// recorded from the trainee's documents under the applicable State instructions; no mapping is guessed.
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

const STUDENT_COLUMNS = ['address_line', 'address_district', 'address_state', 'address_pin_code', 'tenth_board', 'tenth_roll_number',
    'tenth_passing_year', 'tenth_marks_percentage', 'tenth_science_mathematics', 'tenth_subject_basis'];
const ADMISSION_COLUMNS = ['recorded_admission_reference', 'active_admission_undertaking_received'];
const LEGACY_TABLE = 'legacy_student_admission_data';

try {
    $apply = false;
    $target = null;
    $backupDir = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        elseif (preg_match('/^--backup-dir=(.+)$/D', $arg, $m)) $backupDir = $m[1];
        else throw new InvalidArgumentException('Use --database=<name> [--apply --backup-dir=<directory outside the web root>].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('This upgrade supports local databases only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    if ($apply && ($backupDir === null || !is_dir($backupDir) || !is_writable($backupDir))) {
        throw new RuntimeException('Apply requires --backup-dir=<an existing writable directory outside the web root>.');
    }

    $present = static function (string $table, array $columns) use ($db): array {
        $q = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        return array_values(array_intersect($columns, $q->fetchAll(PDO::FETCH_COLUMN)));
    };
    $studentColumns = $present('students', STUDENT_COLUMNS);
    $admissionColumns = $present('admissions', ADMISSION_COLUMNS);
    $categoryType = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='category'")->fetchColumn();
    $categoryDone = $categoryType === "enum('GENERAL','OBC','SC','ST')";

    if (!$categoryDone) {
        $bihar = (int) $db->query("SELECT COUNT(*) FROM students WHERE category IN ('EBC','BC')")->fetchColumn();
        if ($bihar > 0) {
            throw new RuntimeException("{$bihar} trainee(s) have category EBC or BC. Record each one's SIDH category (General, OBC, SC or ST) "
                . 'from the trainee documents under the applicable State instructions, then run this again. Nothing was changed.');
        }
    }

    $counts = [
        'students' => $studentColumns ? (int) $db->query('SELECT COUNT(*) FROM students')->fetchColumn() : 0,
        'admissions' => $admissionColumns ? (int) $db->query('SELECT COUNT(*) FROM admissions')->fetchColumn() : 0,
    ];
    echo 'Trainee columns to drop: ', $studentColumns ? implode(', ', $studentColumns) : 'none', " ({$counts['students']} trainee rows)\n";
    echo 'Admission columns to drop: ', $admissionColumns ? implode(', ', $admissionColumns) : 'none', " ({$counts['admissions']} admission rows)\n";
    echo 'Category values: ', $categoryDone ? 'already General/OBC/SC/ST' : 'limit to General/OBC/SC/ST', PHP_EOL;

    if ($apply && ($studentColumns || $admissionColumns)) {
        $backup = ['database' => $database, 'created_at' => gmdate('c'), 'students' => [], 'admissions' => []];
        if ($studentColumns) {
            $backup['students'] = $db->query('SELECT id, institute_id, ' . implode(', ', $studentColumns) . ' FROM students ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($admissionColumns) {
            $backup['admissions'] = $db->query('SELECT id, institute_id, ' . implode(', ', $admissionColumns) . ' FROM admissions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        }
        $file = rtrim($backupDir, '/\\') . '/admission-official-fields-' . gmdate('Ymd-His') . '.json';
        $json = json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($file, $json, LOCK_EX) !== strlen($json)) throw new RuntimeException("Could not write the backup {$file}; nothing was changed.");
        @chmod($file, 0600);
        echo "Backup written: {$file} (", count($backup['students']), ' trainee rows, ', count($backup['admissions']), " admission rows)\n";
    }

    $run = static function (string $sql) use ($db, $apply): void {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    };
    // Preserve the legacy address and 10th/SSC values until upgrade-admission-form-baseline.php has created
    // the final students address columns and student_qualifications table (step 19 in DEPLOYMENT.md).
    if ($studentColumns !== []) {
        $legacyExists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . LEGACY_TABLE . "'")->fetchColumn();
        if (!$legacyExists) {
            $run('CREATE TABLE ' . LEGACY_TABLE . " (
                student_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                institute_id BIGINT UNSIGNED NOT NULL,
                address_line VARCHAR(255) NULL,
                address_district VARCHAR(100) NULL,
                address_state VARCHAR(100) NULL,
                address_pin_code CHAR(6) NULL,
                tenth_board VARCHAR(150) NULL,
                tenth_roll_number VARCHAR(50) NULL,
                tenth_passing_year SMALLINT UNSIGNED NULL,
                tenth_marks_percentage DECIMAL(5,2) NULL,
                tenth_science_mathematics BOOLEAN NULL,
                tenth_subject_basis ENUM('SCIENCE_MATHEMATICS','SAME_SECTOR_VOCATIONAL','NEITHER') NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        $select = array_map(static fn(string $column): string => in_array($column, $studentColumns, true) ? "`{$column}`" : 'NULL', STUDENT_COLUMNS);
        $run('INSERT IGNORE INTO ' . LEGACY_TABLE . ' (student_id, institute_id, ' . implode(', ', STUDENT_COLUMNS) . ')
            SELECT id, institute_id, ' . implode(', ', $select) . ' FROM students ORDER BY id');
    }
    if ($studentColumns) {
        $run('ALTER TABLE students ' . implode(', ', array_map(static fn(string $c) => "DROP COLUMN {$c}", $studentColumns)));
    }
    if (!$categoryDone) {
        $run("ALTER TABLE students MODIFY category ENUM('GENERAL','OBC','SC','ST') NOT NULL");
    }
    if ($admissionColumns) {
        $run('ALTER TABLE admissions ' . implode(', ', array_map(static fn(string $c) => "DROP COLUMN {$c}", $admissionColumns)));
    }
    echo $apply ? "Admission official-fields upgrade complete.\n" : "Preview only; no changes made. Back up the database before applying.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Admission official-fields upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
