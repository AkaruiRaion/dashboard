<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmergencyTaskSeeder extends Seeder
{
    public function run(): void
    {
        $legacy = Schema::hasColumn('emergency_tasks', 'source');
        $records = json_decode(file_get_contents(database_path('seeders/emergency-tasks-2026-10.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($records as $record) {
            DB::table('emergency_tasks')->insertOrIgnore([
                'source_key' => 'prototype:'.$record['id'], 'number' => $record['number'], 'issue_date' => $record['date'],
                'recipient' => $record['recipient'], 'owner' => $record['owner'] ?? null, 'summary' => $record['short'],
                'description' => $record['full'], 'reason' => $record['reason'] ?? null, 'due_date' => $record['due'] ?? null,
                'due_text' => $record['dueText'] ?? null, 'initial_state' => $record['state'], 'preliminary' => $record['preliminary'],
                'positions' => json_encode($record['positions'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ...($legacy ? ['source' => 'Прототип'] : []),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
