<?php

declare(strict_types=1);

namespace App\Modules\Position\Controllers;

use App\Core\JsonResponse;
use App\Core\NotFoundException;
use App\Core\Request;
use App\Modules\Position\Services\PositionService;

/** Translates between HTTP and PositionService. One method per endpoint. */
final class PositionController
{
    public function __construct(private readonly PositionService $positions)
    {
    }

    /** GET /api/v1/positions -> 200 */
    public function index(Request $request): JsonResponse
    {
        return JsonResponse::success($this->positions->list());
    }

    /** GET /api/v1/positions/{id} -> 200, 404 */
    public function show(Request $request): JsonResponse
    {
        return JsonResponse::success($this->positions->get($this->id($request)));
    }

    /** POST /api/v1/positions {name, departmentId, description?} -> 201, 400, 409, 415, 422 */
    public function store(Request $request): JsonResponse
    {
        return JsonResponse::success($this->positions->create($request->json()), 201);
    }

    /** PUT /api/v1/positions/{id} {name, departmentId, description?} -> 200, 400, 404, 409, 415, 422 */
    public function update(Request $request): JsonResponse
    {
        return JsonResponse::success($this->positions->replace($this->id($request), $request->json()));
    }

    /** DELETE /api/v1/positions/{id} -> 204, 404, 409 */
    public function destroy(Request $request): JsonResponse
    {
        $this->positions->delete($this->id($request));

        return JsonResponse::success(null, 204);
    }

    private function id(Request $request): int
    {
        return $request->idParam('id') ?? throw new NotFoundException('Position not found.');
    }
}
