<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\EmergencyTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmergencyTask> */
class EmergencyTaskFactory extends Factory
{
    public function definition(): array
    {
        return ['number' => fake()->unique()->numerify('АЗ-#####'), 'issue_date' => '2026-11-26',
            'recipient' => 'Цех 10', 'summary' => 'Подготовить оборудование', 'description' => 'Подготовить оборудование к запуску.',
            'source' => 'Бумажный бланк аварийного задания', 'initial_state' => 'Нет сведений', 'positions' => []];
    }
}
