<?php

namespace Tests\Unit\Rbac;

use App\Services\Rbac\PolicySnapshot;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec: specs-php/02-rbac/spec.md sections 2 and 3.1.
 *
 * The access check on its own - no database, no cache, no HTTP.
 */
class PolicySnapshotTest extends TestCase
{
    private function snapshot(): PolicySnapshot
    {
        return new PolicySnapshot(
            permissions: [
                'users.read' => [
                    'actions' => ['read', 'export'],
                    'readable' => ['id', 'email'],
                    'writable' => [],
                ],
                'users.update' => [
                    'actions' => ['update'],
                    'readable' => ['id'],
                    'writable' => ['name'],
                ],
            ],
            grants: [
                // Unrestricted: every action users.read defines.
                'role-all' => ['users.read' => []],
                // Narrowed to one action.
                'role-read' => ['users.read' => ['read']],
                // Points at an action the permission no longer defines.
                'role-stale' => ['users.read' => ['delete']],
            ],
        );
    }

    #[Test]
    public function an_empty_grant_action_list_allows_every_action_the_permission_defines(): void
    {
        $snapshot = $this->snapshot();

        $this->assertTrue($snapshot->allows(['role-all'], 'users.read', 'read'));
        $this->assertTrue($snapshot->allows(['role-all'], 'users.read', 'export'));
    }

    #[Test]
    public function a_narrowed_grant_allows_only_the_listed_actions(): void
    {
        $snapshot = $this->snapshot();

        $this->assertTrue($snapshot->allows(['role-read'], 'users.read', 'read'));
        $this->assertFalse($snapshot->allows(['role-read'], 'users.read', 'export'));
    }

    #[Test]
    public function an_action_the_permission_no_longer_defines_is_denied(): void
    {
        // The permission's own list is the outer bound, so narrowing a
        // permission takes effect without rewriting any of its grants.
        $snapshot = $this->snapshot();

        $this->assertFalse($snapshot->allows(['role-stale'], 'users.read', 'delete'));
        $this->assertFalse($snapshot->allows(['role-all'], 'users.read', 'delete'));
    }

    #[Test]
    public function roles_combine(): void
    {
        $this->assertTrue($this->snapshot()->allows(['role-stale', 'role-read'], 'users.read', 'read'));
    }

    #[Test]
    public function an_unknown_permission_is_denied(): void
    {
        $snapshot = $this->snapshot();

        $this->assertFalse($snapshot->allows(['role-all'], 'users.nope', 'read'));
        $this->assertFalse($snapshot->allows(['role-all'], 'users.nope'));
        $this->assertFalse($snapshot->definesPermission('users.nope'));
    }

    #[Test]
    public function a_role_without_a_grant_is_denied(): void
    {
        $snapshot = $this->snapshot();

        $this->assertFalse($snapshot->allows(['role-read'], 'users.update', 'update'));
        $this->assertFalse($snapshot->allows([], 'users.read', 'read'));
    }

    #[Test]
    public function a_null_action_asks_only_whether_the_permission_is_held(): void
    {
        $snapshot = $this->snapshot();

        $this->assertTrue($snapshot->allows(['role-read'], 'users.read'));
        // Every granted action has since been removed from the permission.
        $this->assertFalse($snapshot->allows(['role-stale'], 'users.read'));
    }

    #[Test]
    public function field_policies_are_default_deny(): void
    {
        $snapshot = $this->snapshot();

        $this->assertSame(['id', 'email'], $snapshot->readableFields(['role-read'], 'users.read'));
        $this->assertSame([], $snapshot->writableFields(['role-read'], 'users.read'));

        // No grant at all: nothing readable, nothing writable.
        $this->assertSame([], $snapshot->readableFields(['role-read'], 'users.update'));
        $this->assertSame([], $snapshot->writableFields(['role-read'], 'users.update'));
    }

    #[Test]
    public function field_policies_respect_the_requested_action(): void
    {
        $snapshot = $this->snapshot();

        $this->assertSame(['id', 'email'], $snapshot->readableFields(['role-read'], 'users.read', 'read'));
        $this->assertSame([], $snapshot->readableFields(['role-read'], 'users.read', 'export'));
    }

    #[Test]
    public function an_empty_policy_denies_everything(): void
    {
        $this->assertFalse(PolicySnapshot::empty()->allows(['any-role'], 'users.read', 'read'));
    }
}
