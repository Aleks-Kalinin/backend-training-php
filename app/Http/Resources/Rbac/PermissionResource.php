<?php

namespace App\Http\Resources\Rbac;

use App\Models\Permission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Permission
 */
class PermissionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'actions' => $this->actions ?? [],
            // Null and [] mean the same thing - deny every field - so the
            // response reports one shape (spec 02 section 2).
            'readableFields' => $this->readable_fields ?? [],
            'writableFields' => $this->writable_fields ?? [],
            'createdAt' => $this->created_at?->toIso8601ZuluString(),
            'updatedAt' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
