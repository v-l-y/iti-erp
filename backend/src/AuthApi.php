<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/SetupApi.php';
require_once __DIR__ . '/CoreApi.php';
require_once __DIR__ . '/AccessApi.php';
require_once __DIR__ . '/AcademicAdmissionApi.php';
require_once __DIR__ . '/ExaminationApi.php';
require_once __DIR__ . '/FeeApi.php';
require_once __DIR__ . '/FeeApiExtras.php';
require_once __DIR__ . '/FeeReadApi.php';
require_once __DIR__ . '/AuthRecoveryApi.php';

function api_session(): ?array
{
    $token = $_COOKIE[api_cookie_name()] ?? '';
    if (!is_string($token) || strlen($token) < 40) {
        return null;
    }

    $pdo = api_db();
    $stmt = $pdo->prepare(
        'SELECT s.id AS session_id, s.user_id, s.auth_version AS session_auth_version,
                s.expires_at, s.absolute_expires_at, u.email, u.display_name, u.status,
                u.email_verified_at, u.auth_version
         FROM auth_sessions s
         JOIN users u ON u.id = s.user_id
         WHERE s.token_hash = UNHEX(?) AND s.revoked_at IS NULL
         LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch();

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    if (!$row || $row['status'] !== 'ACTIVE' || $row['email_verified_at'] === null
        || (int) $row['session_auth_version'] !== (int) $row['auth_version']
        || new DateTimeImmutable($row['expires_at'], new DateTimeZone('UTC')) <= $now
        || new DateTimeImmutable($row['absolute_expires_at'], new DateTimeZone('UTC')) <= $now) {
        if ($row) {
            $revoke = $pdo->prepare(
                "UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(6), revoke_reason = 'EXPIRED_OR_STALE'
                 WHERE id = ? AND revoked_at IS NULL"
            );
            $revoke->execute([$row['session_id']]);
        }
        api_clear_session_cookie();
        return null;
    }

    $absoluteExpiry = new DateTimeImmutable($row['absolute_expires_at'], new DateTimeZone('UTC'));
    $idleExpiry = $now->modify('+30 minutes');
    $nextExpiry = $idleExpiry < $absoluteExpiry ? $idleExpiry : $absoluteExpiry;
    $touch = $pdo->prepare(
        'UPDATE auth_sessions SET last_seen_at = UTC_TIMESTAMP(6), expires_at = ?
         WHERE id = ? AND revoked_at IS NULL'
    );
    $touch->execute([$nextExpiry->format('Y-m-d H:i:s.u'), $row['session_id']]);
    $row['session_token'] = $token;
    return $row;
}

function api_login(): never
{
    api_require_origin();
    $body = api_body();
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    $password = $body['password'] ?? null;
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191
        || !is_string($password) || $password === '' || strlen($password) > 1024) {
        api_error('INVALID_CREDENTIALS', 'Email or password is incorrect.', 401);
    }

    $hmacKey = api_env('AUTH_HMAC_KEY');
    if ($hmacKey === null || strlen($hmacKey) < 32) {
        throw new RuntimeException('AUTH_HMAC_KEY must contain at least 32 characters.');
    }

    $pdo = api_db();
    $identifierHash = hash_hmac('sha256', $email, $hmacKey, true);
    $ip = api_ip_binary();
    $limiter = $pdo->prepare(
        'SELECT COUNT(*) FROM auth_login_attempts
         WHERE attempted_at >= UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE
           AND (normalized_identifier_hash = ? OR (? IS NOT NULL AND ip_address = ?))
           AND outcome IN (\'BAD_CREDENTIALS\', \'ACCOUNT_BLOCKED\', \'RATE_LIMITED\')'
    );
    $limiter->execute([$identifierHash, $ip, $ip]);
    if ((int) $limiter->fetchColumn() >= 5) {
        $record = $pdo->prepare(
            "INSERT INTO auth_login_attempts (normalized_identifier_hash, attempted_at, outcome, ip_address, user_agent_summary)
             VALUES (?, UTC_TIMESTAMP(6), 'RATE_LIMITED', ?, ?)"
        );
        $record->execute([$identifierHash, $ip, substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
        api_error('LOGIN_RATE_LIMITED', 'Too many login attempts. Try again later.', 429);
    }

    $find = $pdo->prepare('SELECT id, email, password_hash, display_name, status, email_verified_at, auth_version FROM users WHERE email = ? LIMIT 1');
    $find->execute([$email]);
    $user = $find->fetch();
    $validPassword = $user && is_string($user['password_hash'])
        ? password_verify($password, $user['password_hash'])
        : password_verify($password, password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID));

    if (!$user || !$validPassword || $user['status'] !== 'ACTIVE' || $user['email_verified_at'] === null) {
        $outcome = $user && $user['status'] !== 'ACTIVE' ? 'ACCOUNT_BLOCKED' : 'BAD_CREDENTIALS';
        $record = $pdo->prepare(
            'INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, attempted_at, outcome, ip_address, user_agent_summary)
             VALUES (?, ?, UTC_TIMESTAMP(6), ?, ?, ?)'
        );
        $record->execute([$identifierHash, $user['id'] ?? null, $outcome, $ip, substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
        api_audit(null, isset($user['id']) ? (int) $user['id'] : null, null, 'LOGIN', 'DENIED');
        api_error('INVALID_CREDENTIALS', 'Email or password is incorrect.', 401);
    }

    if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
        $rehash = $pdo->prepare('UPDATE users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP(6) WHERE id = ?');
        $rehash->execute([password_hash($password, PASSWORD_ARGON2ID), $user['id']]);
    }

    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $idleExpiry = $now->modify('+30 minutes');
    $absoluteExpiry = $now->modify('+12 hours');
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare(
            'INSERT INTO auth_sessions (user_id, token_hash, auth_version, created_at, last_seen_at, expires_at, absolute_expires_at, user_agent_summary, ip_address)
             VALUES (?, UNHEX(?), ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?, ?, ?, ?)'
        );
        $insert->execute([
            $user['id'], hash('sha256', $token), $user['auth_version'],
            $idleExpiry->format('Y-m-d H:i:s.u'), $absoluteExpiry->format('Y-m-d H:i:s.u'),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $ip,
        ]);
        $success = $pdo->prepare(
            "INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, attempted_at, outcome, ip_address, user_agent_summary)
             VALUES (?, ?, UTC_TIMESTAMP(6), 'SUCCESS', ?, ?)"
        );
        $success->execute([$identifierHash, $user['id'], $ip, substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
        $pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$user['id']]);
        api_audit((int) $user['id'], (int) $user['id'], null, 'LOGIN', 'SUCCESS');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    api_set_session_cookie($token, $absoluteExpiry->getTimestamp());
    api_json(['user' => ['id' => (int) $user['id'], 'email' => $user['email'], 'display_name' => $user['display_name']]]);
}

function api_me(array $session): never
{
    $pdo = api_db();
    $membershipsQuery = $pdo->prepare(
        "SELECT i.id, i.official_name, i.mis_code, r.code AS role
         FROM user_institute_roles m
         JOIN institutes i ON i.id = m.institute_id AND i.status = 'ACTIVE'
         JOIN roles r ON r.id = m.role_id AND r.status = 'ACTIVE'
         WHERE m.user_id = ? AND m.status = 'ACTIVE'
         ORDER BY i.official_name, i.id"
    );
    $membershipsQuery->execute([$session['user_id']]);
    $memberships = $membershipsQuery->fetchAll();
    $selectedId = isset($_GET['institute_id']) && ctype_digit((string) $_GET['institute_id'])
        ? (int) $_GET['institute_id'] : null;
    if ($selectedId === null && count($memberships) === 1) {
        $selectedId = (int) $memberships[0]['id'];
    }

    $activeInstitute = null;
    $role = null;
    $permissions = [];
    if ($selectedId !== null) {
        foreach ($memberships as $membership) {
            if ((int) $membership['id'] === $selectedId) {
                $activeInstitute = [
                    'id' => (int) $membership['id'],
                    'official_name' => $membership['official_name'],
                    'mis_code' => $membership['mis_code'],
                ];
                $role = $membership['role'];
                break;
            }
        }
        if ($activeInstitute === null) {
            api_audit((int) $session['user_id'], (int) $session['user_id'], $selectedId, 'INSTITUTE_ACCESS', 'DENIED');
            api_error('INSTITUTE_ACCESS_DENIED', 'You do not have access to this institute.', 403);
        }
        $query = $pdo->prepare(
            'SELECT p.permission_code
             FROM role_permissions p
             JOIN roles r ON r.id = p.role_id AND r.status = \'ACTIVE\'
             WHERE r.code = ? ORDER BY p.permission_code'
        );
        $query->execute([$role]);
        $permissions = array_column($query->fetchAll(), 'permission_code');
    }

    api_json([
        'user' => [
            'id' => (int) $session['user_id'],
            'email' => $session['email'],
            'display_name' => $session['display_name'],
        ],
        'institutes' => array_map(static fn(array $item): array => [
            'id' => (int) $item['id'],
            'official_name' => $item['official_name'],
            'mis_code' => $item['mis_code'],
            'role' => $item['role'],
        ], $memberships),
        'active_institute' => $activeInstitute,
        'role' => $role,
        'permissions' => $permissions,
    ]);
}

function api_logout(array $session): never
{
    api_require_origin();
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = api_csrf_token($session['session_token']);
    if (!is_string($provided) || !hash_equals($expected, $provided)) {
        api_error('CSRF_FAILED', 'Request verification failed.', 403);
    }

    $stmt = api_db()->prepare(
        "UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(6), revoke_reason = 'LOGOUT'
         WHERE id = ? AND revoked_at IS NULL"
    );
    $stmt->execute([$session['session_id']]);
    api_audit((int) $session['user_id'], (int) $session['user_id'], null, 'LOGOUT', 'SUCCESS');
    api_clear_session_cookie();
    api_json(['ok' => true]);
}

function api_dispatch(): never
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && api_origin_is_allowed()) {
        header('Access-Control-Allow-Origin: ' . rtrim(api_env('APP_ORIGIN', ''), '/'));
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Vary: Origin');
    }

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'OPTIONS') {
        api_require_origin();
        http_response_code(204);
        exit;
    }

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($method === 'GET' && $path === '/api/health') {
        api_json(['status' => 'ok']);
    }
    if ($method === 'POST' && $path === '/api/auth/login') {
        api_login();
    }

    $session = api_session();
    if ($method === 'GET' && $path === '/api/auth/csrf') {
        if (!$session) {
            api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        }
        api_require_origin();
        api_json(['csrf_token' => api_csrf_token($session['session_token'])]);
    }
    if ($method === 'GET' && $path === '/api/me') {
        if (!$session) {
            api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        }
        api_me($session);
    }
    if ($method === 'POST' && $path === '/api/auth/logout') {
        if (!$session) {
            api_clear_session_cookie();
            api_error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        }
        api_logout($session);
    }

    if (api_setup_routes($method, $path, $session)
        || api_access_routes($method, $path, $session)
        || api_core_routes($method, $path, $session)
        || api_academic_admission_routes($method, $path, $session)
        || api_exam_routes($method, $path, $session)
        || api_fee_routes($method, $path, $session)
        || api_fee_extra_routes($method, $path, $session)
        || api_fee_read_routes($method, $path, $session)
        || api_recovery_routes($method, $path)) {
        exit;
    }

    api_error('NOT_FOUND', 'API endpoint not found.', 404);
}
