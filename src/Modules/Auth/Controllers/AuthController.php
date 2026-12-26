<?php

declare(strict_types=1);

namespace App\Modules\Auth\Controllers;

use App\Core\Auth\AuthenticatedUser;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Modules\Auth\Services\AuthService;

/** Translates between HTTP and AuthService. */
final class AuthController
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    /** POST /api/v1/auth/login {email, password} -> 200, 400, 401, 413, 415, 422, 429 (public) */
    public function login(Request $request): JsonResponse
    {
        // The response holds a secret, so nothing may cache it.
        return JsonResponse::success($this->auth->login($request->json(), $request->ip), 200, ['Cache-Control' => 'no-store']);
    }

    /** POST /api/v1/auth/logout -> 204, 401 */
    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout(AuthenticatedUser::of($request));

        return JsonResponse::success(null, 204);
    }

    /** GET /api/v1/auth/me -> 200, 401 */
    public function me(Request $request): JsonResponse
    {
        return JsonResponse::success($this->auth->currentUser(AuthenticatedUser::of($request)));
    }
}
