<?php

namespace App\Http\Requests\Api\V1\Admin\Rbac;

/**
 * PUT /api/v1/admin/rbac/roles/{roleId} - the payload replaces the role, so
 * `name` is required and an omitted `description` clears it.
 */
class UpdateRoleRequest extends StoreRoleRequest {}
