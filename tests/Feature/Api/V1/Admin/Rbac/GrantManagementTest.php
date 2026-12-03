<?php

namespace Tests\Feature\Api\V1\Admin\Rbac;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/**
 * Spec: specs-php/02-rbac/spec.md sections 2, 3.2 and 5.
 */
class GrantManagementTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    private User $admin;

    private Role $role;

    private Permission $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->rbacAdmin();
        $this->role = Role::factory()->create(['name' => 'support']);
        $this->target = $this->permission('users.read', ['read', 'export']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'roleId' => $this->role->id,
            'permissionId' => $this->target->id,
        ], $overrides);
    }

    #[Test]
    public function it_creates_an_unrestricted_grant(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/grants', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.roleId', $this->role->id)
            ->assertJsonPath('data.permissionId', $this->target->id)
            // Empty means "every action the permission defines" (section 2).
            ->assertJsonPath('data.actions', []);

        $holder = $this->userWithRole($this->role);
        $this->assertTrue($holder->can('users.read', ['export']));
    }

    #[Test]
    public function it_creates_a_narrowed_grant(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/grants', $this->payload(['actions' => ['read']]))
            ->assertCreated()
            ->assertJsonPath('data.actions', ['read']);

        $holder = $this->userWithRole($this->role);
        $this->assertTrue($holder->can('users.read', ['read']));
        $this->assertFalse($holder->can('users.read', ['export']));
    }

    #[Test]
    public function a_grant_cannot_widen_its_permission(): void
    {
        // Section 5: "Invalid action arrays". Only the permission row knows
        // which actions exist, so validation alone cannot catch this.
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/grants', $this->payload(['actions' => ['read', 'delete']]))
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_PAYLOAD')
            ->assertJsonStructure(['error' => ['details' => ['actions']]]);

        // Only the administration grant from the fixture exists.
        $this->assertDatabaseCount('grants', 1);
    }

    #[Test]
    public function a_second_grant_for_the_same_pair_is_a_conflict(): void
    {
        $this->grant($this->role, $this->target, ['read']);

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/grants', $this->payload(['actions' => ['export']]))
            ->assertConflict()
            ->assertJsonPath('error.code', 'GRANT_ALREADY_EXISTS');
    }

    #[Test]
    public function an_unknown_role_or_permission_is_not_found(): void
    {
        // Spec 02 section 5 reserves 404 for a target entity that does not
        // exist, and a grant names two of them.
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/grants', $this->payload(['roleId' => (string) Str::uuid()]))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/grants', $this->payload(['permissionId' => (string) Str::uuid()]))
            ->assertNotFound();
    }

    #[Test]
    public function a_malformed_reference_is_a_bad_request(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/grants', $this->payload(['roleId' => 'not-a-uuid']))
            ->assertStatus(400)
            ->assertJsonStructure(['error' => ['details' => ['roleId']]]);
    }

    #[Test]
    public function it_updates_a_grant(): void
    {
        $grant = $this->grant($this->role, $this->target, ['read']);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/rbac/grants/{$grant->id}", $this->payload(['actions' => ['export']]))
            ->assertOk()
            ->assertJsonPath('data.actions', ['export']);

        $holder = $this->userWithRole($this->role);
        $this->assertFalse($holder->can('users.read', ['read']));
        $this->assertTrue($holder->can('users.read', ['export']));
    }

    #[Test]
    public function moving_a_grant_onto_an_existing_pair_is_a_conflict(): void
    {
        $other = Role::factory()->create(['name' => 'auditor']);
        $this->grant($other, $this->target);
        $grant = $this->grant($this->role, $this->target);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/rbac/grants/{$grant->id}", $this->payload(['roleId' => $other->id]))
            ->assertConflict()
            ->assertJsonPath('error.code', 'GRANT_ALREADY_EXISTS');
    }

    #[Test]
    public function revoking_a_grant_takes_effect_immediately(): void
    {
        // Spec 02 section 1: dynamic, with no application restart.
        $grant = $this->grant($this->role, $this->target);
        $holder = $this->userWithRole($this->role);

        $this->assertTrue($holder->can('users.read', ['read']));

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/rbac/grants/{$grant->id}")
            ->assertNoContent();

        $this->assertFalse($holder->can('users.read', ['read']));
        $this->assertDatabaseMissing('grants', ['id' => $grant->id]);
    }

    #[Test]
    public function an_unknown_grant_is_not_found(): void
    {
        $this->actingAs($this->admin)
            ->deleteJson('/api/v1/admin/rbac/grants/'.Str::uuid())
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function it_lists_grants_with_their_names(): void
    {
        $this->grant($this->role, $this->target);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/rbac/grants')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'roleId', 'permissionId', 'actions', 'roleName', 'permissionName']],
            ]);

        $this->assertDatabaseCount('grants', 2);
    }
}
