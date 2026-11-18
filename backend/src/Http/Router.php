<?php

declare(strict_types=1);

namespace ItiErp\Http;

final class Router
{
    /** @var array<string, array<string, callable(): void>> */
    private array $routes = [];

    /** @param callable(): void $handler */
    public function get(string $path, callable $handler): void
    {
        $this->routes['GET'][$path] = $handler;
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $handler = is_string($path) ? ($this->routes[strtoupper($method)][$path] ?? null) : null;
        if ($handler === null) {
            Response::json(['error' => 'not_found'], 404);
            return;
        }
        $handler();
    }
}
