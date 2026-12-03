<?php

namespace App\Services\Rbac;

use App\Exceptions\ResourceConflictException;
use App\Models\Permission;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Permission management (spec 02 section 3.2).
 *
 * Narrowing a permission's action list does not rewrite the grants that
 * referenced the removed actions: PolicySnapshot intersects every grant with
 * the permission's current list, so a removed action stops being allowed on
 * the next policy reload and the grant keeps whatever is still defined. That
 * is the fail-closed direction, and it keeps this a single-row write.
 */
class PermissionManager extends PolicyMutator
{
    /**
     * @return Collection<int, Permission>
     */
    public function list(): Collection
    {
        return Permission::query()->orderBy('name')->get();
    }

    /**
     * @param  array{name: string, actions: list<string>, readableFields?: list<string>|null, writableFields?: list<string>|null}  $attributes
     */
    public function create(array $attributes): Permission
    {
        $this->guardNameIsFree($attributes['name']);

        return $this->mutate('permission.create', 'permission', function () use ($attributes): Permission {
            try {
                return Permission::query()->create($this->toColumns($attributes));
            } catch (UniqueConstraintViolationException) {
                throw ResourceConflictException::permissionNameTaken();
            }
        });
    }

    /**
     * @param  array{name: string, actions: list<string>, readableFields?: list<string>|null, writableFields?: list<string>|null}  $attributes
     */
    public function update(Permission $permission, array $attributes): Permission
    {
        $this->guardNameIsFree($attributes['name'], $permission->getKey());

        return $this->mutate('permission.update', 'permission', function () use ($permission, $attributes): Permission {
            try {
                $permission->fill($this->toColumns($attributes))->save();
            } catch (UniqueConstraintViolationException) {
                throw ResourceConflictException::permissionNameTaken();
            }

            return $permission->refresh();
        }, (string) $permission->getKey());
    }

    /**
     * Spec 02 section 3.2: "reject deletion while grants remain".
     */
    public function delete(Permission $permission): void
    {
        if ($permission->grants()->exists()) {
            throw ResourceConflictException::permissionInUse();
        }

        $this->mutate('permission.delete', 'permission', function () use ($permission): Permission {
            try {
                $permission->delete();
            } catch (QueryException) {
                throw ResourceConflictException::permissionInUse();
            }

            return $permission;
        }, (string) $permission->getKey());
    }

    /**
     * The payload is camelCase (spec 02 section 3.2); the columns are not.
     *
     * A field policy that is absent and one that is empty both mean "deny
     * every field" (section 2), so they are stored identically.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function toColumns(array $attributes): array
    {
        return [
            'name' => $attributes['name'],
            'actions' => array_values($attributes['actions']),
            'readable_fields' => array_values($attributes['readableFields'] ?? []),
            'writable_fields' => array_values($attributes['writableFields'] ?? []),
        ];
    }

    private function guardNameIsFree(string $name, ?string $exceptId = null): void
    {
        $exists = Permission::query()
            ->where('name', $name)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($exists) {
            throw ResourceConflictException::permissionNameTaken();
        }
    }
}
