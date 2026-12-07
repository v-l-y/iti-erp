<?php
declare(strict_types=1);

final class StudentAuthController
{
    public function handle(ApiRequest $request): void
    {
        $studentAuth = new StudentAuthApi(Database::connection(), $request);

        if ($request->method === 'POST' && $request->path === '/api/student/login') {
            $studentAuth->login();
        }

        if ($request->method === 'GET' && $request->path === '/api/student/profile') {
            $session = $request->session;
            if ($session === null) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            $studentAuth->getStudentProfile($session);
        }

        ApiResponse::error('NOT_FOUND', 'API endpoint not found.', 404);
    }
}
