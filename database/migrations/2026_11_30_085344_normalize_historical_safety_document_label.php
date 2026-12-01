<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('entry_safety_events')->where('historical_source', 'safety:source-2')
            ->where('source_label', 'Акт Н-1 № 2 от 25.12.2025 · архив dashboard_v3_6')
            ->update(['source_label' => 'Акт Н-1 № 2 от 25.12.2025']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('entry_safety_events')->where('historical_source', 'safety:source-2')
            ->where('source_label', 'Акт Н-1 № 2 от 25.12.2025')
            ->update(['source_label' => 'Акт Н-1 № 2 от 25.12.2025 · архив dashboard_v3_6']);
    }
};
