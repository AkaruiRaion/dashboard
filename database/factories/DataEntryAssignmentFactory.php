<?php

namespace Database\Factories;

use App\Models\DataEntryAssignment;
use App\Models\Division;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataEntryAssignment>
 */
class DataEntryAssignmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'division_id' => static fn (): int => Division::query()->create(['name' => fake()->unique()->company()])->id,
            'form_key' => 'attendance_daily',
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['is_active' => false]);
    }
}
