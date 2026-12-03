<?php

namespace App\Http\Controllers\Api\V1\Admin\Rbac;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\Rbac\StorePermissionRequest;
use App\Http\Requests\Api\V1\Admin\Rbac\UpdatePermissionRequest;
use App\Http\Resources\Rbac\PermissionResource;
use App\Models\Permission;
use App\Services\Rbac\PermissionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Response;

/**
 * Spec: specs-php/02-rbac/spec.md section 3.2.
 */
class PermissionController extends Controller
{
    public function __construct(private readonly PermissionManager $permissions) {}

    public function index(): ResourceCollection
    {
        return PermissionResource::collection($this->permissions->list());
    }

    public function store(StorePermissionRequest $request): JsonResponse
    {
        return PermissionResource::make($this->permissions->create($request->validated()))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdatePermissionRequest $request, Permission $permission): JsonResponse
    {
        return PermissionResource::make(
            $this->permissions->update($permission, $request->validated())
        )->response();
    }

    public function destroy(Permission $permission): Response
    {
        $this->permissions->delete($permission);

        return response()->noContent();
    }
}
