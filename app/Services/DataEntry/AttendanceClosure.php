<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceClosure
{
    public function __construct(
        private readonly ReportWindowLock $windows,
        private readonly DailyReportPublication $publication,
    ) {}

    public function closeDue(): int
    {
        $launch = config('data_entry.launch_date');
        if (! $launch) {
            return 0;
        }

        $now = CarbonImmutable::now(ReportingCalendar::ZONE);
        $days = DB::table('enterprise_calendar_days')->where('working', true)
            ->whereBetween('date', [$launch, $now->toDateString()])->orderBy('date')->pluck('date');
        if ($days->count() < 2) {
            return 0;
        }

        $assignments = DataEntryAssignment::query()->where('form_key', 'attendance_daily')->where('is_active', true)
            ->get(['id', 'division_id', 'created_at']);
        if ($assignments->isEmpty()) {
            return 0;
        }

        $closed = DB::table('daily_reports')->whereBetween('report_date', [$days->first(), $days->last()])
            ->whereIn('division_id', $assignments->pluck('division_id'))->whereNotNull('closed_at')
            ->get(['division_id', 'report_date'])->keyBy(fn (object $report): string => $report->division_id.'.'.$report->report_date);
        $assignments = $assignments->map(fn (DataEntryAssignment $assignment): array => [
            'id' => $assignment->id,
            'division' => $assignment->division_id,
            'first_day' => $assignment->created_at->timezone(ReportingCalendar::ZONE)->toDateString(),
        ]);

        $count = 0;
        foreach ($days->sliding(2) as $pair) {
            [$date, $next] = $pair->values()->all();
            $cutoff = CarbonImmutable::parse($next, ReportingCalendar::ZONE)->setTime(ReportingCalendar::CUTOFF_HOUR, 0);
            if ($now->lt($cutoff->addMinute())) {
                break;
            }
            foreach ($assignments as $assignment) {
                if ($date < $assignment['first_day'] || $closed->has($assignment['division'].'.'.$date)) {
                    continue;
                }
                if ($this->windows->closeIfIdle($assignment['division'], $date, $cutoff,
                    fn (): bool => $this->close($assignment['id'], $assignment['division'], $date, $cutoff))) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function close(int $assignmentId, int $divisionId, string $date, CarbonImmutable $cutoff): bool
    {
        return DB::transaction(function () use ($assignmentId, $divisionId, $date, $cutoff): bool {
            $division = Division::query()->lockForUpdate()->findOrFail($divisionId);
            $assignment = DataEntryAssignment::query()->lockForUpdate()->findOrFail($assignmentId);
            if (! $assignment->is_active) {
                return false;
            }
            $assignment->setRelation('division', $division);

            $key = ['division_id' => $divisionId, 'report_date' => $date];
            $daily = DB::table('daily_reports')->where($key)->first();
            if ($daily?->closed_at !== null) {
                return false;
            }
            $dailyId = $daily->id ?? DB::table('daily_reports')->insertGetId($key);
            $formVersion = $this->publication->currentForms($dailyId)->get($assignmentId);
            $status = $formVersion === null ? $this->publishDraft($assignment, $date)
                : (DB::table('entry_attendance')->where('form_version_id', $formVersion)->exists() ? 'completed' : 'incomplete');

            DB::table('daily_reports')->where('id', $dailyId)->update([
                'closure_status' => $status, 'cutoff_at' => $cutoff->utc(), 'closed_at' => now(),
                'division_name' => $division->name, 'attendance_required' => true,
                'expected_forms' => 1, 'eligible_forms' => (int) ($status === 'completed'),
            ]);
            DB::table('daily_report_requirements')->insert([
                'daily_report_id' => $dailyId, 'assignment_id' => $assignmentId, 'form_key' => $assignment->form_key,
            ]);

            return true;
        }, 3);
    }

    private function publishDraft(DataEntryAssignment $assignment, string $date): string
    {
        $report = $assignment->reports()->whereDate('report_date', $date)->first();
        if ($report === null) {
            return 'overdue';
        }
        $revision = $report->revisions()->where('status', DataEntryReport::STATUS_COMPLETED)->first()
            ?? $report->revisions()->first();
        if ($revision === null) {
            return 'incomplete';
        }

        try {
            DB::transaction(function () use ($assignment, $report, $revision, $date): void {
                if ($revision->status === DataEntryReport::STATUS_DRAFT) {
                    $revision = $report->revisions()->create([
                        'version' => $report->version + 1, 'status' => DataEntryReport::STATUS_COMPLETED,
                        'snapshot' => $revision->snapshot, 'reporting_date' => $date,
                    ]);
                    $report->update([
                        'version' => $revision->version, 'status' => $revision->status, 'completed_at' => now(),
                    ]);
                }
                $this->publication->publishForm($assignment, $revision, $date);
            });
        } catch (ValidationException) {
            return 'incomplete';
        }

        return 'completed';
    }
}
