<?php

declare(strict_types=1);

use Database\Seeders\EmergencyTaskSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (config('dashboard.load_prototype_data')) {
            (new EmergencyTaskSeeder)->run();
        }
    }

    public function down(): void
    {
        DB::table('emergency_tasks')->whereIn('source_key', [
            'prototype:az:115', 'prototype:az:116', 'prototype:az:117', 'prototype:az:138', 'prototype:az:139',
            'prototype:az:140', 'prototype:az:141', 'prototype:az:142', 'prototype:az:143',
        ])->delete();
    }
};
