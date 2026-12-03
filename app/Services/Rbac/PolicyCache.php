<?php

namespace App\Services\Rbac;

use App\Exceptions\Rbac\PolicyUnavailableException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The shared policy cache (spec 02 section 4).
 *
 * Invalidation is a version counter, not a delete. Every mutation increments
 * `rbac:policy:version` in the shared store; snapshots are stored under keys
 * that embed the version, so the moment the counter moves, every instance
 * misses and reloads. A plain `forget()` would race - an instance that read
 * the old key microseconds before the delete would still cache the stale value
 * locally - and the spec is explicit that invalidation must be visible across
 * all application instances. Superseded snapshots are never read again; they
 * simply expire on their TTL.
 */
class PolicyCache
{
    public function __construct(private readonly PolicyRepository $repository) {}

    /**
     * The current policy, from cache where possible.
     *
     * @throws PolicyUnavailableException when neither cache nor database can answer
     */
    public function snapshot(): PolicySnapshot
    {
        return $this->remember(
            $this->key('policy', (string) $this->version()),
            fn () => $this->repository->load(),
        );
    }

    /**
     * The roles assigned to one user, from cache where possible.
     *
     * Cached under the same version counter as the policy itself, because
     * section 4 requires invalidation after a user-role mutation too.
     *
     * @return list<string>
     *
     * @throws PolicyUnavailableException
     */
    public function roleIdsFor(string $userId): array
    {
        return $this->remember(
            $this->key('roles', (string) $this->version(), $userId),
            fn () => $this->repository->roleIdsFor($userId),
        );
    }

    /**
     * Publish a policy change to every instance.
     *
     * Returns false when the shared store refused the bump. The caller logs
     * that outcome (section 6); the write itself has already committed and
     * PostgreSQL remains the source of truth, so the worst case is that
     * instances keep serving the previous policy until the TTL expires.
     */
    public function invalidate(): bool
    {
        try {
            $store = $this->store();

            // add() seeds the counter when it is missing, increment() moves it
            // when it is not. Both are atomic in Redis.
            if (! $store->add($this->versionKey(), 1, null)) {
                $store->increment($this->versionKey());
            }

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * The current policy version, or 0 when the shared store cannot answer.
     *
     * Version 0 is a version like any other, so a cache outage degrades to
     * "read the database on every request" - slow, but correct - rather than
     * to a stale or empty policy.
     */
    public function version(): int
    {
        try {
            $store = $this->store();
            $store->add($this->versionKey(), 1, null);

            return (int) ($store->get($this->versionKey()) ?? 0);
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Read through the cache, fall back to the database, and only then give
     * up. Giving up is a denial upstream, never an empty policy.
     *
     * @template TValue
     *
     * @param  callable(): TValue  $load
     * @return TValue
     *
     * @throws PolicyUnavailableException
     */
    private function remember(string $key, callable $load): mixed
    {
        try {
            return $this->store()->remember($key, $this->ttl(), $load);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            // The cache is optional; the database is not.
            return $load();
        } catch (Throwable $e) {
            report($e);

            throw new PolicyUnavailableException('The authorization policy could not be loaded.', 0, $e);
        }
    }

    private function store(): CacheRepository
    {
        return Cache::store(config('rbac.cache.store'));
    }

    private function ttl(): int
    {
        return max(1, (int) config('rbac.cache.ttl', 300));
    }

    private function versionKey(): string
    {
        return $this->key('policy', 'version');
    }

    private function key(string ...$parts): string
    {
        return implode(':', [config('rbac.cache.prefix', 'rbac'), ...$parts]);
    }
}
