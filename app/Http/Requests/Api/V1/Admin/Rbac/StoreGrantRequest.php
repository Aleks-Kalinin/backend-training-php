<?php

namespace App\Http\Requests\Api\V1\Admin\Rbac;

/**
 * POST /api/v1/admin/rbac/grants - `{ roleId, permissionId, actions? }`.
 *
 * The referenced role and permission are resolved in GrantManager rather than
 * checked with an `exists` rule, because a missing one owes a 404 (spec 02
 * section 5) and a rule would make it a 400. Whether the requested actions are
 * ones the permission defines is decided there too, for the same reason: only
 * the permission row knows.
 */
class StoreGrantRequest extends RbacFormRequest
{
    /**
     * @return array<string, mixed>
     */
    protected function payloadRules(): array
    {
        return array_merge([
            'roleId' => ['required', 'string', 'uuid'],
            'permissionId' => ['required', 'string', 'uuid'],
        ], $this->actionListRules(required: false));
    }
}
