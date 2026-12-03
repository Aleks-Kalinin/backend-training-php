<?php

namespace Database\Factories;

use App\Models\Grant;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Grant>
 */
class GrantFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'role_id' => Role::factory(),
            'permission_id' => Permission::factory(),
            // Null means "every action the permission defines".
            'actions' => null,
        ];
    }

    /**
     * @param  list<string>  $actions
     */
    public function limitedTo(array $actions): static
    {
        return $this->state(fn (array $attributes) => ['actions' => $actions]);
    }
}
