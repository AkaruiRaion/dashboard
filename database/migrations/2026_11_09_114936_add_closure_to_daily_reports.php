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
        Schema::table('daily_reports', function (Blueprint $table): void {
            $table->string('closure_status', 16)->nullable();
            $table->timestamp('cutoff_at')->nullable();
            $table->timestamp('closed_at')->nullable()->index();
            $table->string('division_name')->nullable();
            $table->unsignedInteger('expected_forms')->nullable();
            $table->unsignedInteger('eligible_forms')->nullable();
            $table->boolean('attendance_required')->nullable();
        });
        Schema::table('daily_report_versions', function (Blueprint $table): void {
            $table->unsignedBigInteger('published_by')->nullable()->change();
            $table->char('ingress_id', 32)->nullable()->unique();
        });
        Schema::table('data_entry_revisions', function (Blueprint $table): void {
            $table->date('reporting_date')->nullable()->index();
            $table->char('ingress_id', 32)->nullable()->unique();
        });

        // A legacy monthly row identifies a month, but cannot prove which day was confirmed.
        $dailyKeys = array_keys(array_filter(config('data_entry.forms'), fn (array $form): bool => $form['period'] !== 'month'));
        DB::table('data_entry_revisions')->whereIn('report_id', DB::table('data_entry_reports as r')
            ->join('data_entry_assignments as a', 'a.id', '=', 'r.assignment_id')->whereIn('a.form_key', $dailyKeys)->select('r.id'))
            ->update(['reporting_date' => DB::raw('(SELECT DATE(report_date) FROM data_entry_reports WHERE id = data_entry_revisions.report_id)')]);
    }

    public function down(): void
    {
        if (DB::table('daily_reports')->whereNotNull('closed_at')->exists()
            || DB::table('data_entry_revisions')->whereNotNull('reporting_date')->exists()) {
            throw new RuntimeException('Откат удалит историю подтверждения или закрытия отчётов.');
        }
        Schema::table('data_entry_revisions', function (Blueprint $table): void {
            $table->dropIndex(['reporting_date']);
            $table->dropUnique(['ingress_id']);
            $table->dropColumn(['reporting_date', 'ingress_id']);
        });
        Schema::table('daily_report_versions', function (Blueprint $table): void {
            $table->dropUnique(['ingress_id']);
            $table->dropColumn('ingress_id');
            $table->unsignedBigInteger('published_by')->nullable(false)->change();
        });
        Schema::table('daily_reports', function (Blueprint $table): void {
            $table->dropIndex(['closed_at']);
            $table->dropColumn(['closure_status', 'cutoff_at', 'closed_at', 'division_name', 'expected_forms', 'eligible_forms', 'attendance_required']);
        });
    }
};
