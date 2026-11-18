<?php

declare(strict_types=1);

use ItiErp\Http\Router;

require dirname(__DIR__) . '/vendor/autoload.php';
$router = new Router();
$called = false;
$router->get('/api/health', static function () use (&$called): void { $called = true; });
ob_start();
$router->dispatch('GET', '/api/health?probe=1');
$output = ob_get_clean();
if (!$called || $output !== '') { fwrite(STDERR, "FAIL known route\n"); exit(1); }
http_response_code(200);
ob_start();
$router->dispatch('GET', '/api/private');
$output = ob_get_clean();
if (http_response_code() !== 404 || !is_string($output) || !str_contains($output, 'not_found')) { fwrite(STDERR, "FAIL default deny\n"); exit(1); }
echo "PASS router smoke\n";
