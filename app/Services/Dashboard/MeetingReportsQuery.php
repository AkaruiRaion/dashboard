<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use App\Services\DataEntry\PublishedAttendance;
use App\Services\DataEntry\ReportingCalendar;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MeetingReportsQuery
{
    public function __construct(
        private readonly ReportingCalendar $calendar,
        private readonly PublishedAttendance $attendance,
        private readonly SszQuery $ssz,
        private readonly MeetingReportPublications $publications,
    ) {}

    /** @return array{sszDate:?string,cards:list<array>,divisionOptions:list<string>,roleOptions:list<string>,coverage:array} */
    public function forDate(string $meetingDate, ?string $selectedDivision, ?string $selectedRole): array
    {
        $participants = collect(config('meeting_reports.participants'));
        $selected = $participants->filter(fn (array $participant): bool => ($selectedDivision === null || $participant['division'] === $selectedDivision)
            && ($selectedRole === null || ($participant['role'] ?? null) === $selectedRole));
        $sszDate = $this->calendar->previousReportingDate($meetingDate);
        $attendance = $this->attendance->period($meetingDate, $meetingDate);
        $attendanceRows = $attendance['rows']->groupBy('division_id');
        $attendanceStatuses = collect($attendance['reportStatuses'])->keyBy('division_id');
        $divisions = DB::table('divisions')->get(['id', 'name'])->groupBy(fn (object $division): string => Division::dashboardName($division->name));

        $ssz = $this->ssz->period($sszDate, $sszDate);
        $cells = collect($ssz['cells'])->keyBy('unit');
        $sources = collect($ssz['records'])->groupBy('unit');
        $texts = $this->publications->current($meetingDate);
        $cards = [];
        foreach ($selected as $id => $participant) {
            $division = $divisions->get($participant['division'], collect());
            $divisionId = $division->count() === 1 ? $division->first()->id : null;
            $rows = $attendanceRows->get($divisionId, collect());
            $attendanceRow = $rows->count() === 1 ? $rows->first() : null;
            $attendanceStatus = match (true) {
                $division->count() > 1 || $rows->count() > 1 => 'conflict',
                $attendanceRow !== null && in_array(null, [$attendanceRow->plan, $attendanceRow->actual, $attendanceRow->unexcused], true) => 'incomplete',
                $attendanceRow !== null => 'complete',
                default => $attendanceStatuses->get($divisionId)['status'] ?? 'no_data',
            };

            $cards[] = [
                'id' => $id,
                'division' => $participant['division'],
                'role' => $participant['role'] ?? null,
                ...($texts->get($id) ?? ['theses' => null, 'fullText' => null, 'thesesSource' => null, 'fullTextSource' => null]),
                'attendance' => [
                    'status' => $attendanceStatus,
                    'plan' => $attendanceRow?->plan,
                    'fact' => $attendanceRow?->actual,
                    'unexcused' => $attendanceRow?->unexcused,
                    'percent' => $attendanceStatus === 'complete' ? $this->percent($attendanceRow->plan, $attendanceRow->actual) : null,
                    'source' => $attendanceRow?->division_name,
                ],
                'ssz' => $this->sszMetrics(array_unique($participant['ssz'] ?? []), $cells, $sources),
            ];
        }

        return [
            'sszDate' => $sszDate, 'cards' => $cards,
            'divisionOptions' => $participants->pluck('division')->unique()->values()->all(),
            'roleOptions' => $participants->pluck('role')->whereNotNull()->unique()->values()->all(),
            'coverage' => $this->coverage($participants, $texts),
        ];
    }

    /** @return array{expected:int,published:int,rows:list<array>} */
    private function coverage(Collection $participants, Collection $texts): array
    {
        $rows = $participants->map(function (array $participant, string $key) use ($texts): array {
            $text = $texts->get($key);
            $theses = $text['thesesSource'] ?? null;
            $fullText = $text['fullTextSource'] ?? null;
            $latest = ($theses['revision'] ?? 0) > ($fullText['revision'] ?? 0) ? $theses : $fullText;

            return [
                'id' => $key, 'division' => $participant['division'], 'role' => $participant['role'] ?? null,
                'published' => $latest !== null, 'publishedAt' => $latest['publishedAt'] ?? null, 'publisher' => $latest['publisher'] ?? null,
            ];
        });

        return ['expected' => $rows->count(), 'published' => $rows->where('published', true)->count(), 'rows' => $rows->values()->all()];
    }

    /** @param list<string> $units
     * @return array{status:string,plan:?float,fact:?float,percent:?float,rows:list<array>}
     */
    private function sszMetrics(array $units, Collection $cells, Collection $sources): array
    {
        $rows = [];
        foreach ($units as $unit) {
            if (SszWorkbook::excludesUnit($unit)) {
                continue;
            }
            $cell = $cells->get($unit);
            $plan = $cell['plan'] ?? null;
            $fact = $cell['fact'] ?? null;
            $rows[] = [
                'unit' => $unit,
                'plan' => $plan,
                'fact' => $fact,
                'percent' => SszQuery::completion($plan, $fact),
                'status' => match (true) {
                    $cell['conflict'] ?? false => 'conflict',
                    $cell === null => 'no_data',
                    $plan === null => 'missing_plan',
                    $fact === null => 'missing_fact',
                    default => 'complete',
                },
                'sources' => $sources->get($unit, collect())
                    ->map(fn (array $source): array => ['id' => $source['id'], 'file' => $source['file'], 'sheet' => $source['sheet'], 'row' => $source['row'],
                        ...(isset($source['revision']) ? ['revision' => $source['revision']] : [])])
                    ->all(),
            ];
        }

        $complete = $rows !== [] && ! collect($rows)->contains(fn (array $row): bool => $row['status'] !== 'complete');
        $plan = $complete ? round(array_sum(array_column($rows, 'plan')), 4) : null;
        $fact = $complete ? round(array_sum(array_column($rows, 'fact')), 4) : null;

        return [
            'status' => $rows === [] ? 'not_applicable' : ($complete ? 'complete' : 'incomplete'),
            'plan' => $plan,
            'fact' => $fact,
            'percent' => SszQuery::completion($plan, $fact),
            'rows' => $rows,
        ];
    }

    private function percent(int|float|null $plan, int|float|null $fact): ?float
    {
        return $plan > 0 && $fact !== null ? $fact / $plan * 100 : null;
    }
}
