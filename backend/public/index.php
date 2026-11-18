<?php

declare(strict_types=1);

use ItiErp\Http\Response;
use ItiErp\Http\Router;

require dirname(__DIR__) . '/vendor/autoload.php';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
$router = new Router();
$router->get('/api/health', static fn () => Response::json(['status' => 'ok', 'service' => 'iti-erp-api']));
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
