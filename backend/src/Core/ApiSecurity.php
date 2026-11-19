<?php
declare(strict_types=1);

final class ApiSecurity
{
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

    public function cookieName(): string
    {
        return ApiConfig::get('APP_ENV', 'production') === 'production' ? '__Host-iti_session' : 'iti_session';
    }

    public function setSessionCookie(string $token, int $expires): void
    {
        setcookie($this->cookieName(), $token, [
            'expires' => $expires,
            'path' => '/',
            'secure' => ApiConfig::get('APP_ENV', 'production') === 'production',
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
}
