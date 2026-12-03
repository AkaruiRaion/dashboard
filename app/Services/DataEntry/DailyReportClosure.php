<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryRevision;
use App\Models\Division;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyReportClosure
{
    public function __construct(private DailyReportPublication $publication, private ReportWindowLock $windows) {}

    /** @return Generator<int, array{int,string,CarbonImmutable}> */
    public function due(CarbonImmutable $now): Generator
    {
        $launch = config('data_entry.launch_date');
        if (! $launch) {
            return;
        }
        $now = $now->timezone(ReportingCalendar::ZONE);
        $through = $now->lt($now->setTime(9, 1)) ? $now->subDay() : $now;
        $days = DB::table('enterprise_calendar_days')->where('working', true)
            ->whereBetween('date', [$launch, $through->toDateString()])->orderBy('date')->pluck('date');
        if ($days->count() < 2) {
            return;
        }
        $following = array_combine($days->slice(0, -1)->all(), $days->slice(1)->all());
        $divisions = DataEntryAssignment::query()->forDailyReport()->where('is_active', true)->whereIn('form_key', array_keys(config('data_entry.forms')))
            ->groupBy('division_id')->select('division_id')->selectRaw('MIN(created_at) AS first_assignment')->get();
        foreach ($divisions as $division) {
            $first = CarbonImmutable::parse($division->first_assignment, config('app.timezone'))->timezone(ReportingCalendar::ZONE)->toDateString();
            $pending = DB::table('enterprise_calendar_days as day')->where('day.working', true)
                ->where('day.date', '>=', max($launch, $first))->where('day.date', '<', $days->last())
                ->whereNotExists(fn ($q) => $q->from('daily_reports as d')->whereColumn('d.report_date', 'day.date')
                    ->where('d.division_id', $division->division_id)->whereNotNull('d.closed_at'))
                ->orderBy('day.date')->pluck('day.date');
            foreach ($pending as $date) {
                yield [$division->division_id, $date, CarbonImmutable::parse($following[$date], ReportingCalendar::ZONE)->setTime(9, 0)];
            }
        }
    }

    public function close(int $divisionId, string $date, CarbonImmutable $cutoff): bool
    {
        return $this->windows->closeIfIdle($divisionId, $date, $cutoff,
            fn (): bool => DB::transaction(fn (): bool => $this->finalize($divisionId, $date, $cutoff), 3));
    }

    private function finalize(int $divisionId, string $date, CarbonImmutable $cutoff): bool
    {
        $division = Division::query()->whereKey($divisionId)->lock(DB::getDriverName() === 'mysql' ? 'for update skip locked' : true)->first();
        if (! $division) {
            return false;
        }
        $key = ['division_id' => $divisionId, 'report_date' => $date];
        $day = DB::table('daily_reports')->where($key)->first();
        if ($day?->closed_at !== null) {
            return false;
        }
        $assignments = DataEntryAssignment::query()->forDailyReport()->where('division_id', $divisionId)->where('is_active', true)
            ->whereIn('form_key', array_keys(config('data_entry.forms')))
            ->where('created_at', '<', CarbonImmutable::parse($date, ReportingCalendar::ZONE)->addDay()->timezone(config('app.timezone')))
            ->get();
        if ($assignments->isEmpty()) {
            return false;
        }
        $id = $day?->id ?? DB::table('daily_reports')->insertGetId($key);
        $version = DB::table('daily_report_versions')->where('daily_report_id', $id)->max('id');
        if ($version !== null) {
            $status = 'completed';
            $required = DB::table('published_report_forms as p')->join('form_versions as f', 'f.id', '=', 'p.form_version_id')
                ->where('p.daily_report_version_id', $version)->pluck('f.form_key', 'f.assignment_id');
            $eligible = $required->count();
        } else {
            $required = $assignments->pluck('form_key', 'id');
            $forms = $this->eligibleDraftForms($assignments, $date);
            $status = $forms === null ? 'overdue' : 'incomplete';
            $eligible = count($forms ?? []);
            if ($forms !== null) {
                $this->publication->createVersion($id, $division->name, $forms, null);
            }
        }
        DB::table('daily_report_requirements')->insert($required->map(fn (string $key, int $assignment): array => [
            'daily_report_id' => $id, 'assignment_id' => $assignment, 'form_key' => $key,
        ])->values()->all());
        DB::table('daily_reports')->where('id', $id)->update([
            'closure_status' => $status, 'closed_at' => now(), 'cutoff_at' => $cutoff->utc(), 'division_name' => $division->name,
            'eligible_forms' => $eligible, 'expected_forms' => $required->count(),
            'attendance_required' => $required->contains('attendance_daily'),
        ]);

        return true;
    }

    /** @param Collection<int,DataEntryAssignment> $assignments
     * @return list<int>|null Null means that no form was saved for the reporting date.
     */
    private function eligibleDraftForms(Collection $assignments, string $date): ?array
    {
        $latest = DB::table('data_entry_revisions as rev')->join('data_entry_reports as r', 'r.id', '=', 'rev.report_id')
            ->where('rev.reporting_date', $date)->whereIn('r.assignment_id', $assignments->modelKeys())
            ->groupBy('r.assignment_id')->selectRaw('r.assignment_id, MAX(rev.id) as revision_id')->pluck('revision_id', 'assignment_id');
        if ($latest->isEmpty()) {
            return null;
        }
        $revisions = DataEntryRevision::query()->whereKey($latest->values()->all())->get()->keyBy('id');
        $forms = [];
        foreach ($assignments as $assignment) {
            if (! $latest->has($assignment->id)) {
                continue;
            }
            try {
                $forms[] = $this->publication->freezeForm($assignment, $revisions->get($latest[$assignment->id]), $date);
            } catch (ValidationException) {
                // An incomplete form contributes no rows to the publication.
            }
        }

        return $forms;
    }
}
