<?php
declare(strict_types=1);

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
