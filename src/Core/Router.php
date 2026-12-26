<?php

declare(strict_types=1);

namespace App\Core;

use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * Matches a method and path to a handler. A segment written as {name} matches any
 * single segment. Fixed paths win over paths with parameters; among parameter
 * paths, the one registered first wins.
 */
final class Router
{
    /** @var array<string, array<string, array{Closure, list<Middleware>}>> fixed path => method => route */
    private array $static = [];

    /** @var array<string, array<string, array{Closure, list<Middleware>}>> regex => method => route */
    private array $dynamic = [];

    /** @var list<string> "METHOD /path" of every route, as written. */
    private array $registered = [];

    private string $prefix = '';

    /** @var list<Middleware> Middleware of the enclosing groups. */
    private array $middleware = [];

    /** @param list<Middleware> $middleware */
    public function get(string $path, Closure $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    /** @param list<Middleware> $middleware */
    public function post(string $path, Closure $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    /** @param list<Middleware> $middleware */
    public function put(string $path, Closure $handler, array $middleware = []): void
    {
        $this->add('PUT', $path, $handler, $middleware);
    }

    /** @param list<Middleware> $middleware */
    public function patch(string $path, Closure $handler, array $middleware = []): void
    {
        $this->add('PATCH', $path, $handler, $middleware);
    }

    /** @param list<Middleware> $middleware */
    public function delete(string $path, Closure $handler, array $middleware = []): void
    {
        $this->add('DELETE', $path, $handler, $middleware);
    }

    /**
     * Routes registered inside $routes get the prefix and the middleware. Groups can be nested.
     *
     * @param Closure(Router): void $routes
     * @param list<Middleware>      $middleware
     */
    public function group(string $prefix, Closure $routes, array $middleware = []): void
    {
        [$oldPrefix, $oldMiddleware] = [$this->prefix, $this->middleware];

        $this->prefix = $this->join($prefix);
        $this->middleware = [...$this->middleware, ...$middleware];

        try {
            $routes($this);
        } finally {
            [$this->prefix, $this->middleware] = [$oldPrefix, $oldMiddleware];
        }
    }

    /** @return list<string> */
    public function routes(): array
    {
        return $this->registered;
    }

    public function dispatch(Request $request): JsonResponse
    {
        // HEAD is answered like GET; the server drops the body.
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $allowed = [];

        foreach ($this->matches($request->path) as [$routes, $params]) {
            if (isset($routes[$method])) {
                [$handler, $middleware] = $routes[$method];

                return Pipeline::run($request->withParams($params), $middleware, $handler);
            }

            $allowed += $routes;
        }

        if ($allowed === []) {
            throw new HttpException(404, 'Route not found.');
        }

        throw new HttpException(405, 'Method not allowed.', ['Allow' => implode(', ', array_keys($allowed))]);
    }

    /**
     * Every registered path that fits, best first.
     *
     * @return iterable<array{array<string, array{Closure, list<Middleware>}>, array<string, string>}>
     */
    private function matches(string $path): iterable
    {
        if (isset($this->static[$path])) {
            yield [$this->static[$path], []];
        }

        foreach ($this->dynamic as $regex => $routes) {
            if (preg_match($regex, $path, $found)) {
                $params = array_filter($found, is_string(...), ARRAY_FILTER_USE_KEY);

                yield [$routes, array_map(rawurldecode(...), $params)];
            }
        }
    }

    /** @param list<Middleware> $middleware */
    private function add(string $method, string $path, Closure $handler, array $middleware): void
    {
        $path = $this->join($path);
        $route = [$handler, [...$this->middleware, ...$middleware]];

        if (str_contains($path, '{') || str_contains($path, '}')) {
            $table = &$this->dynamic;
            $key = $this->compile($path);
        } else {
            $table = &$this->static;
            $key = $path;
        }

        if (isset($table[$key][$method])) {
            throw new LogicException("Route $method $path is already registered.");
        }

        $table[$key][$method] = $route;
        $this->registered[] = "$method $path";
    }

    private function join(string $path): string
    {
        return '/' . trim($this->prefix . '/' . trim($path, '/'), '/');
    }

    /** Turns /users/{id} into a regex with a named group for each parameter. */
    private function compile(string $path): string
    {
        $names = [];
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if (preg_match('/^\{([a-zA-Z_]\w*)\}$/', $segment, $found) && !in_array($found[1], $names, true)) {
                $names[] = $found[1];
                $segments[] = "(?P<{$found[1]}>[^/]+)";
            } elseif (strpbrk($segment, '{}') === false) {
                $segments[] = preg_quote($segment, '#');
            } else {
                throw new InvalidArgumentException("Invalid route parameter in $path.");
            }
        }

        return '#^' . implode('/', $segments) . '$#D';
    }
}
