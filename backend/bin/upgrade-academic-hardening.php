<?php
declare(strict_types=1);

// Academic/SIDH hardening (15.12.2026):
//   * sidh_sync_log for the trusted SIDH sync command (if an earlier upgrade did not create it)
//   * admission_portal_history.recorded_by may be NULL for system-sync observations
//   * DB-level unique ITICAT roll for PENDING/CORRECTION_REQUIRED/APPROVED admissions
// Idempotent, local databases only. Preview first, back up, then --apply.
//   php backend/bin/upgrade-academic-hardening.php --database=<name> [--apply]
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

    $steps = [];

    // 1. SIDH sync log (same table as upgrade-sidh-sync-log.php; created here when missing).
    $table = $db->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sidh_sync_log'");
    $table->execute();
    if (!$table->fetchColumn()) {
        $steps[] = "
CREATE TABLE sidh_sync_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    sync_type ENUM('FULL', 'SINGLE_SRN', 'TEST') NOT NULL,
    status ENUM('STARTED', 'COMPLETED', 'FAILED') NOT NULL DEFAULT 'STARTED',
    records_fetched INT UNSIGNED DEFAULT 0,
    records_updated INT UNSIGNED DEFAULT 0,
    records_skipped INT UNSIGNED DEFAULT 0,
    records_failed INT UNSIGNED DEFAULT 0,
    error_message TEXT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    completed_at DATETIME(6) NULL,
    CONSTRAINT fk_sidh_sync_log_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    INDEX idx_sidh_sync_log_institute_time (institute_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    // 2. System SIDH observations are written with recorded_by = NULL.
    $portalColumn = $db->prepare(
        "SELECT IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admission_portal_history' AND COLUMN_NAME = 'recorded_by'"
    );
    $portalColumn->execute();
    $nullable = $portalColumn->fetchColumn();
    if ($nullable === false) {
        throw new RuntimeException('admission_portal_history.recorded_by was not found. Apply the earlier admission upgrades first.');
    }
    if ($nullable !== 'YES') {
        $steps[] = 'ALTER TABLE admission_portal_history MODIFY COLUMN recorded_by BIGINT UNSIGNED NULL';
    }

    // 3. One active ITICAT roll per institute: a generated column that is NULL unless the
    //    admission is open/approved, with a unique key. Detect existing duplicates first.
    $column = $db->prepare(
        "SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions' AND COLUMN_NAME = 'iticat_active_roll'"
    );
    $column->execute();
    $hasColumn = (bool) $column->fetchColumn();
    $index = $db->prepare(
        "SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions' AND INDEX_NAME = 'uq_admission_active_iticat_roll'"
    );
    $index->execute();
    $hasIndex = (bool) $index->fetchColumn();

    if (!$hasColumn || !$hasIndex) {
        $duplicates = $db->query(
            "SELECT institute_id, iticat_roll_number, COUNT(*) AS active_count, GROUP_CONCAT(id ORDER BY id) AS admission_ids
             FROM admissions
             WHERE admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED')
               AND iticat_roll_number IS NOT NULL AND TRIM(iticat_roll_number) <> ''
             GROUP BY institute_id, iticat_roll_number
             HAVING COUNT(*) > 1
             ORDER BY institute_id, iticat_roll_number"
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($duplicates !== []) {
            foreach ($duplicates as $duplicate) {
                echo "Duplicate ITICAT roll in institute {$duplicate['institute_id']}: '{$duplicate['iticat_roll_number']}' "
                    . "is on {$duplicate['active_count']} active admissions (IDs {$duplicate['admission_ids']}).\n";
            }
            throw new RuntimeException(
                'Resolve these duplicate ITICAT roll numbers before adding uq_admission_active_iticat_roll. '
                . 'Change the roll on the incorrect pending/approved admission, or end/reject the duplicate so it is no longer '
                . 'PENDING, CORRECTION_REQUIRED or APPROVED, then re-run this preview.'
            );
        }
    }
    if (!$hasColumn) {
        $steps[] = "ALTER TABLE admissions ADD COLUMN iticat_active_roll VARCHAR(30) GENERATED ALWAYS AS (CASE WHEN admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED') AND iticat_roll_number IS NOT NULL AND TRIM(iticat_roll_number) <> '' THEN iticat_roll_number END) STORED";
    }
    if (!$hasIndex) {
        $steps[] = 'ALTER TABLE admissions ADD UNIQUE KEY uq_admission_active_iticat_roll (institute_id, iticat_active_roll)';
    }

    if ($steps === []) {
        echo "Nothing to do.\n";
        exit(0);
    }
    foreach ($steps as $step) {
        echo trim($step), ";\n";
        if ($apply) $db->exec($step);
    }
    echo $apply ? "Academic hardening upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Academic hardening upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
