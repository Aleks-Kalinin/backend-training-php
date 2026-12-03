<?php

namespace Database\Factories;

use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Names match config('rbac.patterns.role'): lowercase and dotted.
            'name' => Str::lower(fake()->unique()->word()).'.'.Str::lower(Str::random(6)),
            'description' => fake()->sentence(),
        ];
    }

    public function named(string $name): static
    {
        return $this->state(fn (array $attributes) => ['name' => $name]);
    }
}
