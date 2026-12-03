<?php

namespace App\Http\Requests\Api\V1\Admin\Rbac;

/**
 * POST /api/v1/admin/rbac/permissions -
 * `{ name, actions: string[], readableFields?: string[], writableFields?: string[] }`.
 */
class StorePermissionRequest extends RbacFormRequest
{
    /**
     * @return array<string, mixed>
     */
    protected function payloadRules(): array
    {
        return array_merge(
            ['name' => $this->nameRules('permission')],
            $this->actionListRules(required: true),
            $this->fieldPolicyRules(),
        );
    }
}
