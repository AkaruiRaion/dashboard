<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (DB::table('emergency_task_drafts')->get() as $draft) {
                $assignment = DB::table('data_entry_assignments')->where(['division_id' => $draft->division_id, 'form_key' => 'emergency_updates'])->value('id');
                if (! $assignment) {
                    $assignment = DB::table('data_entry_assignments')->insertGetId(['division_id' => $draft->division_id, 'form_key' => 'emergency_updates',
                        'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
                }
                $report = DB::table('data_entry_reports')->where('assignment_id', $assignment)->whereDate('report_date', $draft->report_date)->first();
                $version = ($report->version ?? 0) + 1;
                $state = ['status' => 'draft', 'version' => $version, 'updated_at' => now(), 'completed_at' => null];
                if ($report) {
                    DB::table('data_entry_reports')->where('id', $report->id)->update($state);
                    $id = $report->id;
                } else {
                    $id = DB::table('data_entry_reports')->insertGetId([...$state, 'created_at' => now(), 'assignment_id' => $assignment, 'report_date' => $draft->report_date]);
                }
                DB::table('data_entry_revisions')->insert(['report_id' => $id, 'version' => $version, 'status' => 'draft',
                    'snapshot' => json_encode(['registered_tasks' => json_decode($draft->tasks, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR),
                    'reporting_date' => $draft->report_date, 'created_at' => now()]);
            }
        });
        Schema::drop('emergency_task_drafts');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('emergency_task_drafts', function (Blueprint $table): void {
            $table->foreignId('division_id')->constrained()->cascadeOnDelete();
            $table->date('report_date');
            $table->uuid('revision');
            $table->json('tasks');
            $table->primary(['division_id', 'report_date']);
        });
        $drafts = DB::table('data_entry_reports as r')->join('data_entry_assignments as a', 'a.id', '=', 'r.assignment_id')
            ->join('data_entry_revisions as v', fn ($join) => $join->on('v.report_id', '=', 'r.id')->on('v.version', '=', 'r.version'))
            ->where('a.form_key', 'emergency_updates')->where('r.status', 'draft')->get(['a.division_id', 'r.report_date', 'v.snapshot']);
        foreach ($drafts as $draft) {
            $rows = json_decode($draft->snapshot, true, flags: JSON_THROW_ON_ERROR)['registered_tasks'] ?? null;
            if ($rows !== null) {
                DB::table('emergency_task_drafts')->insert(['division_id' => $draft->division_id, 'report_date' => $draft->report_date,
                    'tasks' => json_encode($rows, JSON_THROW_ON_ERROR), 'revision' => (string) Str::uuid()]);
            }
        }
    }
};
