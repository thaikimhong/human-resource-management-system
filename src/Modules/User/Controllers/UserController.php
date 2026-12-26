<?php

declare(strict_types=1);

namespace App\Modules\User\Controllers;

use App\Core\Auth\AuthenticatedUser;
use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\User\Services\UserService;

/** Translates between HTTP and UserService. One method per endpoint. */
final class UserController
{
    public function __construct(private readonly UserService $users)
    {
    }

    /** GET /api/v1/users -> 200, 401, 403 (ADMIN, MANAGER) */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->users->list(AuthenticatedUser::of($request)));
    }

    /** GET /api/v1/users/{id} -> 200, 401, 403, 404 */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->users->get(AuthenticatedUser::of($request), $this->id($request)));
    }

    /**
     * POST /api/v1/users -> 201, 400, 409, 415, 422
     * {name, email, password, roleId, departmentId, positionId, baseSalary, hireDate, status, phone?}
     */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->users->create($request->json()), 201);
    }

    /** PUT /api/v1/users/{id} (as POST, password optional) -> 200, 400, 401, 403, 404, 409, 415, 422 */
    public function update(Request $request): JsonResponse
    {
        return JsonResponse::success($this->users->replace($this->id($request), $request->json()));
    }

    /** DELETE /api/v1/users/{id} -> 204, 404, 409 */
    public function destroy(Request $request): JsonResponse
    {
        $this->users->delete($this->id($request));

        return JsonResponse::success(null, 204);
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('User not found.');
    }
}
