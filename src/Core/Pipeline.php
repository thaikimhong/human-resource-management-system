<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

final class Pipeline
{
    /**
     * Wraps the handler in the middleware, so that the first one listed runs first.
     *
     * @param list<Middleware>               $middleware
     * @param Closure(Request): JsonResponse $handler
     */
    public static function run(Request $request, array $middleware, Closure $handler): JsonResponse
    {
        $next = $handler;

        foreach (array_reverse($middleware) as $layer) {
            $next = static fn (Request $request): JsonResponse => $layer->handle($request, $next);
        }

        return $next($request);
    }
}
