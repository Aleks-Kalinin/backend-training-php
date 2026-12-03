<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\UserRoleManager;
use Illuminate\Console\Command;

/**
 * Assign or revoke a role for one user.
 *
 * Spec 02 section 3.2 defines no HTTP route for user-role assignment, yet
 * section 2 defines the mapping and section 4 requires the cache to be
 * invalidated when it changes. This command is that operation's entry point,
 * and it is also how the first administrator is created after seeding:
 *
 *     php artisan rbac:assign-role admin@example.com admin
 */
class AssignRoleCommand extends Command
{
    protected $signature = 'rbac:assign-role
                            {email : The user\'s email address}
                            {role : The role name}
                            {--revoke : Remove the role instead of assigning it}';

    protected $description = 'Assign or revoke an RBAC role for a user';

    public function handle(UserRoleManager $userRoles): int
    {
        $user = User::query()
            ->where('email', User::normalizeEmail($this->argument('email')))
            ->first();

        if ($user === null) {
            $this->error('No user with that email address.');

            return self::FAILURE;
        }

        $role = Role::query()->where('name', $this->argument('role'))->first();

        if ($role === null) {
            $this->error('No role with that name. Run `php artisan db:seed --class=RbacSeeder` first.');

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $userRoles->revoke($user, $role);
            $this->info("Revoked '{$role->name}' from {$user->id}.");

            return self::SUCCESS;
        }

        $userRoles->assign($user, $role);
        $this->info("Assigned '{$role->name}' to {$user->id}.");

        return self::SUCCESS;
    }
}
