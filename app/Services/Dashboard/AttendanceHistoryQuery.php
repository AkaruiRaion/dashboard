<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttendanceHistoryQuery
{
    /** @return Collection<int,object{date:string,formal_reports:int}> */
    public function meetingsThrough(string $date): Collection
    {
        return DB::table('attendance_history_meetings')->where('date', '<=', $date)
            ->orderBy('date')->orderBy('position')->get(['date', 'formal_reports']);
    }

    public function facts(?string $from = null, ?string $to = null): Collection
    {
        $unitTitles = trans('selector_units', locale: 'ru');

        return DB::table('attendance_history_facts as f')
            ->join('attendance_history_meetings as m', 'm.id', '=', 'f.meeting_id')
            ->whereNull('f.deleted_at')
            ->when($from !== null, fn ($query) => $query->whereBetween('m.date', [$from, $to]))
            ->orderBy('m.position')->orderBy('f.report_position')->orderBy('f.fact_position')
            ->get(['m.date as selector_date', 'f.report', 'f.fact as payload'])
            ->map(function (object $row) use ($unitTitles): array {
                $report = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
                $fact = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                $unit = $report['unit_normalized'] ?? null;
                $role = $report['speaker_role_normalized'] ?? null;
                $name = $unit ?: $role ?: ($report['unit_raw'] ?? null) ?: ($report['speaker_role_raw'] ?? null) ?: 'Роль не указана';
                $identity = $unit ?: $role;

                return [
                    ...$fact, 'selector_date' => $row->selector_date,
                    'report_id' => $report['report_id'], 'report_division' => $unit, 'report_role' => $role,
                    'identity' => preg_match('/^(?:ИЦ|Инструментальный цех)$/iu', trim($identity ?? '')) ? 'ИЦ' : $identity,
                    'display_name' => $name, 'unit_title' => $unitTitles[$name] ?? 'Полное наименование отсутствует в предоставленном справочнике подразделений',
                    'safe' => ($fact['numeric_use'] ?? false) === true && ($fact['asr_uncertain'] ?? false) !== true,
                    'report_start' => $report['timecode_start'] ?? null, 'report_flags' => $report['quality_flags'] ?? [],
                    'block_timecode' => $report['block_timecode'] ?? null,
                ];
            });
    }

    /** @return array{plan:int,actual:int,unitCount:int,meetingCount:int,from:string,to:string}|null */
    public function summary(?string $from, ?string $to): ?array
    {
        if ($from === null || $to === null) {
            return null;
        }

        $pairs = $this->facts($from, $to)
            ->filter(fn (array $row): bool => $row['safe'] && $row['identity']
                && $row['plan'] > 0 && is_numeric($row['fact']))
            ->groupBy(fn (array $row): string => $row['selector_date'].'|'.$row['identity'])
            ->map(fn (Collection $rows): Collection => $rows->unique(fn (array $row): string => $row['plan'].'|'.$row['fact']))
            ->filter(fn (Collection $pairs): bool => $pairs->count() === 1)
            ->map(fn (Collection $pairs): array => $pairs->first());

        if ($pairs->isEmpty()) {
            return null;
        }

        $dates = $pairs->pluck('selector_date')->unique();

        return [
            'plan' => $pairs->sum('plan'), 'actual' => $pairs->sum('fact'),
            'unitCount' => $pairs->pluck('identity')->unique()->count(), 'meetingCount' => $dates->count(),
            'from' => $dates->min(), 'to' => $dates->max(),
        ];
    }
}
