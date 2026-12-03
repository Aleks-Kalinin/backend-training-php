<?php

namespace Tests\Feature\Rbac;

use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\AuthorizationService;
use App\Services\Rbac\PolicyRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/**
 * Spec: specs-php/02-rbac/spec.md sections 3.1 and 4.
 *
 * The access check as the application sees it: through the cache, against
 * committed database state, and failing closed when the policy cannot load.
 */
class AuthorizationServiceTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    private function service(): AuthorizationService
    {
        return app(AuthorizationService::class);
    }

    #[Test]
    public function it_allows_an_action_covered_by_a_grant(): void
    {
        $role = Role::factory()->create();
        $this->grant($role, $this->permission('users.read', ['read', 'export']), ['read']);
        $user = $this->userWithRole($role);

        $this->assertTrue($this->service()->allows($user, 'users.read', 'read'));
        $this->assertTrue($this->service()->denies($user, 'users.read', 'export'));
    }

    #[Test]
    public function it_denies_a_user_with_no_roles(): void
    {
        $this->permission('users.read', ['read']);

        $this->assertTrue($this->service()->denies(User::factory()->create(), 'users.read', 'read'));
    }

    #[Test]
    public function it_denies_an_unauthenticated_caller(): void
    {
        $this->assertTrue($this->service()->denies(null, 'users.read', 'read'));
        $this->assertSame([], $this->service()->readableFields(null, 'users.read'));
    }

    #[Test]
    public function a_policy_change_takes_effect_without_a_restart(): void
    {
        // Spec 02 section 1: "dynamic authorization without application restarts".
        $role = Role::factory()->create();
        $permission = $this->permission('users.read', ['read']);
        $user = $this->userWithRole($role);

        $this->assertTrue($this->service()->denies($user, 'users.read', 'read'));

        $this->grant($role, $permission);
        $this->refreshPolicy();

        $this->assertTrue($this->service()->allows($user, 'users.read', 'read'));
    }

    #[Test]
    public function a_cached_snapshot_stands_until_the_policy_is_invalidated(): void
    {
        // The flip side of the test above, and the reason every mutation has
        // to invalidate: without it the change is simply not seen.
        $role = Role::factory()->create();
        $permission = $this->permission('users.read', ['read']);
        $user = $this->userWithRole($role);

        $this->assertTrue($this->service()->denies($user, 'users.read', 'read'));

        $this->grant($role, $permission);

        $this->assertTrue($this->service()->denies($user, 'users.read', 'read'));
    }

    #[Test]
    public function it_fails_closed_when_the_policy_cannot_be_loaded(): void
    {
        Log::spy();

        $role = Role::factory()->create();
        $this->grant($role, $this->permission('users.read', ['read'], ['id']));
        $user = $this->userWithRole($role);

        $this->assertTrue($this->service()->allows($user, 'users.read', 'read'));

        // Cache bypassed by the version bump, database unreachable.
        $this->mock(PolicyRepository::class, function ($mock) {
            $mock->shouldReceive('load')->andThrow(new RuntimeException('database down'));
            $mock->shouldReceive('roleIdsFor')->andThrow(new RuntimeException('database down'));
        });
        $this->app->forgetInstance(AuthorizationService::class);
        $this->refreshPolicy();

        $this->assertTrue($this->service()->denies($user, 'users.read', 'read'));
        // An unreadable policy must not read as "no restrictions".
        $this->assertSame([], $this->service()->readableFields($user, 'users.read'));
        Log::shouldHaveReceived('error')->with('rbac.policy_unavailable', Mockery::any());
    }

    #[Test]
    public function field_policies_are_exposed_for_later_features(): void
    {
        // Specs 05, 06 and 08 consume these lists; spec 02 only has to supply
        // them, default-deny (section 2).
        $role = Role::factory()->create();
        $this->grant($role, $this->permission('users.read', ['read'], ['id', 'email'], ['status']));
        $user = $this->userWithRole($role);

        $this->assertSame(['id', 'email'], $this->service()->readableFields($user, 'users.read'));
        $this->assertSame(['status'], $this->service()->writableFields($user, 'users.read'));
        $this->assertSame([], $this->service()->readableFields($user, 'users.update'));
    }

    #[Test]
    public function every_permission_is_usable_as_a_gate_ability(): void
    {
        $role = Role::factory()->create();
        $this->grant($role, $this->permission('users.read', ['read', 'export']), ['read']);
        $user = $this->userWithRole($role);

        $this->assertTrue(Gate::forUser($user)->allows('users.read', ['read']));
        $this->assertFalse(Gate::forUser($user)->allows('users.read', ['export']));
        $this->assertTrue($user->can('users.read', ['read']));
    }

    #[Test]
    public function an_ability_that_is_not_a_permission_is_left_to_other_gates(): void
    {
        // The bridge must not swallow the gates that specs 05 to 12 register.
        Gate::define('some-other-feature', fn () => true);
        Gate::define('some-denied-feature', fn () => false);

        $user = User::factory()->create();

        $this->assertTrue($user->can('some-other-feature'));
        $this->assertFalse($user->can('some-denied-feature'));
    }
}
