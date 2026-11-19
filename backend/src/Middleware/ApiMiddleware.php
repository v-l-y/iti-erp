<?php
declare(strict_types=1);

final class ApiMiddleware
{
    public function prepareRequest(ApiRequest $request): void
    {
        $security = new ApiSecurity($request);
        $origin = $request->origin();
        if ($origin !== '' && $security->originIsAllowed()) {
            header('Access-Control-Allow-Origin: ' . rtrim(ApiConfig::get('APP_ORIGIN', ''), '/'));
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Vary: Origin');
        }

        if ($request->method === 'OPTIONS') {
            $security->requireOrigin();
            http_response_code(204);
            exit;
        }
    }

    public function requireSession(?array $session): array
    {
        if ($session === null) {
            ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        }

        return $session;
    }
}
