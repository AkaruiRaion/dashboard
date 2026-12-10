<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\EquipmentDivision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EquipmentDivision>
 */
class EquipmentDivisionFactory extends Factory
{
    /** @return array{number: string, short_name: string} */
    public function definition(): array
    {
        return [
            'number' => fake()->unique()->numerify('9#####'),
            'short_name' => fake()->word(),
        ];
    }
}
