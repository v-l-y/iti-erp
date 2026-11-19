<?php
declare(strict_types=1);

final class ApiRouter
{
    /** @var array<int, array{pattern: string, handler: callable, authenticated: bool, methods: list<string>}> */
    private array $routes = [];

    public function add(
        string $pattern,
        callable $handler,
        bool $authenticated = true,
        array $methods = ['GET', 'POST'],
    ): void
    {
        $methods = array_values(array_unique(array_map('strtoupper', $methods)));
        if ($methods === []) {
            throw new InvalidArgumentException('A route must allow at least one HTTP method.');
        }
        $this->routes[] = [
            'pattern' => $pattern,
            'handler' => $handler,
            'authenticated' => $authenticated,
            'methods' => $methods,
        ];
    }

    public function match(string $path, string $method): ?array
    {
        foreach ($this->routes as $route) {
            if (preg_match($route['pattern'], $path) === 1) {
                if (!in_array(strtoupper($method), $route['methods'], true)) {
                    return $route + ['method_not_allowed' => true];
                }
                return $route;
            }
        }

        return null;
    }
}
