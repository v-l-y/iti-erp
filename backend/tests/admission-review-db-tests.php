<?php
declare(strict_types=1);

// Disposable-database regression checks for the admission review fixes:
//   * NULL-safe student CHECK constraints (Aadhaar, APAAR, qualification marks)
//   * portal-state CHECK constraints
//   * SIDH sync confirmation actor and confirmation of an unchanged SIDH_VERIFIED admission
// Run after the API suite on the same dedicated TEST_DB_NAME disposable database.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/AdmissionPortalPolicy.php';

$databaseName = ApiConfig::get('DB_NAME');
$expectedDatabase = getenv('TEST_DB_NAME');
if (ApiConfig::get('APP_ENV') !== 'testing'
    || getenv('TEST_DB_DISPOSABLE') !== '1'
    || !is_string($databaseName)
    || !is_string($expectedDatabase)
    || $databaseName !== $expectedDatabase
    || preg_match('/\Aiti_erp_test(?:_[a-z0-9]+)?\z/i', $databaseName) !== 1) {
    fwrite(STDERR, "Admission review DB tests require APP_ENV=testing and the matching dedicated TEST_DB_NAME.\n");
    exit(2);
}

$pdo = Database::connection();
$passed = 0;
$failed = 0;
$failures = [];
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed, &$failures): void {
    if ($ok) {
        $passed++;
        echo "  PASS {$label}\n";
    } else {
        $failed++;
        $failures[] = $label . ($detail !== '' ? " — {$detail}" : '');
        echo "  FAIL {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$writableColumns = static function (string $table) use ($pdo): array {
    $stmt = $pdo->prepare(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA NOT LIKE '%GENERATED%'
         ORDER BY ORDINAL_POSITION"
    );
    $stmt->execute([$table]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
};
$insertCopy = static function (string $table, array $row) use ($pdo, $writableColumns): int {
    $columns = array_values(array_intersect($writableColumns($table), array_keys($row)));
    $sql = "INSERT INTO {$table} (`" . implode('`, `', $columns) . '`) VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_map(static fn(string $column) => $row[$column], $columns));
    return (int) $pdo->lastInsertId();
};
$expectCheckFailure = static function (callable $work, string $constraint, string $label) use ($check): void {
    try {
        $work();
        $check(false, $label, 'the statement was accepted');
    } catch (PDOException $error) {
        // MariaDB reports a CHECK violation as SQLSTATE 23000; MySQL 8 reports HY000 with driver code 3819.
        $sqlState = (string) $error->getCode();
        $driverCode = (int) ($error->errorInfo[1] ?? 0);
        $isCheckViolation = $sqlState === '23000' || ($sqlState === 'HY000' && $driverCode === 3819);
        $check($isCheckViolation && str_contains($error->getMessage(), $constraint), $label,
            'got ' . $error->getMessage());
    }
};

echo "\n=== ADMISSION REVIEW DB CHECKS ===\n";
$pdo->beginTransaction();
try {
    $base = $pdo->query("SELECT * FROM students WHERE user_id IS NULL AND apaar_id IS NULL ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($base)) throw new RuntimeException('No usable student row exists; run the API suite before this test.');
    $counter = 0;
    $studentCopy = static function (array $overrides) use ($base, &$counter): array {
        $counter++;
        $unique = substr(bin2hex(random_bytes(5)) . $counter, 0, 10);
        $row = array_merge($base, [
            'user_id' => null,
            'mobile_number' => '9' . substr(preg_replace('/\D/', '', (string) (hexdec($unique) . '900000000')), 0, 9),
            'email' => "review.{$unique}.{$counter}@example.test",
            'uid_cipher' => null, 'uid_hash' => null, 'uid_last4' => null,
            'apaar_id' => null, 'apaar_consent' => null, 'apaar_consent_form_reference' => null,
            'apaar_consent_signed_at' => null, 'apaar_consent_signed_by' => null,
        ], $overrides);
        unset($row['id'], $overrides['id']);
        return $row;
    };

    $badUid = $studentCopy(['uid_cipher' => 'ciphertext', 'uid_hash' => null, 'uid_last4' => null]);
    $expectCheckFailure(static fn(): int => $insertCopy('students', $badUid), 'chk_student_uid',
        'chk_student_uid rejects Aadhaar ciphertext with a NULL hash or last4');
    $badApaar = $studentCopy(['apaar_id' => '123456789012', 'apaar_consent' => null]);
    $expectCheckFailure(static fn(): int => $insertCopy('students', $badApaar), 'chk_student_apaar',
        'chk_student_apaar rejects an APAAR ID with NULL consent');

    $validCopy = $studentCopy([]);
    $newStudentId = $insertCopy('students', $validCopy);
    $qualification = $pdo->query(
        'SELECT * FROM student_qualifications WHERE removed_at IS NULL ORDER BY id LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!is_array($qualification)) throw new RuntimeException('No qualification row exists for the marks constraint test.');
    $badMarks = array_merge($qualification, [
        'institute_id' => $validCopy['institute_id'],
        'student_id' => $newStudentId,
        'total_marks' => '100.00',
        'obtained_marks' => null,
    ]);
    unset($badMarks['id']);
    $expectCheckFailure(static fn(): int => $insertCopy('student_qualifications', $badMarks), 'chk_student_qualification_marks',
        'chk_student_qualification_marks rejects total marks without obtained marks');

    $pending = $pdo->query("SELECT id FROM admissions WHERE admission_status = 'PENDING' AND portal_status = 'NOT_TRACKED' ORDER BY id LIMIT 1")->fetchColumn();
    if (is_int($pending) || ctype_digit((string) $pending)) {
        $expectCheckFailure(static function () use ($pdo, $pending): void {
            $pdo->prepare("UPDATE admissions SET portal_status = 'DET_UPLOADED', state_registration_number = ? WHERE id = ?")
                ->execute(['PORTALCHECK' . bin2hex(random_bytes(3)), $pending]);
        }, 'chk_admission_portal_approved', 'chk_admission_portal_approved rejects a portal stage on an unapproved admission');
    }
    $approved = $pdo->query("SELECT id FROM admissions WHERE admission_status = 'APPROVED' AND portal_status = 'NOT_TRACKED' AND prn IS NULL AND verification_status = 'PENDING' ORDER BY id LIMIT 1")->fetchColumn();
    if (is_int($approved) || ctype_digit((string) $approved)) {
        $expectCheckFailure(static function () use ($pdo, $approved): void {
            $pdo->prepare("UPDATE admissions SET portal_status = 'SIDH_VERIFIED', state_registration_number = ?, prn = ? WHERE id = ?")
                ->execute(['PORTALCHECK' . bin2hex(random_bytes(3)), 'PRNCHECK' . bin2hex(random_bytes(3)), $approved]);
        }, 'chk_admission_portal_verified_state', 'chk_admission_portal_verified_state rejects SIDH_VERIFIED without VERIFIED status and a PRN');
    }
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}

// --- SIDH sync confirmation ---
require_once __DIR__ . '/../bin/sidh-sync.php';
$candidate = $pdo->query(
    "SELECT a.id, a.institute_id, a.created_by, a.admission_undertaking, a.anti_ragging_undertaking, a.admission_source,
            e.id AS enrollment_id, s.email
       FROM admissions a
       JOIN enrollments e ON e.admission_id = a.id AND e.institute_id = a.institute_id
       JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id
      WHERE a.admission_status = 'APPROVED' AND a.portal_status = 'NOT_TRACKED' AND e.status = 'PROVISIONAL'
        AND a.prn IS NULL AND e.ended_at IS NULL AND s.email IS NOT NULL AND TRIM(s.email) <> ''
        AND (a.admission_source IS NULL OR (a.admission_undertaking = 1 AND a.anti_ragging_undertaking = 1))
      ORDER BY a.id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if (!is_array($candidate)) {
    $check(false, 'A provisional approved admission exists for the SIDH sync test', 'none found');
} else {
    $srn = 'SYNCSRN' . strtoupper(bin2hex(random_bytes(4)));
    $prn = 'SYNCPRN' . strtoupper(bin2hex(random_bytes(4)));
    $reference = 'SIDH-SYNC-TEST-' . bin2hex(random_bytes(3));
    $pdo->beginTransaction();
    $pdo->prepare(
        "UPDATE admissions SET portal_status = 'DET_UPLOADED', portal_reference = 'DET-SYNC-TEST', portal_updated_at = UTC_TIMESTAMP(),
                portal_updated_by = NULL, portal_return_stage = NULL, verification_status = 'PENDING', prn = NULL,
                state_registration_number = ?
          WHERE id = ?"
    )->execute([$srn, $candidate['id']]);
    $pdo->prepare("INSERT INTO admission_portal_history (institute_id, admission_id, event_type, portal_status, portal_reference, recorded_by) VALUES (?, ?, 'OBSERVED', 'DET_UPLOADED', 'DET-SYNC-TEST', NULL)")
        ->execute([$candidate['institute_id'], $candidate['id']]);
    $pdo->commit();

    $command = new SidhSyncCommand();
    $method = new ReflectionMethod(SidhSyncCommand::class, 'processAdmission');
    $method->setAccessible(true);
    $observation = ['srn' => $srn, 'portal_status' => 'SIDH_VERIFIED', 'portal_reference' => $reference, 'prn' => $prn];
    try {
        $result = $method->invoke($command, $observation, false);
        $check($result === 'updated', 'SIDH sync accepts a SIDH_VERIFIED observation', 'got ' . json_encode($result));
        $enrollment = $pdo->query("SELECT status, confirmed_at, confirmed_by FROM enrollments WHERE id = " . (int) $candidate['enrollment_id'])->fetch(PDO::FETCH_ASSOC);
        $check(($enrollment['status'] ?? '') === 'ACTIVE' && !empty($enrollment['confirmed_at']),
            'SIDH sync activates the provisional enrollment');
        $check(($enrollment['confirmed_by'] ?? null) !== null && (int) $enrollment['confirmed_by'] === (int) $candidate['created_by'],
            'SIDH sync records confirmed_by from the acting institute user', 'got ' . json_encode($enrollment['confirmed_by'] ?? null));

        // Simulate an admission whose fields are already up to date but whose enrollment is still provisional.
        $pdo->prepare("UPDATE enrollments SET status = 'PROVISIONAL', confirmed_at = NULL, confirmed_by = NULL WHERE id = ?")
            ->execute([$candidate['enrollment_id']]);
        $resultAgain = $method->invoke($command, $observation, false);
        $check($resultAgain === 'updated', 'SIDH sync confirms an unchanged verified admission with a provisional enrollment',
            'got ' . json_encode($resultAgain));
        $after = $pdo->query("SELECT status, confirmed_at, confirmed_by FROM enrollments WHERE id = " . (int) $candidate['enrollment_id'])->fetch(PDO::FETCH_ASSOC);
        $check(($after['status'] ?? '') === 'ACTIVE' && !empty($after['confirmed_at']) && !empty($after['confirmed_by']),
            'SIDH sync leaves the enrollment confirmed with actor and time', json_encode($after));
    } catch (Throwable $error) {
        $check(false, 'SIDH sync confirmation regression checks', $error->getMessage());
    }
}

echo "\nDB checks: {$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    foreach ($failures as $failure) fwrite(STDERR, "  - {$failure}\n");
    exit(1);
}
