<?php

namespace App\Http\Resources\Rbac;

use App\Models\Grant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Grant
 */
class GrantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'roleId' => $this->role_id,
            'permissionId' => $this->permission_id,
            // Empty means "every action the permission defines" (section 2).
            'actions' => $this->actions ?? [],
            'roleName' => $this->whenLoaded('role', fn () => $this->role->name),
            'permissionName' => $this->whenLoaded('permission', fn () => $this->permission->name),
            'createdAt' => $this->created_at?->toIso8601ZuluString(),
            'updatedAt' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
