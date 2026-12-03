<?php

namespace App\Services\Rbac;

/**
 * An immutable, fully resolved copy of the authorization policy.
 *
 * Spec: specs-php/02-rbac/spec.md section 3.1. Everything an access check needs
 * is already in memory here, so a check never touches the database - and the
 * rule in section 3.1 can be unit-tested on its own, with no cache and no
 * database in the way.
 */
final readonly class PolicySnapshot
{
    /**
     * @param  array<string, array{actions: list<string>, readable: list<string>, writable: list<string>}>  $permissions  keyed by permission name
     * @param  array<string, array<string, list<string>>>  $grants  roleId => permissionName => granted actions ([] means "all the permission defines")
     */
    public function __construct(
        private array $permissions,
        private array $grants,
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * Decide one access check.
     *
     * A grant matches when it exists for one of the user's roles and its action
     * list is empty or contains the requested action (section 3.1). An empty
     * list means "all actions defined for the granted permission" (section 2),
     * so the permission's own list stays the outer bound: an action the
     * permission no longer defines is denied even by an unrestricted grant, and
     * an unknown permission is denied outright.
     *
     * A null action asks "any action at all", which is what route middleware
     * uses when a permission key is a capability rather than a verb.
     *
     * @param  list<string>  $roleIds
     */
    public function allows(array $roleIds, string $permission, ?string $action = null): bool
    {
        $defined = $this->permissions[$permission]['actions'] ?? null;

        if ($defined === null) {
            return false;
        }

        if ($action !== null && ! in_array($action, $defined, true)) {
            return false;
        }

        foreach ($roleIds as $roleId) {
            $granted = $this->grants[$roleId][$permission] ?? null;

            if ($granted === null) {
                continue;
            }

            // An unrestricted grant stands for the permission's own list, so
            // from here both cases are "which of $defined does this allow".
            $effective = $granted === []
                ? $defined
                : array_values(array_intersect($granted, $defined));

            if ($effective === []) {
                continue;
            }

            if ($action === null || in_array($action, $effective, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fields an administrative reader may see (spec 02 section 2).
     *
     * Default deny: no grant, or no allowlist on the permission, yields an
     * empty list, and the caller omits every field.
     *
     * @param  list<string>  $roleIds
     * @return list<string>
     */
    public function readableFields(array $roleIds, string $permission, ?string $action = null): array
    {
        return $this->fields($roleIds, $permission, $action, 'readable');
    }

    /**
     * Fields an administrative writer may modify (spec 02 section 2).
     *
     * @param  list<string>  $roleIds
     * @return list<string>
     */
    public function writableFields(array $roleIds, string $permission, ?string $action = null): array
    {
        return $this->fields($roleIds, $permission, $action, 'writable');
    }

    public function definesPermission(string $permission): bool
    {
        return isset($this->permissions[$permission]);
    }

    /**
     * @param  list<string>  $roleIds
     * @return list<string>
     */
    private function fields(array $roleIds, string $permission, ?string $action, string $kind): array
    {
        if (! $this->allows($roleIds, $permission, $action)) {
            return [];
        }

        return $this->permissions[$permission][$kind] ?? [];
    }
}
