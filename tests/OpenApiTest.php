<?php

declare(strict_types=1);

use App\Core\Auth\AuthenticatedUser;
use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Repositories;

/** @return array<string, mixed> */
function openApi(): array
{
    return json_decode(file_get_contents(dirname(__DIR__) . '/public/openapi.json'), true, 64, JSON_THROW_ON_ERROR);
}

test('OpenAPI: documents exactly the registered routes', function (): void {
    $router = new Router();
    (require dirname(__DIR__) . '/routes/api.php')($router, new Repositories(tempStorage()));

    $documented = [];
    foreach (openApi()['paths'] as $path => $operations) {
        foreach (array_keys($operations) as $method) {
            $documented[] = strtoupper($method) . " $path";
        }
    }

    $registered = $router->routes();
    sort($documented);
    sort($registered);

    assertSame($registered, $documented);
});

test('OpenAPI: only the three public routes are marked as needing no token', function (): void {
    $public = [];
    foreach (openApi()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            if (($operation['security'] ?? null) === []) {
                $public[] = strtoupper($method) . " $path";
            } else {
                assertSame(true, isset($operation['responses']['401']));
            }
        }
    }

    assertSame(['GET /', 'GET /api/v1/health', 'POST /api/v1/auth/login'], $public);
});

test('OpenAPI: every reference points at something', function (): void {
    $spec = openApi();
    array_walk_recursive($spec, function (mixed $value, int|string $key) use ($spec): void {
        if ($key !== '$ref') {
            return;
        }

        $node = $spec;
        foreach (explode('/', substr($value, 2)) as $part) {
            $node = $node[$part] ?? throw new RuntimeException("Broken reference: $value");
        }
    });
});

test('OpenAPI: Apache serves the docs page and the description', function (): void {
    assertSame(200, http('GET', '/docs.html')[0]);
    assertSame(200, http('GET', '/docs.js')[0]);

    [$status, $headers, $body] = http('GET', '/openapi.json');
    assertSame([200, 'HRMS API'], [$status, $body['info']['title']]);
});

test('OpenAPI: documents 403 exactly where an EMPLOYEE is refused', function (): void {
    $router = new Router();
    $employee = new ActingAs(new AuthenticatedUser(99, 'EMPLOYEE', 0));
    (require dirname(__DIR__) . '/routes/api.php')($router, new Repositories(tempStorage()), $employee);

    foreach (openApi()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            // Id 1 is someone else.
            $request = new Request(strtoupper($method), str_replace('{id}', '1', $path));
            try {
                $status = $router->dispatch($request)->status;
            } catch (Throwable $e) {
                $status = ErrorHandler::toResponse($e)->status;
            }

            assertSame(
                ["$method $path", isset($operation['responses']['403'])],
                ["$method $path", $status === 403],
            );
        }
    }
});
