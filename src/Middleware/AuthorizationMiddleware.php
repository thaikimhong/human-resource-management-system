<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth\AuthenticatedUser;
use App\Core\Auth\AuthorizationException;
use App\Core\JsonResponse;
use App\Core\Middleware;
use App\Core\Request;
use Closure;

/** Allows only the listed roles. Must run after AuthenticationMiddleware. */
final class AuthorizationMiddleware implements Middleware
{
    /** @var list<string> */
    private readonly array $roles;

    public function __construct(string ...$roles)
    {
        $this->roles = $roles;
    }

    public function handle(Request $request, Closure $next): JsonResponse
    {
        if (!in_array(AuthenticatedUser::of($request)->role, $this->roles, true)) {
            throw new AuthorizationException();
        }

        return $next($request);
    }
}
