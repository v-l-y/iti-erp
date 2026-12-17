<?php
declare(strict_types=1);

// Admission / enrollment state separation (16.12.2026):
//   * official status MIGRATED -> DET_UPLOADED; record whether a SENT_BACK came from DET or SIDH
//   * enrollments get PROVISIONAL before SIDH verification/PRN confirms them as ACTIVE
//   * confirmed_at/confirmed_by and a live-enrollment uniqueness guard
// Existing ACTIVE enrollments without SIDH_VERIFIED + PRN become PROVISIONAL. Ended enrollments keep their status.
// Preview first, back up, then apply to the matching configured database.
//   php backend/bin/upgrade-admission-enrollment-states.php --database=<name> [--apply]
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
        throw new RuntimeException('This upgrade supports the configured local database host only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) {
        throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    }

    $column = static function (string $table, string $name) use ($db): ?array {
        $stmt = $db->prepare(
            'SELECT COLUMN_TYPE, COLUMN_DEFAULT, IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    };
    $hasTable = static function (string $table) use ($db): bool {
        $stmt = $db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    };
    $checkClause = static function (string $table, string $name) use ($db): ?string {
        $stmt = $db->prepare(
            'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?'
        );
        $stmt->execute([$table, $name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    };
    $indexExists = static function (string $table, string $index) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1'
        );
        $stmt->execute([$table, $index]);
        return (bool) $stmt->fetchColumn();
    };
    $foreignKeyExists = static function (string $table, string $name) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = \'FOREIGN KEY\''
        );
        $stmt->execute([$table, $name]);
        return (bool) $stmt->fetchColumn();
    };
    $count = static function (string $sql) use ($db): int {
        return (int) $db->query($sql)->fetchColumn();
    };

    if (!$hasTable('admissions') || !$hasTable('admission_portal_history') || !$hasTable('enrollments')) {
        throw new RuntimeException('The admission/enrollment tables were not found. Apply the earlier admission upgrades first.');
    }
    if (!in_array('id', array_map('strtolower', array_column($db->query('SHOW COLUMNS FROM enrollments')->fetchAll(PDO::FETCH_ASSOC), 'Field')), true)) {
        throw new RuntimeException('enrollments table is not readable.');
    }

    $steps = [];
    $portalEnum = "ENUM('NOT_TRACKED','SENT_BACK','DET_UPLOADED','SIDH_VERIFIED')";
    $portalEnumLower = strtolower($portalEnum);

    // ---- Official admission status and return stage ----
    $hasAdmissionReturn = $column('admissions', 'portal_return_stage') !== null;
    if (!$hasAdmissionReturn) {
        $steps[] = "ALTER TABLE admissions ADD COLUMN portal_return_stage ENUM('DET','SIDH','UNKNOWN') NULL AFTER portal_status";
    }
    $legacyReturns = $hasAdmissionReturn
        ? $count("SELECT COUNT(*) FROM admissions WHERE portal_status = 'SENT_BACK' AND portal_return_stage IS NULL")
        : $count("SELECT COUNT(*) FROM admissions WHERE portal_status = 'SENT_BACK'");
    if ($legacyReturns > 0) {
        $steps[] = "UPDATE admissions SET portal_return_stage = 'UNKNOWN' WHERE portal_status = 'SENT_BACK' AND portal_return_stage IS NULL";
        echo "Legacy SENT_BACK admissions without a recorded source: {$legacyReturns} (will be marked UNKNOWN).\n";
    }
    if ($hasAdmissionReturn && $count("SELECT COUNT(*) FROM admissions WHERE portal_status <> 'SENT_BACK' AND portal_return_stage IS NOT NULL") > 0) {
        $steps[] = "UPDATE admissions SET portal_return_stage = NULL WHERE portal_status <> 'SENT_BACK' AND portal_return_stage IS NOT NULL";
    }

    $admissionPortal = $column('admissions', 'portal_status');
    if ($admissionPortal === null) throw new RuntimeException('admissions.portal_status was not found.');
    $admissionPortalLower = strtolower((string) $admissionPortal['COLUMN_TYPE']);
    if (str_contains($admissionPortalLower, "'migrated'")) {
        $steps[] = "ALTER TABLE admissions MODIFY COLUMN portal_status ENUM('NOT_TRACKED','SENT_BACK','MIGRATED','DET_UPLOADED','SIDH_VERIFIED') NOT NULL DEFAULT 'NOT_TRACKED'";
        $steps[] = "UPDATE admissions SET portal_status = 'DET_UPLOADED' WHERE portal_status = 'MIGRATED'";
    }
    if (str_contains($admissionPortalLower, "'migrated'") || $admissionPortalLower !== $portalEnumLower) {
        $steps[] = "ALTER TABLE admissions MODIFY COLUMN portal_status {$portalEnum} NOT NULL DEFAULT 'NOT_TRACKED'";
    }

    $hasHistoryReturn = $column('admission_portal_history', 'return_stage') !== null;
    if (!$hasHistoryReturn) {
        $steps[] = "ALTER TABLE admission_portal_history ADD COLUMN return_stage ENUM('DET','SIDH','UNKNOWN') NULL AFTER portal_status";
    }
    $legacyHistory = $hasHistoryReturn
        ? $count("SELECT COUNT(*) FROM admission_portal_history WHERE portal_status = 'SENT_BACK' AND return_stage IS NULL")
        : $count("SELECT COUNT(*) FROM admission_portal_history WHERE portal_status = 'SENT_BACK'");
    if ($legacyHistory > 0) {
        $steps[] = "UPDATE admission_portal_history SET return_stage = 'UNKNOWN' WHERE portal_status = 'SENT_BACK' AND return_stage IS NULL";
        echo "Legacy SENT_BACK history observations without a recorded source: {$legacyHistory} (will be marked UNKNOWN).\n";
    }
    if ($hasHistoryReturn && $count("SELECT COUNT(*) FROM admission_portal_history WHERE portal_status <> 'SENT_BACK' AND return_stage IS NOT NULL") > 0) {
        $steps[] = "UPDATE admission_portal_history SET return_stage = NULL WHERE portal_status <> 'SENT_BACK' AND return_stage IS NOT NULL";
    }
    $historyPortal = $column('admission_portal_history', 'portal_status');
    if ($historyPortal === null) throw new RuntimeException('admission_portal_history.portal_status was not found.');
    $historyPortalLower = strtolower((string) $historyPortal['COLUMN_TYPE']);
    if (str_contains($historyPortalLower, "'migrated'")) {
        $steps[] = "ALTER TABLE admission_portal_history MODIFY COLUMN portal_status ENUM('NOT_TRACKED','SENT_BACK','MIGRATED','DET_UPLOADED','SIDH_VERIFIED') NOT NULL";
        $steps[] = "UPDATE admission_portal_history SET portal_status = 'DET_UPLOADED' WHERE portal_status = 'MIGRATED'";
    }
    if (str_contains($historyPortalLower, "'migrated'") || $historyPortalLower !== $portalEnumLower) {
        $steps[] = "ALTER TABLE admission_portal_history MODIFY COLUMN portal_status {$portalEnum} NOT NULL";
    }

    $srnClause = $checkClause('admissions', 'chk_admission_portal_srn');
    if ($srnClause !== null && !str_contains($srnClause, "'DET_UPLOADED'")) {
        $steps[] = 'ALTER TABLE admissions DROP CONSTRAINT chk_admission_portal_srn';
        $steps[] = "ALTER TABLE admissions ADD CONSTRAINT chk_admission_portal_srn CHECK (portal_status NOT IN ('DET_UPLOADED','SIDH_VERIFIED') OR state_registration_number IS NOT NULL)";
    }
    $returnClause = $checkClause('admissions', 'chk_admission_portal_return');
    if ($returnClause === null) {
        $steps[] = "ALTER TABLE admissions ADD CONSTRAINT chk_admission_portal_return CHECK ((portal_status = 'SENT_BACK' AND portal_return_stage IS NOT NULL) OR (portal_status <> 'SENT_BACK' AND portal_return_stage IS NULL))";
    }
    // Portal state invariants AdmissionPortalPolicy already relies on: only an institute-approved admission
    // advances officially, and SIDH verification always carries the verified status and a non-empty PRN.
    if ($checkClause('admissions', 'chk_admission_portal_approved') === null) {
        $badPortalApproval = $count("SELECT COUNT(*) FROM admissions WHERE portal_status <> 'NOT_TRACKED' AND admission_status <> 'APPROVED'");
        if ($badPortalApproval > 0) {
            throw new RuntimeException("{$badPortalApproval} admission(s) have a portal status but are not APPROVED. Correct those records before adding chk_admission_portal_approved.");
        }
        $steps[] = "ALTER TABLE admissions ADD CONSTRAINT chk_admission_portal_approved CHECK (portal_status = 'NOT_TRACKED' OR admission_status = 'APPROVED')";
    }
    if ($checkClause('admissions', 'chk_admission_portal_verified_state') === null) {
        $badPortalVerified = $count("SELECT COUNT(*) FROM admissions WHERE portal_status = 'SIDH_VERIFIED' AND (verification_status <> 'VERIFIED' OR prn IS NULL OR TRIM(prn) = '')");
        if ($badPortalVerified > 0) {
            throw new RuntimeException("{$badPortalVerified} SIDH-verified admission(s) lack VERIFIED status or a PRN. Correct those records before adding chk_admission_portal_verified_state.");
        }
        $steps[] = "ALTER TABLE admissions ADD CONSTRAINT chk_admission_portal_verified_state CHECK (portal_status <> 'SIDH_VERIFIED' OR (verification_status = 'VERIFIED' AND prn IS NOT NULL AND TRIM(prn) <> ''))";
    }
    if ($checkClause('admission_portal_history', 'chk_admission_portal_history_return') === null) {
        // The UPDATE steps above put legacy SENT_BACK/null and non-SENT_BACK/stage rows into the required shape.
        $steps[] = "ALTER TABLE admission_portal_history ADD CONSTRAINT chk_admission_portal_history_return CHECK ((portal_status = 'SENT_BACK' AND return_stage IS NOT NULL) OR (portal_status <> 'SENT_BACK' AND return_stage IS NULL))";
    }

    // Review hardening: the original NULL-safe holes let half-populated rows pass a CHECK (NULL is not FALSE).
    // Refresh an older definition in place so an already-upgraded database also gets the strict checks.
    $refreshCheck = static function (string $table, string $name, string $fixedSql, callable $isFixed) use (&$steps, $checkClause): void {
        $clause = $checkClause($table, $name);
        if ($clause !== null && $isFixed($clause)) return;
        if ($clause !== null) $steps[] = "ALTER TABLE {$table} DROP CONSTRAINT {$name}";
        $steps[] = $fixedSql;
    };
    $refreshCheck('students', 'chk_student_uid',
        "ALTER TABLE students ADD CONSTRAINT chk_student_uid CHECK ((uid_cipher IS NULL AND uid_hash IS NULL AND uid_last4 IS NULL) OR (uid_cipher IS NOT NULL AND uid_hash IS NOT NULL AND CHAR_LENGTH(uid_hash) = 64 AND uid_last4 IS NOT NULL AND uid_last4 REGEXP '^[0-9]{4}\$'))",
        static fn(string $clause): bool => (bool) preg_match('/uid_hash`?\s+is\s+not\s+null/i', $clause) && (bool) preg_match('/uid_last4`?\s+is\s+not\s+null/i', $clause));
    $refreshCheck('students', 'chk_student_apaar',
        "ALTER TABLE students ADD CONSTRAINT chk_student_apaar CHECK (apaar_id IS NULL OR (apaar_consent IS NOT NULL AND apaar_consent = TRUE AND CHAR_LENGTH(apaar_id) = 12 AND apaar_id NOT REGEXP '[^0-9]'))",
        static fn(string $clause): bool => (bool) preg_match('/apaar_consent`?\s+is\s+not\s+null/i', $clause));
    $refreshCheck('student_qualifications', 'chk_student_qualification_marks',
        'ALTER TABLE student_qualifications ADD CONSTRAINT chk_student_qualification_marks CHECK ((total_marks IS NULL AND obtained_marks IS NULL) OR (total_marks IS NOT NULL AND obtained_marks IS NOT NULL AND total_marks > 0 AND obtained_marks >= 0 AND obtained_marks <= total_marks))',
        static fn(string $clause): bool => (bool) preg_match('/total_marks`?\s+is\s+not\s+null/i', $clause) && (bool) preg_match('/obtained_marks`?\s+is\s+not\s+null/i', $clause));

    // ---- Enrollment lifecycle ----
    $status = $column('enrollments', 'status');
    if ($status === null) throw new RuntimeException('enrollments.status was not found.');
    $endClause = $checkClause('enrollments', 'chk_enrollment_end');
    if ($endClause !== null && !str_contains($endClause, 'PROVISIONAL')) {
        $steps[] = 'ALTER TABLE enrollments DROP CONSTRAINT chk_enrollment_end';
    }
    $hasConfirmedAt = $column('enrollments', 'confirmed_at') !== null;
    if (!$hasConfirmedAt) {
        $steps[] = 'ALTER TABLE enrollments ADD COLUMN confirmed_at DATETIME NULL AFTER enrolled_at';
    }
    if ($column('enrollments', 'confirmed_by') === null) {
        $steps[] = 'ALTER TABLE enrollments ADD COLUMN confirmed_by BIGINT UNSIGNED NULL AFTER confirmed_at';
    }
    $enrollmentEnum = "ENUM('PROVISIONAL','ACTIVE','COMPLETED','WITHDRAWN','CANCELLED')";
    if (strtolower((string) $status['COLUMN_TYPE']) !== strtolower($enrollmentEnum)
        || trim((string) $status['COLUMN_DEFAULT'], "'") !== 'PROVISIONAL') {
        $steps[] = "ALTER TABLE enrollments MODIFY COLUMN status {$enrollmentEnum} NOT NULL DEFAULT 'PROVISIONAL'";
    }
    if ($column('enrollments', 'live_student_id') === null) {
        $steps[] = 'ALTER TABLE enrollments ADD COLUMN live_student_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status IN (\'PROVISIONAL\',\'ACTIVE\') THEN student_id ELSE NULL END) STORED AFTER active_student_id';
    }
    if (!$indexExists('enrollments', 'uq_enrollment_live_student')) {
        $steps[] = 'ALTER TABLE enrollments ADD UNIQUE KEY uq_enrollment_live_student (live_student_id)';
    }

    // Verified legacy rows get the confirmation evidence; unverified ACTIVE rows become PROVISIONAL below.
    $verified = "a.portal_status = 'SIDH_VERIFIED' AND a.prn IS NOT NULL AND TRIM(a.prn) <> ''";
    $needsVerifiedBackfill = !$hasConfirmedAt || $count(
        "SELECT COUNT(*) FROM enrollments e JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
         WHERE {$verified} AND e.confirmed_at IS NULL"
    ) > 0;
    if ($needsVerifiedBackfill) {
        $steps[] = "UPDATE enrollments e
        JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
        SET e.confirmed_at = COALESCE(
                (SELECT MIN(h.recorded_at) FROM admission_portal_history h
                 WHERE h.institute_id = e.institute_id AND h.admission_id = a.id AND h.portal_status = 'SIDH_VERIFIED'),
                a.portal_updated_at, e.enrolled_at),
            e.confirmed_by = COALESCE(
                (SELECT h.recorded_by FROM admission_portal_history h
                 WHERE h.institute_id = e.institute_id AND h.admission_id = a.id AND h.portal_status = 'SIDH_VERIFIED'
                   AND h.recorded_by IS NOT NULL ORDER BY h.recorded_at, h.id LIMIT 1),
                a.portal_updated_by)
        WHERE {$verified} AND e.confirmed_at IS NULL";
    }
    $needsCompletedBackfill = !$hasConfirmedAt || $count("SELECT COUNT(*) FROM enrollments e WHERE e.status = 'COMPLETED' AND e.confirmed_at IS NULL") > 0;
    if ($needsCompletedBackfill) {
        $steps[] = "UPDATE enrollments e SET e.confirmed_at = COALESCE(e.ended_at, e.updated_at, e.enrolled_at), e.confirmed_by = COALESCE(e.confirmed_by, e.ended_by)
        WHERE e.status = 'COMPLETED' AND e.confirmed_at IS NULL";
    }
    // An enrollment with an exam result or a certificate must already be SIDH-confirmed: exams need the PRN.
    // Turning such a record PROVISIONAL would leave a provisional trainee with results or an issued NTC, so the
    // upgrade lists them and stops until the PRN is recorded (or the record is corrected).
    $contradictory = $db->query(
        "SELECT e.id, e.status, a.application_number,
                (SELECT COUNT(*) FROM student_exam_attempts x WHERE x.institute_id = e.institute_id AND x.enrollment_id = e.id) AS attempts,
                (SELECT MAX(c.issue_status) FROM student_certificates c WHERE c.institute_id = e.institute_id AND c.enrollment_id = e.id) AS certificate
         FROM enrollments e JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
         WHERE e.status IN ('ACTIVE','PROVISIONAL') AND NOT ({$verified})
           AND (EXISTS (SELECT 1 FROM student_exam_attempts x WHERE x.institute_id = e.institute_id AND x.enrollment_id = e.id)
                OR EXISTS (SELECT 1 FROM student_certificates c WHERE c.institute_id = e.institute_id AND c.enrollment_id = e.id))
         ORDER BY e.id"
    )->fetchAll();
    if ($contradictory !== []) {
        echo "Enrollments without SIDH_VERIFIED + PRN that already have exam results or a certificate: " . count($contradictory) . "\n";
        foreach (array_slice($contradictory, 0, 50) as $row) {
            echo "  enrollment #{$row['id']} ({$row['status']}, {$row['application_number']}): {$row['attempts']} exam attempt(s), certificate "
                . ($row['certificate'] ?? 'none') . "\n";
        }
        if (count($contradictory) > 50) echo '  ... and ' . (count($contradictory) - 50) . " more.\n";
        throw new RuntimeException('Record the SIDH verification and PRN for these admissions (or correct the records) before this upgrade.');
    }
    $unverifiedActive = $count(
        "SELECT COUNT(*) FROM enrollments e JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
         WHERE e.status = 'ACTIVE' AND NOT ({$verified})"
    );
    if ($unverifiedActive > 0) {
        $steps[] = "UPDATE enrollments e JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
            SET e.status = 'PROVISIONAL', e.confirmed_at = NULL, e.confirmed_by = NULL
            WHERE e.status = 'ACTIVE' AND NOT ({$verified})";
        echo "Existing ACTIVE enrollments without SIDH_VERIFIED + PRN: {$unverifiedActive} (will become PROVISIONAL).\n";
    }

    if ($endClause === null || !str_contains($endClause, 'PROVISIONAL')) {
        $steps[] = "ALTER TABLE enrollments ADD CONSTRAINT chk_enrollment_end CHECK ((status IN ('PROVISIONAL','ACTIVE') AND ended_at IS NULL AND ended_by IS NULL AND ended_reason IS NULL) OR (status IN ('COMPLETED','WITHDRAWN','CANCELLED') AND ended_at IS NOT NULL AND ended_by IS NOT NULL AND ended_reason IS NOT NULL))";
    }
    if ($checkClause('enrollments', 'chk_enrollment_confirmation') === null) {
        $steps[] = "ALTER TABLE enrollments ADD CONSTRAINT chk_enrollment_confirmation CHECK ((status <> 'PROVISIONAL' OR (confirmed_at IS NULL AND confirmed_by IS NULL)) AND (status NOT IN ('ACTIVE','COMPLETED') OR confirmed_at IS NOT NULL))";
    }
    if (!$foreignKeyExists('enrollments', 'fk_enrollment_confirmed_by')) {
        $steps[] = 'ALTER TABLE enrollments ADD CONSTRAINT fk_enrollment_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE RESTRICT';
    }

    $steps = array_values(array_filter($steps));
    if ($steps === []) {
        echo "Nothing to do.\n";
        exit(0);
    }
    foreach ($steps as $step) {
        echo preg_replace('/\s+/', ' ', trim($step)), ";\n";
        if ($apply) $db->exec($step);
    }
    echo $apply ? "Admission/enrollment state upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Admission/enrollment state upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
