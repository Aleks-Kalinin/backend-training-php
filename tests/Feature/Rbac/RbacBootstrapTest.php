<?php

namespace Tests\Feature\Rbac;

use App\Models\Grant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/**
 * Spec: specs-php/02-rbac/spec.md sections 2 and 4.
 *
 * Policy lives in the database, so the database has to start with enough of it
 * for an administrator to exist at all. Section 3.2 lists no route for
 * assigning a role, so the seeder and `rbac:assign-role` are that path.
 */
class RbacBootstrapTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    #[Test]
    public function a_seeded_install_can_administer_itself(): void
    {
        $this->seed(RbacSeeder::class);

        $user = $this->userWithRole(Role::query()->where('name', 'admin')->firstOrFail());

        $this->actingAs($user)->getJson('/api/v1/admin/rbac/roles')->assertOk();
        $this->actingAs($user)
            ->postJson('/api/v1/admin/rbac/roles', ['name' => 'support'])
            ->assertCreated();
        $this->actingAs($user)
            ->getJson('/api/v1/admin/rbac/permissions')
            ->assertOk()
            ->assertJsonCount(5, 'data');
    }

    #[Test]
    public function the_seeder_is_idempotent_and_repairs_drift(): void
    {
        $this->seed(RbacSeeder::class);

        // Someone narrows a seeded permission by hand.
        $permission = Permission::query()->where('name', 'rbac.admin')->firstOrFail();
        $permission->update(['actions' => ['read']]);

        $this->seed(RbacSeeder::class);

        $this->assertDatabaseCount('roles', 1);
        $this->assertDatabaseCount('permissions', 5);
        $this->assertDatabaseCount('grants', 5);
        $this->assertSame(['read', 'create', 'update', 'delete'], $permission->fresh()->actions);
    }

    #[Test]
    public function seeded_field_policies_are_present_and_default_deny(): void
    {
        $this->seed(RbacSeeder::class);

        $read = Permission::query()->where('name', 'users.read')->firstOrFail();
        $this->assertSame(['id', 'email', 'status', 'created_at'], $read->readable_fields);
        $this->assertSame([], $read->writable_fields);

        // rbac.admin is a capability, not a data view: it exposes no fields.
        $admin = Permission::query()->where('name', 'rbac.admin')->firstOrFail();
        $this->assertSame([], $admin->readable_fields);
    }

    #[Test]
    public function the_seeded_grants_are_unrestricted(): void
    {
        $this->seed(RbacSeeder::class);

        // Empty means "everything the permission defines", so widening a
        // permission later needs no grant edits.
        $this->assertSame([[], [], [], [], []], Grant::query()->pluck('actions')->all());
    }

    #[Test]
    public function the_console_command_assigns_and_revokes_a_role(): void
    {
        $this->seed(RbacSeeder::class);
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->artisan('rbac:assign-role ada@example.com admin')->assertSuccessful();
        $this->assertTrue($user->fresh()->can('rbac.admin', ['read']));

        // Section 4: a user-role mutation invalidates the cache too, so the
        // revoke is visible on the very next check.
        $this->artisan('rbac:assign-role ada@example.com admin --revoke')->assertSuccessful();
        $this->assertFalse($user->fresh()->can('rbac.admin', ['read']));
    }

    #[Test]
    public function the_command_is_idempotent_and_normalizes_the_email(): void
    {
        $this->seed(RbacSeeder::class);
        User::factory()->create(['email' => 'ada@example.com']);

        $this->artisan('rbac:assign-role ada@example.com admin')->assertSuccessful();
        $this->artisan('rbac:assign-role " Ada@Example.COM " admin')->assertSuccessful();

        $this->assertDatabaseCount('user_roles', 1);
    }

    #[Test]
    public function the_command_refuses_an_unknown_user_or_role(): void
    {
        $this->seed(RbacSeeder::class);
        User::factory()->create(['email' => 'ada@example.com']);

        $this->artisan('rbac:assign-role nobody@example.com admin')->assertFailed();
        $this->artisan('rbac:assign-role ada@example.com nope')->assertFailed();
        $this->assertDatabaseCount('user_roles', 0);
    }
}
