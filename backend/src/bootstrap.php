<?php
declare(strict_types=1);

function api_env(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}

function api_password_is_valid(mixed $password): bool
{
    if (!is_string($password) || strlen($password) > 1024) {
        return false;
    }

    $characterCount = preg_match_all('/./us', $password);
    return $characterCount !== false && $characterCount >= 12;
}

function api_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function api_error(string $code, string $message, int $status): never
{
    api_json(['error' => ['code' => $code, 'message' => $message]], $status);
}

function api_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = api_env('DB_HOST');
    $name = api_env('DB_NAME');
    $user = api_env('DB_USER');
    $password = api_env('DB_PASSWORD');
    if (!$host || !$name || $user === null || $password === null) {
        throw new RuntimeException('Database configuration is incomplete.');
    }

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name);
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function api_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        api_error('INVALID_JSON', 'Request body must be a JSON object.', 400);
    }
    return $data;
}

function api_origin_is_allowed(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = api_env('APP_ORIGIN');
    return $origin !== '' && $allowed !== null && hash_equals(rtrim($allowed, '/'), rtrim($origin, '/'));
}

function api_require_origin(): void
{
    if (!api_origin_is_allowed()) {
        api_error('ORIGIN_DENIED', 'Request origin is not allowed.', 403);
    }
}

function api_cookie_name(): string
{
    return api_env('APP_ENV', 'production') === 'production'
        ? '__Host-iti_session'
        : 'iti_session';
}

function api_set_session_cookie(string $token, int $expires): void
{
    $secure = api_env('APP_ENV', 'production') === 'production';
    setcookie(api_cookie_name(), $token, [
        'expires' => $expires,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function api_clear_session_cookie(): void
{
    api_set_session_cookie('', time() - 3600);
}

function api_client_ip(): ?string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
}

function api_ip_binary(): ?string
{
    $ip = api_client_ip();
    return $ip === null ? null : inet_pton($ip);
}

function api_csrf_token(string $sessionToken): string
{
    $secret = api_env('CSRF_SECRET');
    if ($secret === null || strlen($secret) < 32) {
        throw new RuntimeException('CSRF_SECRET must contain at least 32 characters.');
    }
    return hash_hmac('sha256', 'iti-erp-csrf:' . $sessionToken, $secret);
}

function api_audit(?int $actorId, ?int $targetId, ?int $instituteId, string $event, string $outcome): void
{
    $stmt = api_db()->prepare(
        'INSERT INTO auth_audit_logs (actor_user_id, target_user_id, institute_id, event_code, outcome, ip_address)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$actorId, $targetId, $instituteId, $event, $outcome, api_ip_binary()]);
}
