<?php
declare(strict_types=1);

final class AuthController
{
    public function handle(ApiRequest $request): void
    {
        $security = new ApiSecurity($request);
        $auth = new AuthApi(Database::connection(), $request);
        if ($request->method === 'POST' && $request->path === '/api/auth/login') {
            $auth->login();
        }
        if ($request->method === 'POST' && $request->path === '/api/auth/activate') {
            (new AccountLifecycleApi(Database::connection(), $request))->activateInvitation();
        }
        if ($request->method === 'POST' && $request->path === '/api/auth/forgot-password') {
            (new AccountLifecycleApi(Database::connection(), $request))->forgotPassword();
        }
        if ($request->method === 'POST' && $request->path === '/api/auth/password-reset') {
            (new AccountLifecycleApi(Database::connection(), $request))->resetPassword();
        }
        $session = $request->session;
        if ($request->method === 'GET' && $request->path === '/api/auth/csrf') {
            if ($session === null) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            // Chrome omits Origin on same-origin GET requests.
            if ($request->origin() !== '' || $request->header('Sec-Fetch-Site') !== 'same-origin') {
                $security->requireOrigin();
            }
            ApiResponse::json(['csrf_token' => $security->csrfToken($session['session_token'])]);
        }
        if ($request->method === 'GET' && $request->path === '/api/me') {
            if ($session === null) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            $auth->me($session);
        }
        if ($request->method === 'POST' && $request->path === '/api/auth/logout') {
            if ($session === null) {
                $security->clearSessionCookie();
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            $auth->logout($session);
        }
        if ($request->method === 'POST' && $request->path === '/api/auth/change-temporary-password') {
            if ($session === null) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            (new AccountLifecycleApi(Database::connection(), $request))->changeTemporaryPassword($session);
        }
        if ($request->method === 'POST' && $request->path === '/api/auth/step-up') {
            if ($session === null) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            $auth->stepUp($session);
        }

        ApiResponse::error('NOT_FOUND', 'API endpoint not found.', 404);
    }
}
