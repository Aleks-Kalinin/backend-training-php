<?php

namespace Database\Factories;

use App\Models\Permission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Permission>
 */
class PermissionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => Str::lower(fake()->unique()->word()).'.'.Str::lower(Str::random(6)),
            'actions' => ['read', 'write'],
            // Field policies default to deny (spec 02 section 2).
            'readable_fields' => null,
            'writable_fields' => null,
        ];
    }

    /**
     * @param  list<string>  $actions
     */
    public function withActions(array $actions): static
    {
        return $this->state(fn (array $attributes) => ['actions' => $actions]);
    }

    /**
     * @param  list<string>  $readable
     * @param  list<string>  $writable
     */
    public function withFields(array $readable = [], array $writable = []): static
    {
        return $this->state(fn (array $attributes) => [
            'readable_fields' => $readable,
            'writable_fields' => $writable,
        ]);
    }

    public function named(string $name): static
    {
        return $this->state(fn (array $attributes) => ['name' => $name]);
    }
}
