<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Jednoduchý router: metoda + vzor cesty s pojmenovanými parametry, např. /api/parcely/{id}.
 * Na pár endpointů framework nepotřebujeme.
 */
final class Router
{
    /** @var list<array{string, string, callable(array<string, string>, array<string, mixed>): Response}> */
    private array $routes = [];

    /** @param callable(array<string, string>, array<string, mixed>): Response $handler */
    public function get(string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = ['GET', $regex, $handler];
    }

    /** @param array<string, mixed> $query */
    public function dispatch(string $method, string $path, array $query): Response
    {
        foreach ($this->routes as [$routeMethod, $regex, $handler]) {
            if (preg_match($regex, $path, $matches) !== 1) {
                continue;
            }
            if ($method !== $routeMethod && !($method === 'HEAD' && $routeMethod === 'GET')) {
                return Response::error('Metoda není povolena', 405);
            }
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

            return $handler($params, $query);
        }

        return Response::error('Nenalezeno', 404);
    }
}
