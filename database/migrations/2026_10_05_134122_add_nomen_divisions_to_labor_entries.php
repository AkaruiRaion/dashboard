<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['entry_labor_monthly_plans', 'entry_labor_daily'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->foreignId('nomen_division_id')->nullable()->constrained('nomen_divisions')->restrictOnDelete();
                $table->unsignedInteger('position')->default(0);
                $table->index(['report_id', 'position'], $name.'_report_position_index');
            });
            Schema::table($name, function (Blueprint $table): void {
                $table->dropUnique(['report_id']);
            });
        }
        // Historical working-day values are retained, but no longer used by the forms.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['entry_labor_monthly_plans', 'entry_labor_daily'] as $name) {
            if (DB::table($name)->groupBy('report_id')->havingRaw('COUNT(*) > 1')->exists()) {
                throw new RuntimeException('Откат невозможен: отчёт содержит несколько подразделений. Используйте новую корректирующую миграцию.');
            }
        }
        foreach (['entry_labor_monthly_plans', 'entry_labor_daily'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->unique('report_id');
                $table->dropIndex($name.'_report_position_index');
                $table->dropConstrainedForeignId('nomen_division_id');
                $table->dropColumn('position');
            });
        }
    }
};
