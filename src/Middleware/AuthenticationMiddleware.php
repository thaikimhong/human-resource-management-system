<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth\AuthenticatedUser;
use App\Core\JsonResponse;
use App\Core\Middleware;
use App\Core\Request;
use App\Modules\Auth\Services\AuthService;
use Closure;

/** Stops requests without a valid bearer token, and records who is calling. */
final class AuthenticationMiddleware implements Middleware
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    public function handle(Request $request, Closure $next): JsonResponse
    {
        $user = $this->auth->authenticate($request->header('Authorization'));

        return $next($request->withAttribute(AuthenticatedUser::class, $user));
    }
}
