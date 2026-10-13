<?php

namespace Database\Factories\DataEntry;

use App\Models\DataEntry\InjuryFreeEntry;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InjuryFreeEntry> */
class InjuryFreeEntryFactory extends Factory
{
    protected $model = InjuryFreeEntry::class;

    public function definition(): array
    {
        return [
            'report_id' => DataEntryReport::factory()->completed()->state([
                'assignment_id' => DataEntryAssignment::factory()->state(['form_key' => 'injury_free_days']),
            ]),
            'days' => fake()->numberBetween(0, 365),
        ];
    }
}
