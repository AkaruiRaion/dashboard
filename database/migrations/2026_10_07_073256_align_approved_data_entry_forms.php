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
        Schema::table('divisions', function (Blueprint $table): void {
            $table->boolean('shift_has_repair')->default(true);
        });
        DB::table('divisions')->whereIn('name', ['ГПА', 'Производство ГПА'])->update(['shift_has_repair' => false]);

        foreach (['entry_quality_defects', 'entry_acceptance_stoppages', 'entry_quality_measures', 'entry_equipment_daily'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('nomen_division_id')->nullable()->constrained('nomen_divisions')->restrictOnDelete();
            });
        }
        Schema::create('entry_daily_output_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('positions_plan')->nullable();
            $table->decimal('hours_plan', 18, 3)->nullable();
        });
        Schema::create('entry_shift_outputs_pdo', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->string('shift')->nullable();
            foreach (['plan', 'fact', 'deviation', 'correction'] as $column) {
                $table->unsignedInteger($column)->nullable();
            }
            $table->text('reason')->nullable();
            $table->date('correction_deadline')->nullable();
            $table->text('problematic_questions')->nullable();
            $table->date('work_date')->nullable();
            $table->text('with_whom_discussed')->nullable();
        });
        Schema::create('entry_equipment_divisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            foreach (['total', 'repair', 'idle'] as $column) {
                $table->unsignedInteger($column)->nullable();
            }
        });
        Schema::create('entry_material_resources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->index(['report_id', 'position']);
            $table->foreignId('nomen_division_id')->nullable()->constrained('nomen_divisions')->restrictOnDelete();
            $table->string('designation')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->string('material')->nullable();
            $table->unsignedInteger('deficit')->nullable();
        });

        DB::transaction(function (): void {
            $this->splitOutputPlans();
            $this->copyMonthlyEquipment();
        });
    }

    private function splitOutputPlans(): void
    {
        foreach (DB::table('data_entry_assignments')->where('form_key', 'daily_output')->orderBy('id')->get() as $assignment) {
            DB::table('data_entry_assignments')->insertOrIgnore([
                'division_id' => $assignment->division_id, 'form_key' => 'daily_output_plan',
                'is_active' => $assignment->is_active, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $planAssignment = DB::table('data_entry_assignments')->where('division_id', $assignment->division_id)
                ->where('form_key', 'daily_output_plan')->value('id');
            $reports = DB::table('data_entry_reports')->where('assignment_id', $assignment->id)->orderBy('id')->get();
            foreach ($reports as $report) {
                $entry = DB::table('entry_daily_outputs')->where('report_id', $report->id)->first();
                if (! $entry || ($entry->positions_plan === null && $entry->hours_plan === null)) {
                    continue;
                }
                $values = ['positions_plan' => $entry->positions_plan, 'hours_plan' => $entry->hours_plan];
                $this->copyReport($report, (int) $planAssignment, $report->report_date, 'entry_daily_output_plans', $values,
                    $entry->positions_plan !== null && $entry->hours_plan !== null ? $report->status : 'draft');
            }
        }
    }

    private function copyMonthlyEquipment(): void
    {
        // Keep the original daily reports in the journal; copy the latest available day to the month.
        $reports = DB::table('data_entry_reports as r')->join('data_entry_assignments as a', 'a.id', '=', 'r.assignment_id')
            ->where('a.form_key', 'equipment_daily')->select('r.*')->orderByDesc('r.report_date')->get();
        foreach ($reports as $report) {
            $month = substr($report->report_date, 0, 7).'-01';
            $entry = DB::table('entry_equipment_daily')->where('report_id', $report->id)->first();
            if ($entry && $report->report_date !== $month) {
                $this->copyReport($report, (int) $report->assignment_id, $month, 'entry_equipment_daily', [
                    'total' => $entry->total, 'planned_repair' => $entry->planned_repair,
                    'unplanned_repair' => $entry->unplanned_repair, 'nomen_division_id' => null,
                ], 'draft');
            }
        }
    }

    private function copyReport(object $source, int $assignmentId, string $date, string $table, array $values, string $status): void
    {
        if (DB::table('data_entry_reports')->where('assignment_id', $assignmentId)->where('report_date', $date)->exists()) {
            return;
        }
        $id = DB::table('data_entry_reports')->insertGetId([
            'assignment_id' => $assignmentId, 'report_date' => $date, 'status' => $status,
            'version' => 1, 'created_by' => $source->created_by, 'updated_by' => $source->updated_by,
            'completed_at' => $status === 'completed' ? $source->completed_at : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table($table)->insert(['report_id' => $id, ...$values]);
        DB::table('data_entry_revisions')->insert([
            'report_id' => $id, 'version' => 1, 'status' => $status, 'user_id' => $source->updated_by,
            'snapshot' => json_encode(['values' => $values, 'rows' => [], 'no_events' => [], 'source_report_id' => $source->id], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        foreach (['entry_daily_output_plans', 'entry_shift_outputs_pdo', 'entry_equipment_divisions', 'entry_material_resources'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Откат удалит заполненные формы. Используйте корректирующую миграцию.');
            }
        }
        foreach (['entry_material_resources', 'entry_equipment_divisions', 'entry_shift_outputs_pdo', 'entry_daily_output_plans'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['entry_quality_defects', 'entry_acceptance_stoppages', 'entry_quality_measures', 'entry_equipment_daily'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('nomen_division_id');
            });
        }
        Schema::table('divisions', function (Blueprint $table): void {
            $table->dropColumn('shift_has_repair');
        });
    }
};
