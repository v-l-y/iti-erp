<?php
declare(strict_types=1);

final class ApiMiddleware
{
    public function prepareRequest(ApiRequest $request): void
    {
        $this->sendSecurityHeaders();
        $security = new ApiSecurity($request);
        $origin = $request->origin();
        if ($origin !== '' && $security->originIsAllowed()) {
            header('Access-Control-Allow-Origin: ' . rtrim(ApiConfig::get('APP_ORIGIN', ''), '/'));
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Step-Up-Token');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Vary: Origin');
        }

        if ($request->method === 'OPTIONS') {
            $security->requireOrigin();
            http_response_code(204);
            exit;
        }
    }

    private function sendSecurityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        if ($https) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public function requireSession(?array $session, string $path): array
    {
        if ($session === null) {
            ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        }

        if ((bool) ($session['must_change_password'] ?? false)
            && !in_array($path, ['/api/auth/csrf', '/api/auth/change-temporary-password', '/api/auth/logout'], true)) {
            ApiResponse::error('PASSWORD_CHANGE_REQUIRED', 'Change the temporary password before using the ERP.', 403);
        }

        return $session;
    }
}
