<?php

namespace Database\Factories;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataEntryReport>
 */
class DataEntryReportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'assignment_id' => DataEntryAssignment::factory(),
            'report_date' => today(),
            'status' => DataEntryReport::STATUS_DRAFT,
            'values' => [],
            'no_events' => [],
            'version' => 1,
        ];
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DataEntryReport::STATUS_COMPLETED,
            'values' => ['plan' => 10, 'actual' => 10, 'unexcused' => 0],
            'completed_at' => now(),
        ]);
    }
}
