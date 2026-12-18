<?php
declare(strict_types=1);

final class ApiSecurity
{
    private const STEP_UP_TTL_SECONDS = 600;

    public function __construct(private readonly ApiRequest $request)
    {
    }

    public function originIsAllowed(): bool
    {
        $origin = $this->request->origin();
        $allowed = ApiConfig::get('APP_ORIGIN');
        return $origin !== '' && $allowed !== null && hash_equals(rtrim($allowed, '/'), rtrim($origin, '/'));
    }

    public function requireOrigin(): void
    {
        if (!$this->originIsAllowed()) {
            ApiResponse::error('ORIGIN_DENIED', 'Request origin is not allowed.', 403);
        }
    }

    /**
     * Only explicit local development/testing environments may use a non-Secure cookie.
     * Every other value, including a misspelt production name, keeps the Secure __Host- cookie.
     */
    private static function isInsecureEnvironment(): bool
    {
        $env = strtolower(trim((string) ApiConfig::get('APP_ENV', 'production')));
        return $env === 'development' || $env === 'testing';
    }

    public function cookieName(): string
    {
        return self::isInsecureEnvironment() ? 'iti_session' : '__Host-iti_session';
    }

    public function setSessionCookie(string $token, int $expires): void
    {
        setcookie($this->cookieName(), $token, [
            'expires' => $expires,
            'path' => '/',
            'secure' => !self::isInsecureEnvironment(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public function clearSessionCookie(): void
    {
        $this->setSessionCookie('', time() - 3600);
    }

    public function clientIp(): ?string
    {
        return $this->request->clientAddress();
    }

    public function ipBinary(): ?string
    {
        $ip = $this->clientIp();
        return $ip === null ? null : inet_pton($ip);
    }

    public function csrfToken(string $sessionToken): string
    {
        $secret = ApiConfig::get('CSRF_SECRET');
        if ($secret === null || strlen($secret) < 32) {
            throw new RuntimeException('CSRF_SECRET must contain at least 32 characters.');
        }
        return hash_hmac('sha256', 'iti-erp-csrf:' . $sessionToken, $secret);
    }

    public function csrfGuard(array $session): void
    {
        $this->requireOrigin();
        $provided = $this->request->header('X-CSRF-Token', '');
        $expected = $this->csrfToken($session['session_token']);
        if (!is_string($provided) || !hash_equals($expected, $provided)) {
            ApiResponse::error('CSRF_FAILED', 'Request verification failed.', 403);
        }
    }

    /** A short-lived token that proves the user re-entered their password for this session. */
    public function issueStepUpToken(array $session): string
    {
        $payload = json_encode([
            'sid' => (string) ($session['session_id'] ?? ''),
            'uid' => (int) ($session['user_id'] ?? 0),
            'exp' => time() + self::STEP_UP_TTL_SECONDS,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', 'iti-erp-step-up:' . $encoded, $this->stepUpKey(), true);
        return $encoded . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /** Sensitive actions need a recent password confirmation, sent as X-Step-Up-Token. */
    public function requireStepUp(array $session): void
    {
        $provided = $this->request->header('X-Step-Up-Token', '');
        if (is_string($provided) && $provided !== '' && $this->stepUpTokenIsValid($provided, $session)) {
            return;
        }
        ApiResponse::error('STEP_UP_REQUIRED', 'Confirm your password to continue.', 403);
    }

    private function stepUpKey(): string
    {
        $secret = ApiConfig::get('CSRF_SECRET');
        if ($secret === null || strlen($secret) < 32) {
            throw new RuntimeException('CSRF_SECRET must contain at least 32 characters.');
        }
        return hash_hmac('sha256', 'iti-erp-step-up-key', $secret, true);
    }

    private function stepUpTokenIsValid(string $token, array $session): bool
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return false;
        }
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', 'iti-erp-step-up:' . $parts[0], $this->stepUpKey(), true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $parts[1])) {
            return false;
        }
        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $payload = is_string($decoded) ? json_decode($decoded, true) : null;
        if (!is_array($payload)) {
            return false;
        }
        return ($payload['sid'] ?? null) === (string) ($session['session_id'] ?? '')
            && (int) ($payload['uid'] ?? 0) === (int) ($session['user_id'] ?? 0)
            && (int) ($payload['exp'] ?? 0) > time();
    }
}
