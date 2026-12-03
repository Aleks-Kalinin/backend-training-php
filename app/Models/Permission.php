<?php

namespace App\Models;

use Database\Factories\PermissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec: specs-php/02-rbac/spec.md section 2.
 *
 * `actions` is the full set this permission defines. `readable_fields` and
 * `writable_fields` are the field-level policy that specs 05, 06 and 08 will
 * consume; both default to deny, so NULL and [] mean the same thing.
 */
#[Fillable(['name', 'actions', 'readable_fields', 'writable_fields'])]
class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actions' => 'array',
            'readable_fields' => 'array',
            'writable_fields' => 'array',
        ];
    }

    /**
     * @return HasMany<Grant, $this>
     */
    public function grants(): HasMany
    {
        return $this->hasMany(Grant::class);
    }

    /**
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'grants')->withTimestamps();
    }
}
