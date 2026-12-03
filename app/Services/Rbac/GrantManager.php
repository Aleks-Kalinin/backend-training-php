<?php

namespace App\Services\Rbac;

use App\Exceptions\InvalidPayloadException;
use App\Exceptions\ResourceConflictException;
use App\Models\Grant;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Grant management (spec 02 section 3.2).
 *
 * The role and permission a grant points at are resolved here rather than
 * validated with an `exists` rule, because spec 02 section 5 answers a missing
 * target entity with 404, and a validation rule would make it a 400.
 */
class GrantManager extends PolicyMutator
{
    /**
     * @return Collection<int, Grant>
     */
    public function list(): Collection
    {
        return Grant::query()
            ->with(['role:id,name', 'permission:id,name'])
            ->orderBy('role_id')
            ->orderBy('permission_id')
            ->get();
    }

    /**
     * @param  array{roleId: string, permissionId: string, actions?: list<string>|null}  $attributes
     */
    public function create(array $attributes): Grant
    {
        [$role, $permission, $actions] = $this->resolve($attributes);

        $this->guardPairIsFree($role, $permission);

        return $this->mutate('grant.create', 'grant', function () use ($role, $permission, $actions): Grant {
            try {
                return Grant::query()->create([
                    'role_id' => $role->getKey(),
                    'permission_id' => $permission->getKey(),
                    'actions' => $actions,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw ResourceConflictException::grantAlreadyExists();
            }
        });
    }

    /**
     * A grant may be repointed at another role or permission, so the payload
     * is the same as on create and the uniqueness of the pair is rechecked.
     *
     * @param  array{roleId: string, permissionId: string, actions?: list<string>|null}  $attributes
     */
    public function update(Grant $grant, array $attributes): Grant
    {
        [$role, $permission, $actions] = $this->resolve($attributes);

        $this->guardPairIsFree($role, $permission, $grant->getKey());

        return $this->mutate('grant.update', 'grant', function () use ($grant, $role, $permission, $actions): Grant {
            try {
                $grant->fill([
                    'role_id' => $role->getKey(),
                    'permission_id' => $permission->getKey(),
                    'actions' => $actions,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw ResourceConflictException::grantAlreadyExists();
            }

            return $grant->refresh();
        }, (string) $grant->getKey());
    }

    public function delete(Grant $grant): void
    {
        $this->mutate('grant.delete', 'grant', function () use ($grant): Grant {
            $grant->delete();

            return $grant;
        }, (string) $grant->getKey());
    }

    /**
     * @param  array{roleId: string, permissionId: string, actions?: list<string>|null}  $attributes
     * @return array{0: Role, 1: Permission, 2: list<string>}
     */
    private function resolve(array $attributes): array
    {
        // findOrFail -> ModelNotFoundException -> 404 (spec 02 section 5).
        $role = Role::query()->findOrFail($attributes['roleId']);
        $permission = Permission::query()->findOrFail($attributes['permissionId']);

        $actions = array_values($attributes['actions'] ?? []);

        // Section 2: a grant narrows a permission, it can never widen one. An
        // action list that tries to is an "invalid action array" - a 400 under
        // section 5, not a validation error, because only the permission row
        // knows which actions exist.
        $unknown = array_values(array_diff($actions, $permission->actions ?? []));

        if ($unknown !== []) {
            throw new InvalidPayloadException(
                ['actions' => ['The permission does not define: '.implode(', ', $unknown).'.']],
                'The requested actions are not defined by this permission.',
            );
        }

        return [$role, $permission, $actions];
    }

    private function guardPairIsFree(Role $role, Permission $permission, ?string $exceptId = null): void
    {
        $exists = Grant::query()
            ->where('role_id', $role->getKey())
            ->where('permission_id', $permission->getKey())
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($exists) {
            throw ResourceConflictException::grantAlreadyExists();
        }
    }
}
