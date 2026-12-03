<?php

namespace Database\Seeders;

use App\Models\Grant;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Rbac\AuthorizationService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The baseline policy (spec: specs-php/02-rbac/spec.md).
 *
 * Policy is database-driven, so the database has to start with enough of it to
 * be administrable: without a role holding `rbac.admin`, nobody could ever
 * reach the management API that creates one.
 *
 * Idempotent - safe to re-run after adding a permission below.
 */
class RbacSeeder extends Seeder
{
    /**
     * Permission keys the feature specs already refer to by name.
     *
     * The action lists are a conservative reading of each spec; the specs that
     * implement them (05, 06, 08, 11, 12) may widen them, and an administrator
     * can do so at runtime without a deployment - which is the entire point of
     * this feature.
     *
     * Field policies are default-deny, so a permission with no `readable`
     * entry exposes no fields at all (section 2).
     *
     * @var array<string, array{actions: list<string>, readable?: list<string>, writable?: list<string>}>
     */
    private const PERMISSIONS = [
        // Spec 02 section 3.2 - the management API itself.
        'rbac.admin' => ['actions' => ['read', 'create', 'update', 'delete']],

        // Spec 05 section 2.1 - reading another user's profile.
        'users.read' => [
            'actions' => ['read'],
            'readable' => ['id', 'email', 'status', 'created_at'],
        ],

        // Spec 06 section 2.1 - administrative profile updates, including the
        // email address, which a user may not patch for themselves.
        'users.update' => [
            'actions' => ['update'],
            'readable' => ['id', 'email', 'status', 'created_at'],
            'writable' => ['name', 'email', 'status'],
        ],

        // Spec 08 section 2.1 - administrative user search.
        'users.list.admin' => [
            'actions' => ['read'],
            'readable' => ['id', 'email', 'photo', 'status', 'created_at', 'last_login_at'],
        ],

        // Specs 11 section 2.2 and 12 section 3.2 - another user's history and
        // the downloads behind it.
        'transformations.history.admin' => ['actions' => ['read', 'download']],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $admin = Role::query()->firstOrCreate(
                ['name' => 'admin'],
                ['description' => 'Full administrative access, including RBAC policy management.'],
            );

            foreach (self::PERMISSIONS as $name => $definition) {
                $permission = Permission::query()->updateOrCreate(
                    ['name' => $name],
                    [
                        'actions' => $definition['actions'],
                        'readable_fields' => $definition['readable'] ?? [],
                        'writable_fields' => $definition['writable'] ?? [],
                    ],
                );

                Grant::query()->firstOrCreate(
                    ['role_id' => $admin->getKey(), 'permission_id' => $permission->getKey()],
                    // No action list: every action the permission defines.
                    ['actions' => []],
                );
            }
        });

        // Seeding is a policy mutation like any other (section 4).
        app(AuthorizationService::class)->invalidate();
    }
}
