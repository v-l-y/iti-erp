<?php
declare(strict_types=1);

// Release an ITICAT roll when the approved admission's enrollment is withdrawn or cancelled, so the freed seat can
// be used to re-admit the same candidate. The generated unique column excludes released rolls. Additive and
// re-runnable. Preview first, back up, then --apply.
//   php backend/bin/upgrade-admission-iticat-roll-release.php --database=<name> [--apply]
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
    if ($apply && $target !== $database) {
        throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    }

    $columns = $db->query(
        "SELECT COLUMN_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions'
           AND COLUMN_NAME IN ('iticat_roll_released', 'iticat_active_roll')"
    )->fetchAll(PDO::FETCH_ASSOC);
    $byName = [];
    foreach ($columns as $row) $byName[$row['COLUMN_NAME']] = (string) ($row['GENERATION_EXPRESSION'] ?? '');
    $hasFlag = array_key_exists('iticat_roll_released', $byName);
    $hasRollColumn = array_key_exists('iticat_active_roll', $byName);
    $rollExpressionCurrent = $hasRollColumn
        && str_contains(strtolower($byName['iticat_active_roll']), 'iticat_roll_released');
    $hasIndex = (bool) $db->query(
        "SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions'
           AND INDEX_NAME = 'uq_admission_active_iticat_roll' LIMIT 1"
    )->fetchColumn();

    $duplicates = $db->query(
        "SELECT a.institute_id, a.iticat_roll_number, COUNT(*) AS active_count, GROUP_CONCAT(a.id ORDER BY a.id) AS admission_ids
         FROM admissions a
         WHERE a.admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED')
           AND a.iticat_roll_number IS NOT NULL AND TRIM(a.iticat_roll_number) <> ''
           AND NOT EXISTS (
               SELECT 1 FROM enrollments e
               WHERE e.institute_id = a.institute_id AND e.admission_id = a.id
                 AND e.status IN ('WITHDRAWN','CANCELLED')
           )
         GROUP BY a.institute_id, a.iticat_roll_number
         HAVING COUNT(*) > 1
         ORDER BY a.institute_id, a.iticat_roll_number"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($duplicates !== []) {
        foreach ($duplicates as $duplicate) {
            echo "Duplicate ITICAT roll in institute {$duplicate['institute_id']}: '{$duplicate['iticat_roll_number']}' "
                . "is on {$duplicate['active_count']} live admissions (IDs {$duplicate['admission_ids']}).\n";
        }
        throw new RuntimeException(
            'Resolve these duplicate live ITICAT roll numbers before rebuilding uq_admission_active_iticat_roll.'
        );
    }

    $endedUnflagged = (int) $db->query(
        "SELECT COUNT(*) FROM admissions a
         WHERE a.admission_status = 'APPROVED'
           AND EXISTS (
               SELECT 1 FROM enrollments e
               WHERE e.institute_id = a.institute_id AND e.admission_id = a.id
                 AND e.status IN ('WITHDRAWN','CANCELLED')
           )"
        . ($hasFlag ? ' AND a.iticat_roll_released = FALSE' : '')
    )->fetchColumn();

    $steps = [];
    if (!$hasFlag) {
        $steps[] = 'ALTER TABLE admissions ADD COLUMN iticat_roll_released BOOLEAN NOT NULL DEFAULT FALSE AFTER iticat_roll_number';
    }
    if ($endedUnflagged > 0) {
        $steps[] = "UPDATE admissions a JOIN enrollments e ON e.institute_id = a.institute_id AND e.admission_id = a.id
                    SET a.iticat_roll_released = TRUE
                    WHERE a.admission_status = 'APPROVED' AND e.status IN ('WITHDRAWN','CANCELLED')";
    }
    if (!$rollExpressionCurrent) {
        if ($hasIndex) $steps[] = 'ALTER TABLE admissions DROP INDEX uq_admission_active_iticat_roll';
        if ($hasRollColumn) $steps[] = 'ALTER TABLE admissions DROP COLUMN iticat_active_roll';
        $steps[] = "ALTER TABLE admissions ADD COLUMN iticat_active_roll VARCHAR(30) GENERATED ALWAYS AS (CASE WHEN admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED') AND iticat_roll_released = FALSE AND iticat_roll_number IS NOT NULL AND TRIM(iticat_roll_number) <> '' THEN iticat_roll_number END) STORED";
    }
    if (!$hasIndex || !$rollExpressionCurrent) {
        $steps[] = 'ALTER TABLE admissions ADD UNIQUE KEY uq_admission_active_iticat_roll (institute_id, iticat_active_roll)';
    }

    if ($steps === []) {
        echo "Nothing to do: ITICAT rolls are already released when an enrollment is withdrawn or cancelled.\n";
        exit(0);
    }
    foreach ($steps as $sql) {
        echo trim($sql), ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $apply
        ? "Applied. Withdrawn/cancelled enrollments no longer hold their ITICAT roll.\n"
        : "Preview only. Back up, then re-run with --apply --database={$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'ITICAT roll release upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
