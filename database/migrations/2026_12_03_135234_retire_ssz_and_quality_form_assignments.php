<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('data_entry_assignments')->whereIn('form_key', ['ssz_plan', 'ssz_fact', 'quality_act_link'])->update(['is_active' => false]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Restoring the catalogue does not reassign retired forms to departments.
    }
};
