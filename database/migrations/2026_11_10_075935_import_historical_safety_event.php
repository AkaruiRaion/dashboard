<?php

declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        $event = require database_path('seeders/safety-event-prototype.php');
        DB::table('entry_safety_events')->insert($event + [
            'historical_division_id' => DB::table('divisions')->where('name', $event['historical_division'])->value('id'),
        ]);
    }

    public function down(): void
    {
        DB::table('entry_safety_events')->where('historical_source', 'safety:source-2')->delete();
    }
};
