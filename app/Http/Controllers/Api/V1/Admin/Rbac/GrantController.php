<?php

namespace App\Http\Controllers\Api\V1\Admin\Rbac;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\Rbac\StoreGrantRequest;
use App\Http\Requests\Api\V1\Admin\Rbac\UpdateGrantRequest;
use App\Http\Resources\Rbac\GrantResource;
use App\Models\Grant;
use App\Services\Rbac\GrantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Response;

/**
 * Spec: specs-php/02-rbac/spec.md section 3.2.
 */
class GrantController extends Controller
{
    public function __construct(private readonly GrantManager $grants) {}

    public function index(): ResourceCollection
    {
        return GrantResource::collection($this->grants->list());
    }

    public function store(StoreGrantRequest $request): JsonResponse
    {
        return GrantResource::make($this->grants->create($request->validated()))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateGrantRequest $request, Grant $grant): JsonResponse
    {
        return GrantResource::make($this->grants->update($grant, $request->validated()))->response();
    }

    public function destroy(Grant $grant): Response
    {
        $this->grants->delete($grant);

        return response()->noContent();
    }
}
