<?php

namespace App\Http\Requests\Api\V1\Admin\Rbac;

/**
 * PUT /api/v1/admin/rbac/grants/{grantId} - the payload replaces the grant, so
 * it may also repoint it at another role or permission.
 */
class UpdateGrantRequest extends StoreGrantRequest {}
