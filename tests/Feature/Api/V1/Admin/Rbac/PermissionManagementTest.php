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
class PermissionManagementTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->rbacAdmin();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'users.read',
            'actions' => ['read', 'export'],
        ], $overrides);
    }

    #[Test]
    public function it_creates_a_permission_with_a_field_policy(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/rbac/permissions', $this->payload([
            'readableFields' => ['id', 'email'],
            'writableFields' => ['status'],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.name', 'users.read')
            ->assertJsonPath('data.actions', ['read', 'export'])
            ->assertJsonPath('data.readableFields', ['id', 'email'])
            ->assertJsonPath('data.writableFields', ['status']);
    }

    #[Test]
    public function a_field_policy_is_optional_and_defaults_to_deny(): void
    {
        // Spec 02 section 2: "fields not explicitly allowed are omitted".
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/permissions', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.readableFields', [])
            ->assertJsonPath('data.writableFields', []);
    }

    #[Test]
    public function an_empty_action_list_is_a_bad_request(): void
    {
        // Section 5: "Invalid action arrays". A permission with no actions
        // would make every grant on it meaningless.
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/permissions', $this->payload(['actions' => []]))
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_PAYLOAD');
    }

    #[Test]
    public function a_malformed_action_is_a_bad_request(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/permissions', $this->payload(['actions' => ['read', 'DROP TABLE']]))
            ->assertStatus(400)
            ->assertJsonStructure(['error' => ['details' => ['actions.1']]]);
    }

    #[Test]
    public function a_duplicate_action_is_a_bad_request(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/permissions', $this->payload(['actions' => ['read', 'read']]))
            ->assertStatus(400);
    }

    #[Test]
    public function an_invalid_field_policy_is_a_bad_request(): void
    {
        // Section 5 names an "invalid field policy" explicitly; field names
        // have to look like model attributes (section 6 allowlists).
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/permissions', $this->payload(['readableFields' => ['users.password']]))
            ->assertStatus(400)
            ->assertJsonStructure(['error' => ['details' => ['readableFields.0']]]);
    }

    #[Test]
    public function a_duplicate_name_is_a_conflict(): void
    {
        $this->permission('users.read', ['read']);

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/rbac/permissions', $this->payload())
            ->assertConflict()
            ->assertJsonPath('error.code', 'PERMISSION_NAME_TAKEN');
    }

    #[Test]
    public function it_replaces_a_permission_on_update(): void
    {
        $permission = $this->permission('users.read', ['read', 'export'], ['id', 'email']);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/rbac/permissions/{$permission->id}", [
                'name' => 'users.read',
                'actions' => ['read'],
            ])
            ->assertOk()
            ->assertJsonPath('data.actions', ['read'])
            // An omitted field policy resets it to deny-all.
            ->assertJsonPath('data.readableFields', []);
    }

    #[Test]
    public function narrowing_a_permission_immediately_narrows_its_grants(): void
    {
        // The grant is unrestricted, so it follows the permission's own list
        // without ever being rewritten.
        $permission = $this->permission('users.read', ['read', 'export']);
        $role = Role::factory()->create();
        $this->grant($role, $permission);
        $reader = $this->userWithRole($role);

        $this->assertTrue($reader->can('users.read', ['export']));

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/rbac/permissions/{$permission->id}", [
                'name' => 'users.read',
                'actions' => ['read'],
            ])
            ->assertOk();

        $this->assertFalse($reader->can('users.read', ['export']));
        $this->assertTrue($reader->can('users.read', ['read']));
    }

    #[Test]
    public function it_refuses_to_delete_a_permission_that_still_has_grants(): void
    {
        $permission = $this->permission('users.read', ['read']);
        $this->grant(Role::factory()->create(), $permission);

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/rbac/permissions/{$permission->id}")
            ->assertConflict()
            ->assertJsonPath('error.code', 'PERMISSION_IN_USE');

        $this->assertDatabaseHas('permissions', ['id' => $permission->id]);
    }

    #[Test]
    public function it_deletes_an_ungranted_permission(): void
    {
        $permission = $this->permission('users.read', ['read']);

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/rbac/permissions/{$permission->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('permissions', ['id' => $permission->id]);
    }

    #[Test]
    public function an_unknown_permission_is_not_found(): void
    {
        $this->actingAs($this->admin)
            ->deleteJson('/api/v1/admin/rbac/permissions/'.Str::uuid())
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function it_lists_permissions(): void
    {
        $this->permission('users.read', ['read']);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/rbac/permissions')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'actions', 'readableFields', 'writableFields']]]);

        // The administration permission the fixture created is in there too.
        $this->assertSame(2, Permission::query()->count());
    }
}
