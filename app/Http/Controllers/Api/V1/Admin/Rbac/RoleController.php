<?php

namespace App\Http\Controllers\Api\V1\Admin\Rbac;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\Rbac\StoreRoleRequest;
use App\Http\Requests\Api\V1\Admin\Rbac\UpdateRoleRequest;
use App\Http\Resources\Rbac\RoleResource;
use App\Models\Role;
use App\Services\Rbac\RoleManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Response;

/**
 * Spec: specs-php/02-rbac/spec.md section 3.2.
 *
 * Thin by design: the route group decides who may be here, the form request
 * decides what a payload may contain, and RoleManager owns the rules.
 */
class RoleController extends Controller
{
    public function __construct(private readonly RoleManager $roles) {}

    public function index(): ResourceCollection
    {
        return RoleResource::collection($this->roles->list());
    }

    public function store(StoreRoleRequest $request): JsonResponse
    {
        return RoleResource::make($this->roles->create($request->validated()))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateRoleRequest $request, Role $role): JsonResponse
    {
        return RoleResource::make($this->roles->update($role, $request->validated()))->response();
    }

    public function destroy(Role $role): Response
    {
        $this->roles->delete($role);

        return response()->noContent();
    }
}
