<?php

namespace App\Services\Rbac;

use App\Models\Role;
use App\Models\User;

/**
 * User-to-role assignment (spec 02 section 2, `UserRole`).
 *
 * Spec 02 section 3.2 lists no HTTP route for this, but section 4 requires the
 * cache to be invalidated "after every role, permission, grant, or user-role
 * mutation" - so the operation exists, it simply has no endpoint yet. Until
 * the specification grows one, the entry points are the RBAC seeder and the
 * `rbac:assign-role` console command, both of which arrive in step 8.
 */
class UserRoleManager extends PolicyMutator
{
    public function assign(User $user, Role $role): void
    {
        if ($user->roles()->whereKey($role->getKey())->exists()) {
            return;
        }

        $this->mutate('user_role.assign', 'user', function () use ($user, $role): void {
            $user->roles()->syncWithoutDetaching([$role->getKey()]);
        }, (string) $user->getKey());
    }

    public function revoke(User $user, Role $role): void
    {
        if (! $user->roles()->whereKey($role->getKey())->exists()) {
            return;
        }

        $this->mutate('user_role.revoke', 'user', function () use ($user, $role): void {
            $user->roles()->detach($role->getKey());
        }, (string) $user->getKey());
    }
}
