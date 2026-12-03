<?php

namespace App\Http\Requests\Api\V1\Admin\Rbac;

/**
 * POST /api/v1/admin/rbac/roles - `{ name, description? }`.
 *
 * Uniqueness is deliberately not a `unique` rule: a duplicate name owes a 409
 * (spec 02 section 5), and RoleManager answers it.
 */
class StoreRoleRequest extends RbacFormRequest
{
    /**
     * @return array<string, mixed>
     */
    protected function payloadRules(): array
    {
        return [
            'name' => $this->nameRules('role'),
            'description' => ['sometimes', 'nullable', 'string', 'max:'.config('rbac.limits.description')],
        ];
    }
}
