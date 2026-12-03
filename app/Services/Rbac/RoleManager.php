<?php

namespace App\Services\Rbac;

use App\Exceptions\ResourceConflictException;
use App\Models\Role;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Role management (spec 02 section 3.2).
 */
class RoleManager extends PolicyMutator
{
    /**
     * @return Collection<int, Role>
     */
    public function list(): Collection
    {
        return Role::query()->orderBy('name')->get();
    }

    /**
     * @param  array{name: string, description?: string|null}  $attributes
     */
    public function create(array $attributes): Role
    {
        $this->guardNameIsFree($attributes['name']);

        return $this->mutate('role.create', 'role', function () use ($attributes): Role {
            try {
                return Role::query()->create([
                    'name' => $attributes['name'],
                    'description' => $attributes['description'] ?? null,
                ]);
            } catch (UniqueConstraintViolationException) {
                // Two requests can both pass guardNameIsFree(); the unique
                // index is what actually decides (spec 02 section 4).
                throw ResourceConflictException::roleNameTaken();
            }
        });
    }

    /**
     * @param  array{name: string, description?: string|null}  $attributes
     */
    public function update(Role $role, array $attributes): Role
    {
        $this->guardNameIsFree($attributes['name'], $role->getKey());

        return $this->mutate('role.update', 'role', function () use ($role, $attributes): Role {
            try {
                $role->fill([
                    'name' => $attributes['name'],
                    'description' => $attributes['description'] ?? null,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw ResourceConflictException::roleNameTaken();
            }

            return $role->refresh();
        }, (string) $role->getKey());
    }

    /**
     * Spec 02 section 3.2: "reject deletion while grants or user assignments
     * remain", answered as a 409 (section 5).
     */
    public function delete(Role $role): void
    {
        if ($role->grants()->exists() || $role->users()->exists()) {
            throw ResourceConflictException::roleInUse();
        }

        $this->mutate('role.delete', 'role', function () use ($role): Role {
            try {
                $role->delete();
            } catch (QueryException) {
                // A grant or assignment created since the check above; the
                // foreign keys are restrictive, so the database says no.
                throw ResourceConflictException::roleInUse();
            }

            return $role;
        }, (string) $role->getKey());
    }

    private function guardNameIsFree(string $name, ?string $exceptId = null): void
    {
        $exists = Role::query()
            ->where('name', $name)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($exists) {
            throw ResourceConflictException::roleNameTaken();
        }
    }
}
