<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Repositories;

/** @return list<array{string, string}> Method and path of every route, with ids filled in. */
function registeredRoutes(): array
{
    $router = new Router();
    (require dirname(__DIR__) . '/routes/api.php')($router, new Repositories(tempStorage()));

    return array_map(
        static fn (string $route): array => explode(' ', str_replace('{id}', '1', $route), 2),
        $router->routes(),
    );
}

test('versioning: every API route is under /api/v1', function (): void {
    $unversioned = array_filter(registeredRoutes(), static fn (array $r): bool => !str_starts_with($r[1], '/api/v1/'));

    assertSame([['GET', '/']], array_values($unversioned));
});

test('versioning: the paths without a version are gone', function (): void {
    [$send] = api();

    foreach (registeredRoutes() as [$method, $path]) {
        if ($path !== '/') {
            assertSame(404, $send($method, str_replace('/api/v1/', '/api/', $path))->status);
        }
    }
});

test('versioning: all but the public routes need a token, and every error has a message', function (): void {
    [$send] = api(realAuthentication: true);
    $public = ['GET /', 'GET /api/v1/health', 'POST /api/v1/auth/login'];

    foreach (registeredRoutes() as [$method, $path]) {
        $response = $send($method, $path);

        if (in_array("$method $path", $public, true)) {
            // An empty login is rejected for its content, not for a missing token.
            assertSame($method === 'POST' ? 422 : 200, $response->status);
        } else {
            assertSame([401, ['error']], [$response->status, array_keys($response->body)]);
            assertSame(true, is_string($response->body['error']['message']));
        }
    }
});
