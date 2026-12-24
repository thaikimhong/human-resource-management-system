<?php

declare(strict_types=1);

use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Router;

/** A handler that reports which route ran and with what parameters. */
function named(string $name): Closure
{
    return static fn (Request $request): JsonResponse => JsonResponse::success([$name, $request->params()]);
}

function call(Router $router, string $method, string $path): mixed
{
    return $router->dispatch(new Request($method, $path))->body['data'];
}

function sampleRouter(): Router
{
    $router = new Router();
    $router->get('/api/users', named('list'));
    $router->get('/api/users/{id}', named('show'));
    $router->get('/api/users/me', named('me'));
    $router->put('/api/users/{id}', named('replace'));
    $router->patch('/api/users/{id}', named('update'));
    $router->delete('/api/users/{id}', named('remove'));
    $router->get('/api/departments/{id}/positions/{positionId}', named('position'));
    $router->post('/api/leave-requests/{id}/approve', named('approve'));
    $router->get('/api/v1.0', named('dot'));

    return $router;
}

test('static route matches', function (): void {
    assertSame(['list', []], call(sampleRouter(), 'GET', '/api/users'));
});

test('dynamic route extracts a parameter', function (): void {
    assertSame(['show', ['id' => '7']], call(sampleRouter(), 'GET', '/api/users/7'));
    assertSame(['approve', ['id' => '3']], call(sampleRouter(), 'POST', '/api/leave-requests/3/approve'));
});

test('multiple parameters are extracted', function (): void {
    assertSame(['position', ['id' => '2', 'positionId' => '9']], call(sampleRouter(), 'GET', '/api/departments/2/positions/9'));
});

test('parameters are URL-decoded', function (): void {
    assertSame(['show', ['id' => 'a b']], call(sampleRouter(), 'GET', '/api/users/a%20b'));
});

test('fixed path wins over a parameter registered earlier', function (): void {
    assertSame(['me', []], call(sampleRouter(), 'GET', '/api/users/me'));
});

test('a method missing on the fixed path falls back to the parameter route', function (): void {
    assertSame(['remove', ['id' => 'me']], call(sampleRouter(), 'DELETE', '/api/users/me'));
});

test('each method reaches its own handler and HEAD uses GET', function (): void {
    foreach (['PUT' => 'replace', 'PATCH' => 'update', 'DELETE' => 'remove', 'HEAD' => 'show'] as $method => $name) {
        assertSame($name, call(sampleRouter(), $method, '/api/users/1')[0]);
    }
});

test('unknown paths are 404', function (): void {
    foreach (['/nope', '/api/users/1/extra', '/api/departments/2/positions', '/api/v1x0'] as $path) {
        assertHttpError(404, fn () => call(sampleRouter(), 'GET', $path));
    }
});

test('wrong method is 405 with every allowed method', function (): void {
    $e = assertHttpError(405, fn () => call(sampleRouter(), 'POST', '/api/users/1'));
    assertSame('GET, PUT, PATCH, DELETE', $e->headers['Allow']);
});

test('route mistakes fail at registration', function (): void {
    assertThrows(LogicException::class, fn () => sampleRouter()->get('/api/users', named('again')));
    assertThrows(InvalidArgumentException::class, fn () => (new Router())->get('/a/{id}/{id}', named('x')));
    assertThrows(InvalidArgumentException::class, fn () => (new Router())->get('/a/file-{id}', named('x')));
});

test('groups add prefixes, can be nested, and end where they close', function (): void {
    $router = new Router();
    $router->group('/api', function (Router $router): void {
        $router->group('/users/', function (Router $router): void {
            $router->get('/', named('list'));
            $router->get('/{id}', named('show'));
            $router->post('/', named('create'));
        });
        $router->get('/health', named('health'));
    });
    $router->get('/outside', named('outside'));

    assertSame('list', call($router, 'GET', '/api/users')[0]);
    assertSame(['show', ['id' => '5']], call($router, 'GET', '/api/users/5'));
    assertSame('create', call($router, 'POST', '/api/users')[0]);
    assertSame('health', call($router, 'GET', '/api/health')[0]);
    assertSame('outside', call($router, 'GET', '/outside')[0]);
});
