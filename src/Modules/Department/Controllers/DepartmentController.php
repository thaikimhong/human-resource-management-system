<?php

declare(strict_types=1);

namespace App\Modules\Department\Controllers;

use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\Department\Services\DepartmentService;

/** Translates between HTTP and DepartmentService. One method per endpoint. */
final class DepartmentController
{
    public function __construct(private readonly DepartmentService $departments)
    {
    }

    /** GET /api/v1/departments -> 200 */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->departments->list());
    }

    /** GET /api/v1/departments/{id} -> 200, 404 */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->departments->get($this->id($request)));
    }

    /** POST /api/v1/departments {name, managerId?} -> 201, 400, 409, 415, 422 */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->departments->create($request->json()), 201);
    }

    /** PUT /api/v1/departments/{id} {name, managerId?} -> 200, 400, 404, 409, 415, 422 */
    public function update(Request $request): JsonResponse
    {
        return JsonResponse::success($this->departments->replace($this->id($request), $request->json()));
    }

    /** DELETE /api/v1/departments/{id} -> 204, 404, 409 */
    public function destroy(Request $request): JsonResponse
    {
        $this->departments->delete($this->id($request));

        return JsonResponse::success(null, 204);
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('Department not found.');
    }
}
