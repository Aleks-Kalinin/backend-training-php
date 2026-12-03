<?php

namespace App\Http\Requests\Api\V1\Admin\Rbac;

/**
 * PUT /api/v1/admin/rbac/permissions/{permissionId} - a full replacement, so
 * an omitted field policy resets that policy to deny-all (spec 02 section 2).
 */
class UpdatePermissionRequest extends StorePermissionRequest {}
