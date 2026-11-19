<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function api_csrf_guard(array $session): void
{
    api_require_origin();
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = api_csrf_token($session['session_token']);
    if (!is_string($provided) || !hash_equals($expected, $provided)) {
        api_error('CSRF_FAILED', 'Request verification failed.', 403);
    }
}

function api_activate_invitation(): never
{
    api_require_origin();
    $body = api_body();
    $token = $body['token'] ?? '';
    $password = $body['password'] ?? '';
    if (!is_string($token) || strlen($token) < 40 || strlen($token) > 128) {
        api_error('INVALID_INVITATION', 'Invitation is invalid or expired.', 400);
    }

    if (!api_password_is_valid($password)) {
        api_error('PASSWORD_POLICY_FAILED', 'Password must contain at least 12 characters.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare(
            "SELECT t.id AS token_id, t.user_id, u.status
             FROM password_reset_tokens t
             JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = UNHEX(?) AND t.token_purpose = 'INVITATION'
               AND t.consumed_at IS NULL AND t.invalidated_at IS NULL
               AND t.expires_at > UTC_TIMESTAMP(6)
             FOR UPDATE"
        );
        $query->execute([hash('sha256', $token)]);
        $invite = $query->fetch();
        if (!$invite || $invite['status'] !== 'INVITED') {
            $pdo->rollBack();
            api_error('INVALID_INVITATION', 'Invitation is invalid or expired.', 400);
        }

        $update = $pdo->prepare(
            "UPDATE users SET password_hash = ?, status = 'ACTIVE',
                    email_verified_at = UTC_TIMESTAMP(6), password_changed_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND status = 'INVITED'"
        );
        $update->execute([password_hash($password, PASSWORD_ARGON2ID), $invite['user_id']]);
        $consume = $pdo->prepare(
            'UPDATE password_reset_tokens SET consumed_at = UTC_TIMESTAMP(6) WHERE id = ? AND consumed_at IS NULL'
        );
        $consume->execute([$invite['token_id']]);
        api_audit(null, (int) $invite['user_id'], null, 'INVITATION_ACTIVATED', 'SUCCESS');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    api_json(['ok' => true]);
}

function api_create_initial_institute(array $session): never
{
    api_csrf_guard($session);
    $body = api_body();
    $name = trim((string) ($body['official_name'] ?? ''));
    $misCode = strtoupper(trim((string) ($body['mis_code'] ?? '')));
    $address = trim((string) ($body['address_line'] ?? ''));
    $village = trim((string) ($body['village_city'] ?? ''));
    $block = isset($body['block_locality']) ? trim((string) $body['block_locality']) : null;
    $district = trim((string) ($body['district'] ?? ''));
    $pin = trim((string) ($body['pin_code'] ?? ''));
    $phone = isset($body['contact_number']) ? trim((string) $body['contact_number']) : null;
    $email = isset($body['email']) ? strtolower(trim((string) $body['email'])) : null;

    if ($name === '' || strlen($name) > 200 || $misCode === '' || strlen($misCode) > 30
        || $address === '' || strlen($address) > 255 || $village === '' || strlen($village) > 150
        || ($block !== null && strlen($block) > 150) || $district === '' || strlen($district) > 100
        || !preg_match('/^[0-9]{6}$/', $pin)
        || ($phone !== null && ($phone === '' || strlen($phone) > 15))
        || ($email !== null && ($email === '' || strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL)))) {
        api_error('VALIDATION_FAILED', 'Institute details do not match the required schema.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $userQuery = $pdo->prepare(
            'SELECT id, first_institute_setup_authorized_at, first_institute_setup_consumed_at
             FROM users WHERE id = ? AND status = \'ACTIVE\' AND email_verified_at IS NOT NULL FOR UPDATE'
        );
        $userQuery->execute([$session['user_id']]);
        $user = $userQuery->fetch();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $authorizedAt = $user && $user['first_institute_setup_authorized_at']
            ? new DateTimeImmutable($user['first_institute_setup_authorized_at'], new DateTimeZone('UTC')) : null;
        if (!$user || !$authorizedAt || $authorizedAt > $now
            || $authorizedAt < $now->modify('-24 hours')
            || $user['first_institute_setup_consumed_at'] !== null) {
            $pdo->rollBack();
            api_error('BOOTSTRAP_NOT_AUTHORIZED', 'First-institute setup is not available for this account.', 403);
        }

        $principal = $pdo->prepare(
            "SELECT 1 FROM user_institute_roles m JOIN roles r ON r.id = m.role_id
             WHERE m.user_id = ? AND m.status = 'ACTIVE' AND r.code = 'PRINCIPAL' LIMIT 1"
        );
        $principal->execute([$user['id']]);
        if ($principal->fetchColumn()) {
            $pdo->rollBack();
            api_error('BOOTSTRAP_ALREADY_USED', 'This account already has Principal access.', 409);
        }

        $roleQuery = $pdo->prepare("SELECT id FROM roles WHERE code = 'PRINCIPAL' AND status = 'ACTIVE' LIMIT 1");
        $roleQuery->execute();
        $roleId = $roleQuery->fetchColumn();
        if (!$roleId) {
            throw new RuntimeException('The PRINCIPAL role must be provisioned before institute setup.');
        }

        $insertInstitute = $pdo->prepare(
            'INSERT INTO institutes (official_name, mis_code, address_line, village_city, block_locality, district, pin_code, contact_number, email)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertInstitute->execute([
            $name, $misCode, $address, $village, $block === '' ? null : $block,
            $district, $pin, $phone === '' ? null : $phone, $email === '' ? null : $email,
        ]);
        $instituteId = (int) $pdo->lastInsertId();

        $membership = $pdo->prepare(
            "INSERT INTO user_institute_roles (user_id, institute_id, role_id, status, granted_by, granted_at)
             VALUES (?, ?, ?, 'ACTIVE', ?, UTC_TIMESTAMP(6))"
        );
        $membership->execute([$user['id'], $instituteId, $roleId, $user['id']]);

        $consume = $pdo->prepare(
            'UPDATE users SET first_institute_setup_consumed_at = UTC_TIMESTAMP(6)
             WHERE id = ? AND first_institute_setup_consumed_at IS NULL'
        );
        $consume->execute([$user['id']]);
        if ($consume->rowCount() !== 1) {
            throw new RuntimeException('First-institute authorization was consumed concurrently.');
        }

        api_audit((int) $user['id'], (int) $user['id'], $instituteId, 'FIRST_INSTITUTE_CREATED', 'SUCCESS');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error instanceof PDOException && str_contains($error->getMessage(), 'uq_institute_mis_code')) {
            api_error('MIS_CODE_EXISTS', 'An institute with this MIS code already exists.', 409);
        }
        throw $error;
    }

    api_json(['institute' => ['id' => $instituteId, 'official_name' => $name, 'mis_code' => $misCode]], 201);
}

function api_setup_routes(string $method, string $path, ?array $session): bool
{
    if ($method === 'POST' && $path === '/api/auth/activate') {
        api_activate_invitation();
    }
    if ($method === 'POST' && $path === '/api/institutes/initial') {
        if (!$session) {
            api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        }
        api_create_initial_institute($session);
    }
    return false;
}
