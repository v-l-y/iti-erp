<?php
declare(strict_types=1);

require_once __DIR__ . '/Request.php';
require_once __DIR__ . '/Router.php';
require_once __DIR__ . '/../Middleware/ApiMiddleware.php';
require_once __DIR__ . '/../Controllers/ModuleController.php';
require_once __DIR__ . '/../Controllers/AuthController.php';
require_once __DIR__ . '/../Controllers/StudentAuthController.php';
require_once __DIR__ . '/../Controllers/HealthController.php';

final class ApiKernel
{
    public function __construct(
        private readonly ApiRouter $router,
        private readonly ApiMiddleware $middleware,
    ) {
    }

    public function handle(): never
    {
        $request = ApiRequest::fromGlobals();
        $this->middleware->prepareRequest($request);
        $route = $this->router->match($request->path, $request->method);
        if ($route === null) {
            ApiResponse::error('NOT_FOUND', 'API endpoint not found.', 404);
        }
        if ($route['method_not_allowed'] ?? false) {
            header('Allow: ' . implode(', ', $route['methods']));
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }

        $session = $route['authenticated']
            ? (new AuthApi(Database::connection(), $request))->session()
            : null;
        if ($route['authenticated']) {
            $session = $this->middleware->requireSession($session, $request->path);
        }

        $request = $request->withSession($session);
        ($route['handler'])($request);

        ApiResponse::error('INTERNAL_ERROR', 'The request handler did not return a response.', 500);
    }
}
