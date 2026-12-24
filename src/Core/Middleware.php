<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

interface Middleware
{
    /**
     * Call $next($request) to continue, or return a response to stop here.
     *
     * @param Closure(Request): JsonResponse $next
     */
    public function handle(Request $request, Closure $next): JsonResponse;
}
