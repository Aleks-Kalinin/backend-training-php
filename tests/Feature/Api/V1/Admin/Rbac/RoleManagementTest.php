<?php

namespace Tests\Feature\Api\V1\Admin\Rbac;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/**
 * Spec: specs-php/02-rbac/spec.md sections 3.2, 5 and 6.
 */
class RoleManagementTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->rbacAdmin();
    }

    #[Test]
    public function it_lists_roles_by_name(): void
    {
        Role::factory()->create(['name' => 'support']);
        Role::factory()->create(['name' => 'auditor']);

        $response = $this->actingAs($this->admin)->getJson('/api/v1/admin/rbac/roles');

        $response->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'description', 'createdAt', 'updatedAt']]]);

        $names = collect($response->json('data'))->pluck('name');
        $this->assertTrue($names->search('auditor') < $names->search('support'));
    }

    #[Test]
    public function it_creates_a_role(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/rbac/roles', [
            'name' => 'support',
            'description' => 'Reads user profiles.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'support')
            ->assertJsonPath('data.description', 'Reads user profiles.');

        $this->assertDatabaseHas('roles', ['name' => 'support']);
    }

    #[Test]
    public function the_server_assigns_the_id(): void
    {
        // Spec 02 section 3.2: "clients MUST NOT choose or change entity IDs".
        $chosen = (string) Str::uuid();

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/roles', ['id' => $chosen, 'name' => 'support'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_PAYLOAD')
            ->assertJsonStructure(['error' => ['details' => ['id']]]);

        $this->assertDatabaseMissing('roles', ['id' => $chosen]);
    }

    #[Test]
    public function an_invalid_name_is_a_bad_request(): void
    {
        // Section 5 answers a rejected payload with 400, not the 422 that the
        // rest of the API returns for field validation.
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/roles', ['name' => 'Support Team!'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_PAYLOAD')
            ->assertJsonStructure(['error' => ['details' => ['name']]]);
    }

    #[Test]
    public function a_duplicate_name_is_a_conflict(): void
    {
        Role::factory()->create(['name' => 'support']);

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/roles', ['name' => 'support'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'ROLE_NAME_TAKEN');
    }

    #[Test]
    public function it_updates_a_role(): void
    {
        $role = Role::factory()->create(['name' => 'support', 'description' => 'old']);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/rbac/roles/{$role->id}", ['name' => 'support.tier1'])
            ->assertOk()
            ->assertJsonPath('data.name', 'support.tier1')
            // A full replacement, so an omitted description is cleared.
            ->assertJsonPath('data.description', null);
    }

    #[Test]
    public function a_role_may_keep_its_own_name_on_update(): void
    {
        $role = Role::factory()->create(['name' => 'support']);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/rbac/roles/{$role->id}", ['name' => 'support', 'description' => 'new'])
            ->assertOk()
            ->assertJsonPath('data.description', 'new');
    }

    #[Test]
    public function renaming_onto_another_role_is_a_conflict(): void
    {
        Role::factory()->create(['name' => 'auditor']);
        $role = Role::factory()->create(['name' => 'support']);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/rbac/roles/{$role->id}", ['name' => 'auditor'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'ROLE_NAME_TAKEN');
    }

    #[Test]
    public function an_unknown_role_is_not_found(): void
    {
        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/rbac/roles/'.Str::uuid(), ['name' => 'support'])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function it_deletes_an_unused_role(): void
    {
        $role = Role::factory()->create();

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/rbac/roles/{$role->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    #[Test]
    public function it_refuses_to_delete_a_role_that_still_has_grants(): void
    {
        $role = Role::factory()->create();
        $this->grant($role, $this->permission('users.read', ['read']));

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/rbac/roles/{$role->id}")
            ->assertConflict()
            ->assertJsonPath('error.code', 'ROLE_IN_USE');

        $this->assertDatabaseHas('roles', ['id' => $role->id]);
    }

    #[Test]
    public function it_refuses_to_delete_a_role_that_is_still_assigned(): void
    {
        $role = Role::factory()->create();
        $this->userWithRole($role);

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/rbac/roles/{$role->id}")
            ->assertConflict()
            ->assertJsonPath('error.code', 'ROLE_IN_USE');
    }

    #[Test]
    public function a_mutation_is_audited_with_its_cache_outcome(): void
    {
        // Spec 02 section 6: actor, operation, target, status, invalidation.
        Log::spy();

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/roles', ['name' => 'support'])
            ->assertCreated();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'rbac.policy_changed'
            && $context['actorId'] === $this->admin->id
            && $context['operation'] === 'role.create'
            && $context['targetType'] === 'role'
            && $context['targetId'] !== null
            && $context['status'] === 'OK'
            && $context['cacheInvalidation'] === 'OK'
            && ! array_key_exists('name', $context));
    }
}
