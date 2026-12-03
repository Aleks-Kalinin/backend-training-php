<?php

namespace App\Services\Rbac;

use Illuminate\Support\Facades\DB;

/**
 * The only place that reads authorization policy out of PostgreSQL.
 *
 * Spec 02 section 4: PostgreSQL is the source of truth and "a cache
 * miss/reload must read committed database state", so every read here is a
 * plain query, outside any mutation transaction.
 */
class PolicyRepository
{
    /**
     * The whole policy graph in two queries.
     *
     * It is small by nature - roles and permissions are administrative
     * records, not user data - so paging it would buy nothing and would make
     * the snapshot non-atomic.
     */
    public function load(): PolicySnapshot
    {
        $permissions = [];
        $idToName = [];

        foreach (DB::table('permissions')->get(['id', 'name', 'actions', 'readable_fields', 'writable_fields']) as $row) {
            $idToName[$row->id] = $row->name;

            $permissions[$row->name] = [
                'actions' => $this->decodeList($row->actions),
                'readable' => $this->decodeList($row->readable_fields),
                'writable' => $this->decodeList($row->writable_fields),
            ];
        }

        $grants = [];

        foreach (DB::table('grants')->get(['role_id', 'permission_id', 'actions']) as $row) {
            $name = $idToName[$row->permission_id] ?? null;

            if ($name === null) {
                // Only reachable if a permission row vanished between the two
                // queries; a grant with no permission grants nothing.
                continue;
            }

            $grants[$row->role_id][$name] = $this->decodeList($row->actions);
        }

        return new PolicySnapshot($permissions, $grants);
    }

    /**
     * The roles assigned to one user.
     *
     * @return list<string>
     */
    public function roleIdsFor(string $userId): array
    {
        return DB::table('user_roles')
            ->where('user_id', $userId)
            ->orderBy('role_id')
            ->pluck('role_id')
            ->all();
    }

    /**
     * Query builder rows carry the raw JSON column, not an Eloquent cast.
     *
     * @return list<string>
     */
    private function decodeList(mixed $value): array
    {
        if (is_array($value)) {
            $decoded = $value;
        } elseif (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
        } else {
            $decoded = [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, 'is_string'));
    }
}
