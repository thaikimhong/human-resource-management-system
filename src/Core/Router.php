<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

/** Exact-match router. Path parameters such as /users/{id} are not supported yet. */
final class Router
{
    /** @var array<string, array<string, Closure>> path => method => handler */
    private array $routes = [];

    public function get(string $path, Closure $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, Closure $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function put(string $path, Closure $handler): void
    {
        $this->add('PUT', $path, $handler);
    }

    public function delete(string $path, Closure $handler): void
    {
        $this->add('DELETE', $path, $handler);
    }

    public function dispatch(Request $request): JsonResponse
    {
        $methods = $this->routes[$request->path] ?? null;

        if ($methods === null) {
            throw new HttpException(404, 'Route not found.');
        }

        // HEAD is answered like GET; the server drops the body.
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;

        if (!isset($methods[$method])) {
            throw new HttpException(405, 'Method not allowed.', ['Allow' => implode(', ', array_keys($methods))]);
        }

        return $methods[$method]($request);
    }

    private function add(string $method, string $path, Closure $handler): void
    {
        $this->routes[$path][$method] = $handler;
    }
}
