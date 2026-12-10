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
        if (! Schema::hasTable('form_journal_record_history')) {
            Schema::create('form_journal_record_history', function (Blueprint $table): void {
                $table->id();
                $table->string('form_key', 50);
                $table->string('record_key', 280);
                $table->string('action', 16);
                $table->foreignId('author_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
                $table->string('author_name');
                $table->json('before');
                $table->json('after')->nullable();
                $table->timestamp('recorded_at');
                $table->index(['form_key', 'record_key', 'id'], 'form_journal_record_lookup');
            });
        }
        if (! Schema::hasTable('safety_event_journal_exclusions')) {
            Schema::create('safety_event_journal_exclusions', function (Blueprint $table): void {
                $table->foreignId('event_id')->primary()->constrained('entry_safety_events')->cascadeOnDelete();
                $table->unsignedBigInteger('report_id')->nullable();
                $table->string('journal_key', 32)->nullable();
                $table->index(['report_id', 'journal_key']);
            });
        }
        foreach (['entry_safety_events' => 'events', 'entry_fan_facts' => 'releases'] as $name => $formTable) {
            if (! Schema::hasColumn($name, 'journal_key')) {
                Schema::table($name, fn (Blueprint $table) => $table->string('journal_key', 32)->nullable());
            }
            DB::table($name.' as e')->join('form_versions as f', 'f.id', '=', 'e.form_version_id')
                ->join('data_entry_revisions as v', 'v.id', '=', 'f.revision_id')
                ->select('e.id', 'e.position', 'v.snapshot')->chunkById(200, function ($rows) use ($name, $formTable): void {
                    foreach ($rows as $row) {
                        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
                        $key = $snapshot['rows'][$formTable][$row->position]['_row_id'] ?? '-'.$row->id;
                        DB::table($name)->where('id', $row->id)->update(['journal_key' => (string) $key]);
                    }
                }, 'e.id', 'id');
        }

        foreach (['entry_attendance', 'entry_fan_facts'] as $name) {
            if (Schema::hasColumn($name, 'report_date')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table): void {
                $table->date('report_date')->nullable();
                $table->foreignId('division_id')->nullable()->constrained()->nullOnDelete();
                $table->string('source_label')->nullable();
                $table->index(['report_date', 'division_id']);
            });
        }
        foreach (['entry_attendance', 'entry_fan_facts', 'entry_safety_events', 'attendance_history_facts', 'emergency_tasks'] as $name) {
            if (Schema::hasColumn($name, 'deleted_at')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table): void {
                $table->softDeletes();
                $table->unsignedBigInteger('journal_revision')->default(0);
            });
        }
        if (DB::getDriverName() === 'mysql') {
            DB::table('emergency_tasks')->whereRaw("CAST(due_date AS CHAR) = '0000-00-00'")->update(['due_date' => null]);
        }
        if (! Schema::hasColumn('emergency_tasks', 'registration_report_id')) {
            Schema::table('emergency_tasks', fn (Blueprint $table) => $table->unsignedBigInteger('registration_report_id')->nullable());
        }
        if (! collect(Schema::getForeignKeys('emergency_tasks'))->contains('columns', ['registration_report_id'])) {
            Schema::table('emergency_tasks', fn (Blueprint $table) => $table->foreign('registration_report_id')->references('id')->on('data_entry_reports')->nullOnDelete());
        }
        if (! Schema::hasColumn('emergency_tasks', 'import_file')) {
            Schema::table('emergency_tasks', fn (Blueprint $table) => $table->string('import_file')->nullable());
        }
        if (! Schema::hasColumn('fan_schedule_rows', 'baseline_excluded_at')) {
            Schema::table('fan_schedule_rows', function (Blueprint $table): void {
                $table->timestamp('baseline_excluded_at')->nullable();
                $table->unsignedBigInteger('journal_revision')->default(0);
            });
        }
        if (! Schema::hasTable('emergency_task_import_keys')) {
            Schema::create('emergency_task_import_keys', function (Blueprint $table): void {
                $table->string('number', 100);
                $table->date('issue_date');
                $table->primary(['number', 'issue_date']);
            });
        }

        DB::table('data_entry_revisions as v')->join('data_entry_reports as r', 'r.id', '=', 'v.report_id')
            ->join('data_entry_assignments as a', 'a.id', '=', 'r.assignment_id')
            ->where('a.form_key', 'emergency_updates')->where('v.status', 'completed')
            ->select('v.id', 'v.report_id', 'v.snapshot')->chunkById(100, function ($revisions): void {
                foreach ($revisions as $revision) {
                    $tasks = json_decode($revision->snapshot, true, flags: JSON_THROW_ON_ERROR)['registered_tasks'] ?? [];
                    DB::table('emergency_tasks')->whereNull('registration_report_id')
                        ->whereIn('id', array_column($tasks, 'task_id'))->update(['registration_report_id' => $revision->report_id]);
                }
            }, 'v.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('emergency_task_import_keys');
        Schema::dropIfExists('safety_event_journal_exclusions');
        foreach (['entry_safety_events', 'entry_fan_facts'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('journal_key'));
        }
        Schema::table('fan_schedule_rows', fn (Blueprint $table) => $table->dropColumn(['baseline_excluded_at', 'journal_revision']));
        Schema::table('emergency_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('registration_report_id');
            $table->dropColumn('import_file');
        });
        foreach (['entry_attendance', 'entry_fan_facts', 'entry_safety_events', 'attendance_history_facts', 'emergency_tasks'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropSoftDeletes();
                $table->dropColumn('journal_revision');
            });
        }
        foreach (['entry_attendance', 'entry_fan_facts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['report_date', 'division_id']);
                $table->dropConstrainedForeignId('division_id');
                $table->dropColumn(['report_date', 'source_label']);
            });
        }
        Schema::dropIfExists('form_journal_record_history');
    }
};
