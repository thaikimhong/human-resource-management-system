<?php

declare(strict_types=1);

use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Router;

// Paths are relative to public/. Every handler returns a JsonResponse.
return static function (Router $router): void {
    $router->get('/', static fn (Request $request): JsonResponse => JsonResponse::success([
        'name' => 'HRMS API',
    ]));

    $router->get('/api/health', static fn (Request $request): JsonResponse => JsonResponse::success([
        'status' => 'ok',
        'time' => date(DATE_ATOM),
    ]));
};
