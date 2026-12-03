<?php

namespace Tests\Feature\Api\V1\Admin\Rbac;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/**
 * Spec: specs-php/02-rbac/spec.md sections 3.2, 5 and 6.
 *
 * Who may reach the management API at all, before any payload is considered.
 */
class RbacAccessControlTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function managementRoutes(): array
    {
        return [
            'list roles' => ['get', '/api/v1/admin/rbac/roles'],
            'create role' => ['post', '/api/v1/admin/rbac/roles'],
            'list permissions' => ['get', '/api/v1/admin/rbac/permissions'],
            'create permission' => ['post', '/api/v1/admin/rbac/permissions'],
            'list grants' => ['get', '/api/v1/admin/rbac/grants'],
            'create grant' => ['post', '/api/v1/admin/rbac/grants'],
        ];
    }

    #[Test]
    #[DataProvider('managementRoutes')]
    public function it_requires_an_authenticated_session(string $method, string $uri): void
    {
        $this->{$method.'Json'}($uri)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    #[Test]
    #[DataProvider('managementRoutes')]
    public function it_requires_the_administration_permission(string $method, string $uri): void
    {
        $this->actingAs(User::factory()->create())
            ->{$method.'Json'}($uri)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    #[Test]
    public function an_unknown_permission_denies_rather_than_passes(): void
    {
        // Nothing is seeded here, so `rbac.admin` does not exist at all: the
        // route must fail closed rather than fall through (section 4).
        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/admin/rbac/roles')
            ->assertForbidden();
    }

    #[Test]
    public function a_grant_can_hand_out_read_only_policy_access(): void
    {
        // The route group checks an action, so `rbac.admin` limited to `read`
        // can inspect policy without being able to change it.
        $reader = $this->rbacAdmin(['read']);

        $this->actingAs($reader)->getJson('/api/v1/admin/rbac/roles')->assertOk();
        $this->actingAs($reader)->getJson('/api/v1/admin/rbac/grants')->assertOk();
        $this->actingAs($reader)
            ->postJson('/api/v1/admin/rbac/roles', ['name' => 'support'])
            ->assertForbidden();
        $this->actingAs($reader)
            ->putJson('/api/v1/admin/rbac/roles/'.Str::uuid(), ['name' => 'support'])
            ->assertForbidden();
        $this->actingAs($reader)
            ->deleteJson('/api/v1/admin/rbac/roles/'.Str::uuid())
            ->assertForbidden();
    }

    #[Test]
    public function authorization_is_decided_before_the_entity_is_resolved(): void
    {
        // Regression: route model binding used to run first, so an unknown id
        // answered 404 and let an unauthorized caller probe which ids exist.
        $role = Role::factory()->create();

        $this->actingAs(User::factory()->create())
            ->deleteJson('/api/v1/admin/rbac/roles/'.Str::uuid())
            ->assertForbidden();

        $this->actingAs(User::factory()->create())
            ->deleteJson("/api/v1/admin/rbac/roles/{$role->id}")
            ->assertForbidden();
    }

    #[Test]
    public function a_denial_is_logged_without_the_payload(): void
    {
        Log::spy();

        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/v1/admin/rbac/roles', ['name' => 'support'])
            ->assertForbidden();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'rbac.access_denied'
            && $context['actorId'] === $user->id
            && $context['permission'] === 'rbac.admin'
            && $context['action'] === 'create'
            && $context['status'] === 403
            && ! array_key_exists('name', $context));
    }
}
