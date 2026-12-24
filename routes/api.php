<?php

declare(strict_types=1);

use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Router;
use App\Core\Storage\ConflictException;
use App\Core\Validation\Rule;
use App\Core\Validation\Validator;
use App\Middleware\DemoMiddleware;

// Paths are relative to public/. Every handler returns a JsonResponse.
return static function (Router $router): void {
    $router->get('/', static fn (Request $request): JsonResponse => JsonResponse::success([
        'name' => 'HRMS API',
    ]));

    $router->group('/api', static function (Router $router): void {
        $router->get('/health', static fn (Request $request): JsonResponse => JsonResponse::success([
            'status' => 'ok',
            'time' => date(DATE_ATOM),
        ]));

        // Temporary routes that exercise the infrastructure. Remove once real modules exist.
        $router->group('/demo', static function (Router $router): void {
            $router->get('/{id}', static fn (Request $request): JsonResponse => JsonResponse::success([
                'params' => $request->params(),
                'query' => $request->allQuery(),
            ]));

            $router->get('/{id}/items/{itemId}', static fn (Request $request): JsonResponse => JsonResponse::success([
                'params' => $request->params(),
            ]));

            $router->post('/', static fn (Request $request): JsonResponse => JsonResponse::success($request->json(), 201));

            $router->post('/validate', static fn (Request $request): JsonResponse => JsonResponse::success(
                Validator::validate($request->json(), [
                    'name' => [Rule::required(), Rule::string(), Rule::maxLength(50)],
                    'email' => [Rule::required(), Rule::email()],
                ]),
            ));

            $router->post('/conflict', static fn (Request $request) => throw new ConflictException('Demo conflict.'));
        }, [new DemoMiddleware()]);
    });
};
