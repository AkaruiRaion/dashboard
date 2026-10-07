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
        $forms = [
            'attendance_daily', 'production_plan', 'daily_output_plan', 'daily_output',
            'shift_output', 'shift_output_pdo', 'engine_tests', 'packaging', 'quality_daily',
            'labor_monthly', 'labor_daily', 'equipment_daily', 'equipment_daily_division',
            'emergency_daily', 'material_resource',
        ];
        DB::transaction(function () use ($forms): void {
            $legacy = DB::table('data_entry_assignments')->whereNotIn('form_key', $forms)->pluck('id');
            DB::table('data_entry_reports')->whereIn('assignment_id', $legacy)->delete();
            DB::table('data_entry_assignments')->whereIn('id', $legacy)->delete();
        });
        Schema::dropIfExists('data_entry_attachments');
        Schema::dropIfExists('data_entry_rows');
        Schema::table('data_entry_reports', function (Blueprint $table): void {
            $table->dropColumn(['values', 'note']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Удалённые старые формы и тестовые данные восстановить откатом нельзя.');
    }
};
