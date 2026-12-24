<?php

declare(strict_types=1);

use App\Core\JsonResponse;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Router;

function recorder(string $name, ArrayObject $log, bool $block = false): Middleware
{
    return new class ($name, $log, $block) implements Middleware {
        public function __construct(private string $name, private ArrayObject $log, private bool $block)
        {
        }

        public function handle(Request $request, Closure $next): JsonResponse
        {
            $this->log[] = "$this->name before";

            if ($this->block) {
                return JsonResponse::error('Stopped.', 403);
            }

            $response = $next($request);
            $this->log[] = "$this->name after";

            return $response;
        }
    };
}

function guardedRouter(ArrayObject $log, bool $block): Router
{
    $router = new Router();
    $router->group('/api', function (Router $router) use ($log, $block): void {
        $router->group('/a', function (Router $router) use ($log): void {
            $router->get('/{id}', function (Request $request) use ($log): JsonResponse {
                $log[] = 'handler ' . $request->param('id');

                return JsonResponse::success(null);
            }, [recorder('route1', $log), recorder('route2', $log)]);
        }, [recorder('inner', $log, $block)]);
        $router->get('/open', fn () => JsonResponse::success(null));
    }, [recorder('outer', $log)]);

    return $router;
}

test('middleware runs outer group, inner group, route, then handler', function (): void {
    $log = new ArrayObject();
    guardedRouter($log, false)->dispatch(new Request('GET', '/api/a/4'));

    assertSame([
        'outer before', 'inner before', 'route1 before', 'route2 before',
        'handler 4',
        'route2 after', 'route1 after', 'inner after', 'outer after',
    ], $log->getArrayCopy());
});

test('middleware can stop the request', function (): void {
    $log = new ArrayObject();
    $response = guardedRouter($log, true)->dispatch(new Request('GET', '/api/a/4'));

    assertSame(403, $response->status);
    assertSame(['outer before', 'inner before', 'outer after'], $log->getArrayCopy());
});

test('group middleware does not leak to routes outside the group', function (): void {
    $log = new ArrayObject();
    guardedRouter($log, true)->dispatch(new Request('GET', '/api/open'));

    assertSame(['outer before', 'outer after'], $log->getArrayCopy());
});
