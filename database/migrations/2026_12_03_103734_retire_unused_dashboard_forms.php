<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $keys = [
            'production_plan',
            'daily_output_plan',
            'daily_output',
            'shift_output',
            'shift_output_pdo',
            'engine_tests',
            'packaging',
            'quality_daily',
            'labor_monthly',
            'labor_daily',
            'equipment_daily',
            'equipment_daily_division',
            'emergency_daily',
            'material_resource',
            'injury_free_days',
        ];
        DB::transaction(function () use ($keys): void {
            $assignments = DB::table('data_entry_assignments')->whereIn('form_key', $keys)->select('id');
            if (DB::table('form_versions')->whereIn('assignment_id', $assignments)->exists()) {
                throw new RuntimeException('Обнаружены опубликованные версии устаревших форм. Проверьте историю перед удалением.');
            }
            $affected = DB::table('daily_report_requirements')->whereIn('assignment_id', $assignments)->distinct()->pluck('daily_report_id');
            DB::table('daily_report_requirements')->whereIn('assignment_id', $assignments)->delete();
            foreach ($affected as $id) {
                $count = DB::table('daily_report_requirements')->where('daily_report_id', $id)->count();
                DB::table('daily_reports')->where('id', $id)->update(['expected_forms' => $count]);
            }
            DB::table('data_entry_reports')->whereIn('assignment_id', $assignments)->delete();
            DB::table('data_entry_assignments')->whereIn('form_key', $keys)->delete();
        });
        foreach ([
            'entry_production_plan_items',
            'entry_daily_output_plans',
            'entry_daily_outputs',
            'entry_shift_outputs',
            'entry_shift_outputs_pdo',
            'entry_engine_tests',
            'entry_packaging',
            'entry_quality_defects',
            'entry_quality_removals',
            'entry_acceptance_stoppages',
            'entry_engine_withdrawals',
            'entry_quality_measures',
            'entry_labor_monthly_plans',
            'entry_labor_daily',
            'entry_equipment_daily',
            'entry_equipment_divisions',
            'entry_emergency_summaries',
            'entry_material_resources',
            'entry_injury_free_days',
            'selector_facts',
            'selector_reports',
            'selector_meetings',
            'selector_archives',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasColumn('divisions', 'shift_has_repair')) {
            Schema::table('divisions', fn (Blueprint $table) => $table->dropColumn('shift_has_repair'));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Удалённые тестовые данные невозможно восстановить откатом.');
    }
};
