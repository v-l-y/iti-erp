<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/bootstrap.php';

$databaseName = ApiConfig::get('DB_NAME');
$expectedDatabase = getenv('TEST_DB_NAME');
if (ApiConfig::get('APP_ENV') !== 'testing'
    || getenv('TEST_DB_DISPOSABLE') !== '1'
    || !is_string($databaseName)
    || !is_string($expectedDatabase)
    || $databaseName !== $expectedDatabase
    || preg_match('/\Aiti_erp_test(?:_[a-z0-9]+)?\z/i', $databaseName) !== 1) {
    fwrite(STDERR, "Permission fixtures require APP_ENV=testing and the matching dedicated TEST_DB_NAME.\n");
    exit(2);
}

$action = $argv[1] ?? '';
$pdo = Database::connection();

try {
    if ($action === 'clear-login-attempts') {
        $identifier = strtolower(trim((string) ($argv[2] ?? '')));
        $hmacKey = ApiConfig::get('AUTH_HMAC_KEY');
        if ($identifier === '' || $hmacKey === null || strlen($hmacKey) < 32) {
            throw new InvalidArgumentException('A valid identifier and AUTH_HMAC_KEY are required.');
        }
        $hash = hash_hmac('sha256', $identifier, $hmacKey, true);
        $delete = $pdo->prepare('DELETE FROM auth_login_attempts WHERE normalized_identifier_hash = ?');
        $delete->execute([$hash]);
        echo json_encode(['deleted' => $delete->rowCount()], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'add-old-login-attempt') {
        $identifier = strtolower(trim((string) ($argv[2] ?? '')));
        $days = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $hmacKey = ApiConfig::get('AUTH_HMAC_KEY');
        if ($identifier === '' || $days === false || $hmacKey === null || strlen($hmacKey) < 32) {
            throw new InvalidArgumentException('A valid identifier, age in days and AUTH_HMAC_KEY are required.');
        }
        $insert = $pdo->prepare(
            "INSERT INTO auth_login_attempts (normalized_identifier_hash, attempted_at, outcome)
             VALUES (?, UTC_TIMESTAMP(6) - INTERVAL {$days} DAY, 'BAD_CREDENTIALS')"
        );
        $insert->execute([hash_hmac('sha256', $identifier, $hmacKey, true)]);
        echo json_encode(['added' => $insert->rowCount()], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'expire-session') {
        $token = (string) ($argv[2] ?? '');
        if (strlen($token) < 40 || strlen($token) > 128) {
            throw new InvalidArgumentException('A valid session token is required.');
        }
        $expire = $pdo->prepare(
            "UPDATE auth_sessions
             SET created_at = UTC_TIMESTAMP(6) - INTERVAL 2 HOUR,
                 last_seen_at = UTC_TIMESTAMP(6) - INTERVAL 90 MINUTE,
                 expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 HOUR,
                 absolute_expires_at = UTC_TIMESTAMP(6) - INTERVAL 30 MINUTE
             WHERE token_hash = UNHEX(?) AND revoked_at IS NULL"
        );
        $expire->execute([hash('sha256', $token)]);
        if ($expire->rowCount() !== 1) {
            throw new RuntimeException('Active session not found.');
        }
        echo json_encode(['expired' => true], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'expire-reset-token') {
        $token = (string) ($argv[2] ?? '');
        $purpose = (string) ($argv[3] ?? '');
        if (strlen($token) < 40 || strlen($token) > 128
            || !in_array($purpose, ['INVITATION', 'PASSWORD_RESET'], true)) {
            throw new InvalidArgumentException('A valid token and purpose are required.');
        }
        $expire = $pdo->prepare(
            "UPDATE password_reset_tokens
             SET created_at = UTC_TIMESTAMP(6) - INTERVAL 2 HOUR,
                 expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 HOUR
             WHERE token_hash = UNHEX(?) AND token_purpose = ?
               AND consumed_at IS NULL AND invalidated_at IS NULL"
        );
        $expire->execute([hash('sha256', $token), $purpose]);
        if ($expire->rowCount() !== 1) {
            throw new RuntimeException('Active token not found.');
        }
        echo json_encode(['expired' => true], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'revoke-staff-permission' || $action === 'restore-staff-permission') {
        $instituteId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $userId = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $permission = (string) ($argv[4] ?? '');
        $allowed = [
            'institute.view', 'admission.manage', 'admission.view', 'admission.portal', 'batch.manage',
            'fees.manage', 'fees.view', 'examination.manage', 'examination.view',
        ];
        if ($instituteId === false || $userId === false || !in_array($permission, $allowed, true)) {
            throw new InvalidArgumentException('A valid institute, Administrator, and permission are required.');
        }
        $membership = $pdo->prepare(
            "SELECT m.id FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.code = 'ADMINISTRATOR'
             WHERE m.user_id = ? AND m.institute_id = ? AND m.status = 'ACTIVE'"
        );
        $membership->execute([$userId, $instituteId]);
        $membershipId = $membership->fetchColumn();
        if (!$membershipId) {
            throw new RuntimeException('No active Administrator membership exists for the test account.');
        }
        $principal = $pdo->prepare(
            "SELECT m.user_id FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.code = 'PRINCIPAL'
             WHERE m.institute_id = ? AND m.status = 'ACTIVE' LIMIT 1"
        );
        $principal->execute([$instituteId]);
        $principalId = $principal->fetchColumn();
        if (!$principalId) {
            throw new RuntimeException('No active Principal is available for this institute.');
        }
        if ($action === 'revoke-staff-permission') {
            $revoke = $pdo->prepare(
                'UPDATE user_institute_permissions
                 SET revoked_at = UTC_TIMESTAMP(6), revoked_by = ?
                 WHERE membership_id = ? AND permission_code = ? AND revoked_at IS NULL'
            );
            $revoke->execute([(int) $principalId, (int) $membershipId, $permission]);
            if ($revoke->rowCount() < 1) {
                throw new RuntimeException("No active {$permission} grant was found for the test Administrator.");
            }
            echo json_encode(['revoked' => $revoke->rowCount()], JSON_THROW_ON_ERROR);
            exit(0);
        }
        $active = $pdo->prepare(
            'SELECT 1 FROM user_institute_permissions
             WHERE membership_id = ? AND permission_code = ? AND revoked_at IS NULL'
        );
        $active->execute([(int) $membershipId, $permission]);
        if ($active->fetchColumn()) {
            throw new RuntimeException("The test Administrator already has active {$permission}.");
        }
        $insert = $pdo->prepare(
            'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
        );
        $insert->execute([(int) $membershipId, $permission, (int) $principalId]);
        echo json_encode(['restored' => true], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'create-institute') {
        $misCode = 'POLICYTEST' . strtoupper(bin2hex(random_bytes(5)));
        $insert = $pdo->prepare(
            'INSERT INTO institutes (official_name, mis_code, address_line, village_city, district, pin_code)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $insert->execute(['Permission policy test institute', $misCode, 'Test address', 'Patna', 'Patna', '800001']);
        echo json_encode(['institute_id' => (int) $pdo->lastInsertId()], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'delete-institute') {
        $instituteId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($instituteId === false) {
            throw new InvalidArgumentException('A valid fixture institute ID is required.');
        }
        $pdo->beginTransaction();
        $check = $pdo->prepare('SELECT mis_code FROM institutes WHERE id = ? FOR UPDATE');
        $check->execute([$instituteId]);
        $misCode = $check->fetchColumn();
        if (!is_string($misCode) || !str_starts_with($misCode, 'POLICYTEST')) {
            throw new RuntimeException('Refusing to delete an institute not created by this fixture.');
        }
        $logs = $pdo->prepare('DELETE FROM auth_audit_logs WHERE institute_id = ?');
        $logs->execute([$instituteId]);
        $delete = $pdo->prepare('DELETE FROM institutes WHERE id = ?');
        $delete->execute([$instituteId]);
        $pdo->commit();
        echo json_encode(['deleted' => true], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'inject-admin-grants') {
        $instituteId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $adminUserId = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $granterUserId = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($instituteId === false || $adminUserId === false || $granterUserId === false) {
            throw new InvalidArgumentException('Valid institute, Administrator, and granter IDs are required.');
        }
        $membership = $pdo->prepare(
            "SELECT m.id FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.code = 'ADMINISTRATOR'
             WHERE m.institute_id = ? AND m.user_id = ? AND m.status = 'ACTIVE'"
        );
        $membership->execute([$instituteId, $adminUserId]);
        $membershipId = $membership->fetchColumn();
        if (!$membershipId) {
            throw new RuntimeException('No active Administrator membership exists for the test account.');
        }
        $permissions = [
            'masters.manage', 'users.manage', 'units.manage', 'batch.status', 'admission.review',
            'examination.correct', 'certificate.issue', 'fees.approve', 'fees.sensitive',
        ];
        $pdo->beginTransaction();
        $exists = $pdo->prepare(
            'SELECT 1 FROM user_institute_permissions WHERE membership_id = ? AND permission_code = ? AND revoked_at IS NULL'
        );
        $insert = $pdo->prepare(
            'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
        );
        $ids = [];
        foreach ($permissions as $permission) {
            $exists->execute([$membershipId, $permission]);
            if ($exists->fetchColumn()) {
                throw new RuntimeException("The test Administrator already has active {$permission}; use a fresh test database.");
            }
            $insert->execute([$membershipId, $permission, $granterUserId]);
            $ids[] = (int) $pdo->lastInsertId();
        }
        $pdo->commit();
        echo json_encode(['grant_ids' => $ids, 'membership_id' => (int) $membershipId], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'revoke-grants') {
        $ids = json_decode($argv[2] ?? '', true, 512, JSON_THROW_ON_ERROR);
        $revokerId = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_array($ids) || $ids === [] || $revokerId === false
            || array_filter($ids, static fn($id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException('Valid inserted permission IDs and revoker ID are required.');
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $revoke = $pdo->prepare(
            "UPDATE user_institute_permissions
             SET revoked_at = UTC_TIMESTAMP(6), revoked_by = ?
             WHERE id IN ({$marks}) AND revoked_at IS NULL"
        );
        $revoke->execute([$revokerId, ...$ids]);
        echo json_encode(['revoked' => $revoke->rowCount()], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'revoke-student-permission' || $action === 'restore-student-permission') {
        $userId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $instituteId = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $permission = $argv[4] ?? '';
        $allowed = [
            'student.profile.view', 'student.admission.view', 'student.fee_account.view',
            'student.exam_results.view', 'student.certificate.view', 'student.payment_history.view',
        ];
        if ($userId === false || $instituteId === false || !in_array($permission, $allowed, true)) {
            throw new InvalidArgumentException('A valid student, institute, and student permission are required.');
        }
        $membership = $pdo->prepare(
            "SELECT m.id FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.code = 'STUDENT'
             WHERE m.user_id = ? AND m.institute_id = ? AND m.status = 'ACTIVE'"
        );
        $membership->execute([$userId, $instituteId]);
        $membershipId = $membership->fetchColumn();
        if (!$membershipId) {
            throw new RuntimeException('No active Student membership exists for the test account.');
        }
        if ($action === 'revoke-student-permission') {
            $revoke = $pdo->prepare(
                'UPDATE user_institute_permissions
                 SET revoked_at = UTC_TIMESTAMP(6), revoked_by = ?
                 WHERE membership_id = ? AND permission_code = ? AND revoked_at IS NULL'
            );
            $revoke->execute([$userId, $membershipId, $permission]);
            if ($revoke->rowCount() !== 1) {
                throw new RuntimeException("Expected one active grant for {$permission}.");
            }
            echo json_encode(['revoked' => true], JSON_THROW_ON_ERROR);
            exit(0);
        }
        $granter = $pdo->prepare(
            "SELECT m.user_id FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.code = 'PRINCIPAL'
             WHERE m.institute_id = ? AND m.status = 'ACTIVE' LIMIT 1"
        );
        $granter->execute([$instituteId]);
        $granterId = $granter->fetchColumn();
        if (!$granterId) {
            throw new RuntimeException('No active Principal is available to restore the student grant.');
        }
        $insert = $pdo->prepare(
            'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
        );
        $insert->execute([$membershipId, $permission, $granterId]);
        echo json_encode(['restored' => true], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'issue-student-activation') {
        // Testing-only stand-in for the activation link that is emailed in production. The fixture
        // guard at the top of this file already requires APP_ENV=testing and a dedicated disposable
        // database. The token is single-use like the emailed one; the API never returns it.
        $userId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($userId === false) {
            throw new InvalidArgumentException('A valid invited student user ID is required.');
        }
        $pdo->beginTransaction();
        $eligible = $pdo->prepare(
            "SELECT u.id FROM users u
             JOIN students s ON s.user_id = u.id
             JOIN user_institute_roles m ON m.user_id = u.id AND m.status = 'ACTIVE'
             JOIN roles r ON r.id = m.role_id AND r.code = 'STUDENT'
             WHERE u.id = ? AND u.status = 'INVITED'
             FOR UPDATE"
        );
        $eligible->execute([$userId]);
        if (!$eligible->fetchColumn()) {
            throw new RuntimeException('Fixture can only issue an activation token for an INVITED linked student.');
        }
        $pdo->prepare(
            "UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6)
             WHERE user_id = ? AND token_purpose = 'INVITATION'
               AND consumed_at IS NULL AND invalidated_at IS NULL"
        )->execute([$userId]);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo->prepare(
            "INSERT INTO password_reset_tokens (user_id, token_purpose, token_hash, created_at, expires_at)
             VALUES (?, 'INVITATION', UNHEX(?), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
        )->execute([$userId, hash('sha256', $token)]);
        $pdo->commit();
        echo json_encode(['token' => $token, 'user_id' => $userId], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'share-student-mobile' || $action === 'restore-student-mobile') {
        // uq_student_mobile refuses a shared number, so the sign-in safeguard behind it can only be exercised
        // with the key lifted for a moment in the disposable database.
        $studentId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $mobile = (string) ($argv[3] ?? '');
        if ($studentId === false || preg_match('/\A[6-9][0-9]{9}\z/', $mobile) !== 1) {
            throw new InvalidArgumentException('A valid student ID and mobile number are required.');
        }
        if ($action === 'share-student-mobile') $pdo->exec('ALTER TABLE students DROP INDEX uq_student_mobile');
        $pdo->prepare('UPDATE students SET mobile_number = ? WHERE id = ?')->execute([$mobile, $studentId]);
        if ($action === 'restore-student-mobile') $pdo->exec('ALTER TABLE students ADD UNIQUE KEY uq_student_mobile (mobile_number)');
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'hold-fee-account') {
        // Keeps the account row locked for a moment, so that a payment and a waiver decision queue behind it.
        $pdo->beginTransaction();
        $pdo->prepare('SELECT id FROM student_fee_accounts WHERE id = ? FOR UPDATE')->execute([(int) ($argv[2] ?? 0)]);
        echo "locked\n";
        usleep(1_700_000);
        $pdo->rollBack();
        exit(0);
    }

    if ($action === 'student-activation-state') {
        $userId = (int) ($argv[2] ?? 0);
        $state = [];
        foreach ([
            'live_tokens' => "SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = ? AND token_purpose = 'INVITATION'
                AND consumed_at IS NULL AND invalidated_at IS NULL AND expires_at > UTC_TIMESTAMP(6)",
            'pending_emails' => "SELECT COUNT(*) FROM email_outbox WHERE user_id = ? AND kind = 'STUDENT_ACTIVATION' AND status = 'PENDING' AND token IS NOT NULL",
            'active_memberships' => "SELECT COUNT(*) FROM user_institute_roles WHERE user_id = ? AND status = 'ACTIVE'",
            'active_permissions' => "SELECT COUNT(*) FROM user_institute_permissions p JOIN user_institute_roles m ON m.id = p.membership_id
                WHERE m.user_id = ? AND m.status = 'ACTIVE' AND p.revoked_at IS NULL",
        ] as $name => $sql) {
            $query = $pdo->prepare($sql);
            $query->execute([$userId]);
            $state[$name] = (int) $query->fetchColumn();
        }
        echo json_encode($state, JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'count-reset-emails') {
        $count = $pdo->prepare("SELECT COUNT(*) FROM email_outbox WHERE user_id = ? AND kind = 'PASSWORD_RESET'");
        $count->execute([(int) ($argv[2] ?? 0)]);
        echo json_encode(['count' => (int) $count->fetchColumn()], JSON_THROW_ON_ERROR);
        exit(0);
    }

    // A trainee as saved before the SIDH fields became required (25 December 2026): email, Aadhaar answer and PwD category blank.
    if ($action === 'forget-sidh-details') {
        $blank = $pdo->prepare('UPDATE students SET email = NULL, aadhaar_not_available = NULL, has_disability = 1, pwd_category = NULL, highest_qualification = NULL WHERE id = ?');
        $blank->execute([(int) ($argv[2] ?? 0)]);
        echo json_encode(['updated' => $blank->rowCount()], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'create-temporary-password-user') {
        $email = strtolower(trim((string) ($argv[2] ?? '')));
        $password = (string) ($argv[3] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !PasswordPolicy::isValid($password)) {
            throw new InvalidArgumentException('A valid email and a policy-compliant temporary password are required.');
        }
        $insert = $pdo->prepare(
            "INSERT INTO users (email, username, password_hash, status, email_verified_at, must_change_password, password_changed_at)
             VALUES (?, ?, ?, 'ACTIVE', UTC_TIMESTAMP(6), 1, UTC_TIMESTAMP(6))"
        );
        $insert->execute([$email, 'tmp' . bin2hex(random_bytes(5)), password_hash($password, PASSWORD_ARGON2ID)]);
        echo json_encode(['id' => (int) $pdo->lastInsertId()], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'create-readmission-enrollment') {
        $enrollmentId = (int) ($argv[2] ?? 0);
        $instituteId = (int) ($argv[3] ?? 0);
        $source = $pdo->prepare(
            "SELECT e.id, a.student_id, a.batch_id, a.admitted_on, a.trainee_type, a.is_dual_mode, a.created_by
             FROM enrollments e JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
             WHERE e.id = ? AND e.institute_id = ? AND e.status = 'COMPLETED'"
        );
        $source->execute([$enrollmentId, $instituteId]);
        $row = $source->fetch();
        if (!$row) {
            throw new InvalidArgumentException('A completed enrollment of this institute is required.');
        }
        $pdo->beginTransaction();
        $number = 'REOPEN-CHECK-' . bin2hex(random_bytes(5));
        $pdo->prepare(
            "INSERT INTO admissions (institute_id, student_id, batch_id, application_number, admitted_on, trainee_type, is_dual_mode,
                admission_status, decision_on, decision_note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'APPROVED', UTC_DATE(), 'Synthetic enrollment for reopen-conflict regression', ?)"
        )->execute([$instituteId, $row['student_id'], $row['batch_id'], $number, $row['admitted_on'], $row['trainee_type'], $row['is_dual_mode'], $row['created_by']]);
        $admissionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, created_by)
             VALUES (?, ?, ?, 'PROVISIONAL', UTC_TIMESTAMP(), ?)"
        )->execute([$instituteId, $admissionId, $row['student_id'], $row['created_by']]);
        $newEnrollmentId = (int) $pdo->lastInsertId();
        $pdo->commit();
        echo json_encode(['enrollment_id' => $newEnrollmentId, 'admission_id' => $admissionId, 'application_number' => $number], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'delete-readmission-enrollment') {
        $enrollmentId = (int) ($argv[2] ?? 0);
        $instituteId = (int) ($argv[3] ?? 0);
        $source = $pdo->prepare(
            'SELECT e.admission_id, a.application_number FROM enrollments e
             JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
             WHERE e.id = ? AND e.institute_id = ?'
        );
        $source->execute([$enrollmentId, $instituteId]);
        $row = $source->fetch();
        if (!$row || !str_starts_with((string) $row['application_number'], 'REOPEN-CHECK-')) {
            throw new InvalidArgumentException('Only a synthetic reopen-conflict enrollment can be removed.');
        }
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM enrollments WHERE id = ? AND institute_id = ?')->execute([$enrollmentId, $instituteId]);
        $pdo->prepare("DELETE FROM admissions WHERE id = ? AND institute_id = ? AND application_number LIKE 'REOPEN-CHECK-%'")->execute([(int) $row['admission_id'], $instituteId]);
        $pdo->commit();
        echo json_encode(['deleted' => true], JSON_THROW_ON_ERROR);
        exit(0);
    }

    throw new InvalidArgumentException('Unknown permission fixture action.');
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
