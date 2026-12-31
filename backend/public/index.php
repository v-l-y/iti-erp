<?php
declare(strict_types=1);

header_remove('X-Powered-By'); // The PHP version is nobody else's business.

require_once __DIR__ . '/../src/Core/bootstrap.php';
ApiErrorHandler::register();

try {
    require_once __DIR__ . '/../src/app.php';
    require_once __DIR__ . '/../routes/api.php';
    $router = ApiRoutes::build();
    (new ApiKernel($router, new ApiMiddleware()))->handle();
} catch (Throwable $error) {
    ApiErrorHandler::respond($error);
}
