<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_attendance', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('plan')->nullable();
            $table->unsignedInteger('actual')->nullable();
            $table->unsignedInteger('unexcused')->nullable();
        });

        Schema::create('entry_production_plan_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->foreignId('product_division_id')->nullable()->constrained('product_divisions')->restrictOnDelete();
            $table->foreignId('product_type_id')->nullable()->constrained('product_types')->restrictOnDelete();
            $table->string('identifier')->nullable();
            $table->string('kind')->nullable();
            $table->unsignedInteger('plan')->nullable();
            $table->unsignedInteger('fact')->nullable();
            $table->date('assembly_start')->nullable();
            $table->date('assembly_end')->nullable();
            $table->date('testing_start')->nullable();
            $table->date('testing_end')->nullable();
            $table->date('shipment_date')->nullable();
            $table->date('actual_shipment_date')->nullable();
        });

        Schema::create('entry_daily_outputs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('positions_plan')->nullable();
            $table->unsignedInteger('positions_fact')->nullable();
            $table->decimal('hours_plan', 18, 3)->nullable();
            $table->decimal('hours_fact', 18, 3)->nullable();
        });

        Schema::create('entry_shift_outputs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->string('shift')->nullable();
            $table->unsignedInteger('new_plan')->nullable();
            $table->unsignedInteger('new_fact')->nullable();
            $table->unsignedInteger('repair_plan')->nullable();
            $table->unsignedInteger('repair_fact')->nullable();
            $table->unsignedInteger('transport_plan')->nullable();
            $table->unsignedInteger('transport_fact')->nullable();
            $table->unsignedInteger('deviations')->nullable();
            $table->text('reason')->nullable();
            $table->string('responsible')->nullable();
            $table->unsignedInteger('equipment_total')->nullable();
            $table->unsignedInteger('equipment_repair')->nullable();
            $table->unsignedInteger('equipment_idle')->nullable();
            $table->text('measures')->nullable();
            $table->unsignedInteger('defects')->nullable();
        });

        Schema::create('entry_engine_tests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->string('engine_number')->nullable();
            $table->unsignedInteger('plan')->nullable();
            $table->unsignedInteger('fact')->nullable();
            $table->string('state')->nullable();
            $table->text('removal_reason')->nullable();
            $table->string('responsible')->nullable();
            $table->text('measures')->nullable();
            $table->date('deadline')->nullable();
        });

        Schema::create('entry_packaging', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->string('project')->nullable();
            $table->string('station')->nullable();
            $table->unsignedInteger('plan')->nullable();
            $table->unsignedInteger('fact')->nullable();
            $table->unsignedInteger('total')->nullable();
            $table->unsignedInteger('remaining')->nullable();
        });

        Schema::create('entry_quality_defects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->string('designation')->nullable();
            $table->string('name')->nullable();
            $table->unsignedInteger('quantity')->nullable();
        });

        Schema::create('entry_quality_removals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->string('engine_number')->nullable();
            $table->date('removed_at')->nullable();
            $table->text('reason')->nullable();
        });

        Schema::create('entry_acceptance_stoppages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->text('reason')->nullable();
            $table->string('initiator')->nullable();
        });

        Schema::create('entry_engine_withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->string('engine_number')->nullable();
            $table->date('stopped_at')->nullable();
            $table->decimal('operating_hours', 18, 3)->nullable();
            $table->text('reason')->nullable();
        });

        Schema::create('entry_quality_measures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->unsignedInteger('unfulfilled')->nullable();
        });

        Schema::create('entry_labor_monthly_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->decimal('planned_hours', 18, 3)->nullable();
            $table->unsignedInteger('working_days')->nullable();
        });

        Schema::create('entry_labor_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->decimal('planned_hours', 18, 3)->nullable();
            $table->decimal('actual_hours', 18, 3)->nullable();
            $table->unsignedInteger('elapsed_working_days')->nullable();
            $table->text('reason')->nullable();
        });

        Schema::create('entry_equipment_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('total')->nullable();
            $table->unsignedInteger('planned_repair')->nullable();
            $table->unsignedInteger('unplanned_repair')->nullable();
        });

        Schema::create('entry_emergency_summaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->foreignId('issuer_division_id')->nullable()->constrained('divisions')->restrictOnDelete();
            $table->unsignedInteger('quantity')->nullable();
            $table->string('state')->nullable();
            $table->date('deadline')->nullable();
            $table->string('manager')->nullable();
        });

        $replacements = [
            'attendance' => [
                'attendance_daily',
            ],
            'production' => [
                'production_plan',
                'daily_output',
                'shift_output',
            ],
            'availability' => [
                'shift_output',
            ],
            'trials' => [
                'engine_tests',
                'packaging',
            ],
            'quality' => [
                'quality_daily',
            ],
            'nomenclature' => [
                'labor_monthly',
                'labor_daily',
            ],
            'equipment' => [
                'equipment_daily',
            ],
            'emergency' => [
                'emergency_daily',
            ],
        ];

        DB::table('data_entry_assignments')->where('is_active', true)
            ->orderBy('id')->get()->each(function (object $assignment) use ($replacements): void {
                foreach ($replacements[$assignment->form_key] ?? [] as $key) {
                    $this->assign((int) $assignment->division_id, $key);
                }
            });

        foreach (DB::table('divisions')->get(['id', 'name']) as $division) {
            if (preg_match('/(?:цех|^ц[.\\s]|^уч[.\\s]|^иц$|гпа)/iu', trim($division->name))) {
                foreach (['attendance_daily', 'production_plan', 'daily_output', 'shift_output', 'quality_daily', 'labor_monthly', 'labor_daily', 'equipment_daily', 'emergency_daily'] as $key) {
                    $this->assign((int) $division->id, $key);
                }
                if (preg_match('/(?:гпа|415|420)/iu', $division->name)) {
                    foreach (['engine_tests', 'packaging'] as $key) {
                        $this->assign((int) $division->id, $key);
                    }
                }
            }
        }
    }

    private function assign(int $divisionId, string $key): void
    {
        DB::table('data_entry_assignments')->insertOrIgnore([
            'division_id' => $divisionId, 'form_key' => $key, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $keys = [
            'attendance_daily',
            'production_plan',
            'daily_output',
            'shift_output',
            'engine_tests',
            'packaging',
            'quality_daily',
            'labor_monthly',
            'labor_daily',
            'equipment_daily',
            'emergency_daily',
        ];
        $assignmentIds = DB::table('data_entry_assignments')->whereIn('form_key', $keys)->pluck('id');
        if (DB::table('data_entry_reports')->whereIn('assignment_id', $assignmentIds)->exists()) {
            throw new RuntimeException('Нельзя удалить таблицы заполненных форм. Сначала сохраните и перенесите отчёты.');
        }

        Schema::dropIfExists('entry_emergency_summaries');
        Schema::dropIfExists('entry_equipment_daily');
        Schema::dropIfExists('entry_labor_daily');
        Schema::dropIfExists('entry_labor_monthly_plans');
        Schema::dropIfExists('entry_quality_measures');
        Schema::dropIfExists('entry_engine_withdrawals');
        Schema::dropIfExists('entry_acceptance_stoppages');
        Schema::dropIfExists('entry_quality_removals');
        Schema::dropIfExists('entry_quality_defects');
        Schema::dropIfExists('entry_packaging');
        Schema::dropIfExists('entry_engine_tests');
        Schema::dropIfExists('entry_shift_outputs');
        Schema::dropIfExists('entry_daily_outputs');
        Schema::dropIfExists('entry_production_plan_items');
        Schema::dropIfExists('entry_attendance');
        DB::table('data_entry_assignments')->whereIn('id', $assignmentIds)->delete();
    }
};
