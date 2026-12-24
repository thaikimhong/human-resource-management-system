<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\JsonResponse;
use App\Core\Middleware;
use App\Core\Request;
use Closure;

/** Demonstration only: shows stopping a request and decorating a response. Not security. */
final class DemoMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next): JsonResponse
    {
        if ($request->header('X-Demo-Block') !== null) {
            return JsonResponse::error('Blocked by demo middleware.', 403);
        }

        return $next($request)->withHeader('X-Demo-Middleware', 'passed');
    }
}
