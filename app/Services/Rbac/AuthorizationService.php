<?php

namespace App\Services\Rbac;

use App\Exceptions\Rbac\PolicyUnavailableException;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;

/**
 * The access check (spec 02 section 3.1).
 *
 * This is the only authorization entry point the rest of the application uses.
 * It deliberately knows nothing about sessions or cookies: section 3.1 forbids
 * putting RBAC policy logic inside session authentication.
 *
 * Account status (active, blocked, deleted) is NOT checked here. That is the
 * session guard's job under spec 04 section 2.2, and keeping it there is what
 * stops the two concerns from drifting into each other.
 */
class AuthorizationService
{
    public function __construct(private readonly PolicyCache $cache) {}

    /**
     * May this user perform `$action` on `$permission`?
     *
     * A null action asks whether the user holds the permission at all. An
     * unauthenticated caller, an unknown permission, or an unreadable policy
     * all deny: the check fails closed (section 4).
     */
    public function allows(?Authenticatable $user, string $permission, ?string $action = null): bool
    {
        if ($user === null) {
            return false;
        }

        try {
            return $this->cache->snapshot()->allows(
                $this->roleIdsFor($user),
                $permission,
                $action,
            );
        } catch (PolicyUnavailableException $e) {
            $this->logFailClosed($user, $permission, $action, $e);

            return false;
        }
    }

    public function denies(?Authenticatable $user, string $permission, ?string $action = null): bool
    {
        return ! $this->allows($user, $permission, $action);
    }

    /**
     * Fields this user may read through `$permission` (spec 02 section 2).
     *
     * Default deny: the callers in specs 05 and 08 treat the returned list as
     * the complete set and omit everything else.
     *
     * @return list<string>
     */
    public function readableFields(?Authenticatable $user, string $permission, ?string $action = null): array
    {
        return $this->fields($user, $permission, $action, readable: true);
    }

    /**
     * Fields this user may write through `$permission` (spec 02 section 2).
     *
     * @return list<string>
     */
    public function writableFields(?Authenticatable $user, string $permission, ?string $action = null): array
    {
        return $this->fields($user, $permission, $action, readable: false);
    }

    /**
     * The ability bridge used by Gate (see App\Providers\AppServiceProvider).
     *
     * Returns null - "not mine, carry on" - unless the ability names a
     * permission this policy actually defines, so ordinary Gates and model
     * policies registered by other features keep working untouched. Route
     * protection does not come through here: the `permission` middleware
     * denies an unknown permission outright.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function resolveAbility(?Authenticatable $user, string $ability, array $arguments = []): ?bool
    {
        try {
            if (! $this->cache->snapshot()->definesPermission($ability)) {
                return null;
            }
        } catch (PolicyUnavailableException $e) {
            $this->logFailClosed($user, $ability, null, $e);

            return false;
        }

        $action = $arguments[0] ?? null;

        return $this->allows($user, $ability, is_string($action) ? $action : null);
    }

    /**
     * @return list<string>
     *
     * @throws PolicyUnavailableException
     */
    public function roleIdsFor(Authenticatable $user): array
    {
        return $this->cache->roleIdsFor((string) $user->getAuthIdentifier());
    }

    /**
     * Publish a policy change. Called by the management services once their
     * transaction has committed (spec 02 section 4).
     */
    public function invalidate(): bool
    {
        return $this->cache->invalidate();
    }

    /**
     * @return list<string>
     */
    private function fields(?Authenticatable $user, string $permission, ?string $action, bool $readable): array
    {
        if ($user === null) {
            return [];
        }

        try {
            $snapshot = $this->cache->snapshot();
            $roleIds = $this->roleIdsFor($user);

            return $readable
                ? $snapshot->readableFields($roleIds, $permission, $action)
                : $snapshot->writableFields($roleIds, $permission, $action);
        } catch (PolicyUnavailableException $e) {
            $this->logFailClosed($user, $permission, $action, $e);

            return [];
        }
    }

    private function logFailClosed(?Authenticatable $user, string $permission, ?string $action, PolicyUnavailableException $e): void
    {
        Log::error('rbac.policy_unavailable', [
            'actorId' => $user instanceof User ? $user->id : null,
            'permission' => $permission,
            'action' => $action,
            'outcome' => 'DENIED_FAIL_CLOSED',
            'reason' => $e->getMessage(),
        ]);
    }
}
