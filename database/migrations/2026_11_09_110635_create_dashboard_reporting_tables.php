<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ENTRY_TABLES = [
        'entry_attendance', 'entry_production_plan_items', 'entry_daily_output_plans', 'entry_daily_outputs',
        'entry_shift_outputs', 'entry_shift_outputs_pdo', 'entry_engine_tests', 'entry_packaging',
        'entry_quality_defects', 'entry_quality_removals', 'entry_acceptance_stoppages', 'entry_engine_withdrawals',
        'entry_quality_measures', 'entry_labor_monthly_plans', 'entry_labor_daily', 'entry_equipment_daily',
        'entry_equipment_divisions', 'entry_emergency_summaries', 'entry_material_resources', 'entry_injury_free_days',
    ];

    public function up(): void
    {
        Schema::create('enterprise_calendar_days', function (Blueprint $table): void {
            $table->date('date')->primary();
            $table->boolean('working');
        });
        Schema::create('dashboard_section_grants', function (Blueprint $table): void {
            $table->foreignId('division_id')->constrained()->cascadeOnDelete();
            $table->string('section', 40);
            $table->primary(['division_id', 'section']);
        });
        Schema::create('daily_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('division_id')->constrained()->restrictOnDelete();
            $table->date('report_date')->index();
            $table->unique(['division_id', 'report_date']);
        });
        Schema::create('daily_report_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('daily_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('published_by')->constrained('moonshine_users')->restrictOnDelete();
            $table->string('division_name');
            $table->timestamp('published_at');
        });
        Schema::create('form_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')->unique()->constrained('data_entry_revisions')->restrictOnDelete();
            $table->foreignId('assignment_id')->constrained('data_entry_assignments')->restrictOnDelete();
            $table->string('form_key');
        });
        Schema::create('published_report_forms', function (Blueprint $table): void {
            $table->foreignId('daily_report_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('form_version_id')->constrained()->restrictOnDelete();
            $table->primary(['daily_report_version_id', 'form_version_id']);
        });

        foreach (self::ENTRY_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedBigInteger('report_id')->nullable()->change();
                $table->foreignId('form_version_id')->nullable()->constrained()->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('daily_report_versions')->exists()) {
            throw new RuntimeException('Откат удалит опубликованные отчёты. Используйте корректирующую миграцию.');
        }
        foreach (self::ENTRY_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('form_version_id');
                $table->unsignedBigInteger('report_id')->nullable(false)->change();
            });
        }
        foreach (['published_report_forms', 'form_versions', 'daily_report_versions', 'daily_reports', 'dashboard_section_grants', 'enterprise_calendar_days'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
