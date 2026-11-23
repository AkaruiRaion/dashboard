<?php

namespace Database\Factories\DataEntry;

use App\Models\DataEntry\SafetyEvent;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SafetyEvent> */
class SafetyEventFactory extends Factory
{
    protected $model = SafetyEvent::class;

    public function definition(): array
    {
        return [
            'report_id' => DataEntryReport::factory()->state(['assignment_id' => DataEntryAssignment::factory()->state(['form_key' => 'safety_events'])]),
            'position' => 0, 'event_number' => fake()->numerify('OT-####'), 'event_date' => fake()->date(),
            'description' => fake()->sentence(),
        ];
    }
}
