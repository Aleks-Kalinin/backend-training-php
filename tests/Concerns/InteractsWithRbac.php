<?php

namespace Tests\Concerns;

use App\Models\Grant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\AuthorizationService;

/**
 * Policy fixtures for the RBAC tests (spec: specs-php/02-rbac/spec.md).
 *
 * Everything here writes to the database and then invalidates, exactly as the
 * management services do. Reaching past the cache instead would make the tests
 * agree with themselves while hiding whether invalidation works at all.
 */
trait InteractsWithRbac
{
    /**
     * @param  list<string>  $actions
     * @param  list<string>  $readableFields
     * @param  list<string>  $writableFields
     */
    protected function permission(string $name, array $actions, array $readableFields = [], array $writableFields = []): Permission
    {
        return Permission::factory()->create([
            'name' => $name,
            'actions' => $actions,
            'readable_fields' => $readableFields,
            'writable_fields' => $writableFields,
        ]);
    }

    /**
     * @param  list<string>|null  $actions  null means "every action the permission defines"
     */
    protected function grant(Role $role, Permission $permission, ?array $actions = null): Grant
    {
        return Grant::factory()->create([
            'role_id' => $role->getKey(),
            'permission_id' => $permission->getKey(),
            'actions' => $actions,
        ]);
    }

    protected function userWithRole(Role ...$roles): User
    {
        $user = User::factory()->create();
        $user->roles()->sync(collect($roles)->map->getKey()->all());

        $this->refreshPolicy();

        return $user;
    }

    /**
     * A user who may use the RBAC management API.
     *
     * @param  list<string>|null  $actions  narrow the administration grant
     */
    protected function rbacAdmin(?array $actions = null): User
    {
        $permission = Permission::query()->firstOrCreate(
            ['name' => config('rbac.administration_permission')],
            [
                'actions' => ['read', 'create', 'update', 'delete'],
                'readable_fields' => [],
                'writable_fields' => [],
            ],
        );

        $role = Role::factory()->create(['name' => 'rbac-admin.'.uniqid()]);
        $this->grant($role, $permission, $actions);

        return $this->userWithRole($role);
    }

    /**
     * Publish a policy change, the way a management mutation would.
     */
    protected function refreshPolicy(): void
    {
        app(AuthorizationService::class)->invalidate();
    }
}
