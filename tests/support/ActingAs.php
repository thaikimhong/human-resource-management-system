<?php

declare(strict_types=1);

use App\Core\Auth\AuthenticatedUser;
use App\Core\JsonResponse;
use App\Core\Middleware;
use App\Core\Request;

/** Stands in for authentication, so module tests can focus on the module. */
final class ActingAs implements Middleware
{
    public function __construct(private readonly AuthenticatedUser $user)
    {
    }

    public function handle(Request $request, Closure $next): JsonResponse
    {
        return $next($request->withAttribute(AuthenticatedUser::class, $this->user));
    }
}
