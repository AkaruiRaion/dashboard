<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SszQuery
{
    public function __construct(private readonly PublishedSsz $published) {}

    private function archiveMetadata(): array
    {
        $metadata = DB::table('ssz_archives')->whereIn('id', ['v3.6', 'v3.21'])->orderByRaw("case when id = 'v3.21' then 0 else 1 end")->value('metadata');

        return $metadata ? json_decode($metadata, true, flags: JSON_THROW_ON_ERROR) : ['units' => [], 'categories' => [], 'fans' => null];
    }

    public function unitName(string $name, array $units): string
    {
        $short = Division::dashboardName($name);
        if (isset($units[$short])) {
            return $short;
        }
        $section = preg_replace('/^Цех /u', 'Участок ', $short);

        return isset($units[$section]) ? $section : (array_search($name, $units, true) ?: $short);
    }

    /** @return array{units:array,categories:array,fans:?array} */
    public function metadata(): array
    {
        $result = $this->archiveMetadata();
        foreach (DB::table('divisions')->orderBy('name')->pluck('name') as $name) {
            $result['units'][$this->unitName($name, $result['units'])] ??= $name;
        }
        foreach (SszWorkbook::UNITS as $unit) {
            $result['units'][$unit] ??= $unit;
        }
        $result['units'] = array_filter($result['units'], fn (string $name, string $unit): bool => ! SszWorkbook::excludesUnit($name) && ! SszWorkbook::excludesUnit($unit), ARRAY_FILTER_USE_BOTH);
        $result['categories'] = array_values(array_unique([...array_values(config('data_entry.ssz_categories')), ...$result['categories']]));

        return $result;
    }

    /** @return array{totals:array,days:array,units:array,cells:array,records:array,summaries:array} */
    public function period(?string $from, ?string $to, ?string $unit = null, ?string $category = null): array
    {
        $records = collect();
        $summaries = [];
        if ($from && $to && ($unit === null || ! SszWorkbook::excludesUnit($unit))) {
            $source = DB::table('ssz_rows')->where('superseded', false)->whereBetween('report_date', [$from, $to])
                ->whereNotIn('canonical_unit', SszWorkbook::EXCLUDED_UNITS)
                ->when($unit, fn ($query) => $query->where('canonical_unit', $unit))
                ->orderBy('report_date')->orderBy('row_number')->get();
            $published = $this->published->rows($from, $to);
            $units = $published->isEmpty() ? [] : $this->archiveMetadata()['units'];
            $latestForms = [];
            foreach ($published as $raw) {
                $name = $this->unitName($raw['unit'], $units);
                $latestForms[$raw['date']][$name] = max($latestForms[$raw['date']][$name] ?? 0, $raw['formVersion']);
            }
            $imported = [];
            foreach ($source as $record) {
                if (str_starts_with($record->id, 'xlsx:')) {
                    $raw = json_decode($record->source_row, true, flags: JSON_THROW_ON_ERROR);
                    $imported[$record->report_date][$record->canonical_unit] = ($latestForms[$record->report_date][$record->canonical_unit] ?? 0) <= ($raw['throughFormVersion'] ?? 0);
                }
            }
            foreach ($source as $record) {
                if (! $record->is_total && isset($imported[$record->report_date][$record->canonical_unit]) && (! str_starts_with($record->id, 'xlsx:') || ! $imported[$record->report_date][$record->canonical_unit])) {
                    continue;
                }
                $raw = json_decode($record->source_row, true, flags: JSON_THROW_ON_ERROR);
                $raw = [...$raw, 'id' => $record->id, 'date' => $record->report_date, 'unit' => $record->unit,
                    'plan' => $record->plan, 'fact' => $record->fact, 'sheet' => $record->sheet, 'row' => $record->row_number,
                    'revision' => (int) $record->revision];
                $row = $this->project($raw, $record->canonical_unit, $category);
                if ($row === null) {
                    continue;
                }
                if ($record->is_total) {
                    $summaries[] = $row;
                } else {
                    $records->push($row);
                }
            }
            foreach ($published as $raw) {
                $name = $this->unitName($raw['unit'], $units);
                if (SszWorkbook::excludesUnit($name) || SszWorkbook::excludesUnit($raw['unit']) || ($imported[$raw['date']][$name] ?? false)) {
                    continue;
                }
                if ($unit === null || $name === $unit) {
                    $row = $this->project($raw, $name, $category);
                    if ($row !== null) {
                        $records->push($row);
                    }
                }
            }
        }

        $cells = $records->groupBy(fn (array $row): string => $row['date'].'|'.$row['unit'])
            ->map(function (Collection $rows): array {
                $plans = $rows->pluck('plan')->whereNotNull()->unique()->values();
                $facts = $rows->pluck('fact')->whereNotNull()->unique()->values();
                $conflict = $plans->count() > 1 || $facts->count() > 1;

                return ['date' => $rows->first()['date'], 'unit' => $rows->first()['unit'], 'conflict' => $conflict,
                    'plan' => $conflict ? null : $plans->first(), 'fact' => $conflict ? null : $facts->first()];
            })->filter(fn (array $cell): bool => $cell['conflict'] || $cell['plan'] !== null || $cell['fact'] !== null)->values();

        $days = $cells->groupBy('date')->sortKeys()->map(fn (Collection $group, string $date): array => ['date' => $date, ...$this->totals($group)]);
        $summaries = array_map(fn (array $row): array => [...$row, 'plan' => $days->get($row['date'])['plan'] ?? null,
            'fact' => $days->get($row['date'])['fact'] ?? null, 'categories' => []], $summaries);

        return ['totals' => $this->totals($cells),
            'days' => $days->values()->all(),
            'units' => $cells->groupBy('unit')->map(fn (Collection $group, string $unit): array => ['unit' => $unit, ...$this->totals($group)])->values()->all(),
            'cells' => $cells->all(), 'records' => $records->all(), 'summaries' => $summaries];
    }

    public static function completion(?float $plan, ?float $fact): ?float
    {
        if ($plan === null || $fact === null) {
            return null;
        }

        return match (true) {
            $plan === $fact => 100.0,
            $plan === 0.0 => null,
            default => $fact / $plan * 100,
        };
    }

    private function project(array $raw, string $unit, ?string $category): ?array
    {
        $plan = $raw['plan'];
        $fact = $raw['fact'];
        $number = fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        if ($category !== null) {
            $pair = collect($raw['categories'] ?? [])->first(fn (array $values): bool => $values[0] === $category);
            if ($pair === null) {
                return null;
            }
            [, $plan, $fact] = $pair;
        }

        return ['id' => $raw['id'], 'date' => $raw['date'], 'unit' => $unit, 'sourceUnit' => $raw['unit'],
            'plan' => $number($plan), 'fact' => $number($fact),
            'categories' => array_map(fn (array $pair): array => [$pair[0], $number($pair[1]), $number($pair[2])], $raw['categories'] ?? []),
            'note' => $raw['note'], 'correctionReason' => $raw['correctionReason'], 'file' => $raw['file'] ?? null, 'sheet' => $raw['sheet'], 'row' => $raw['row'],
            ...(($raw['revision'] ?? 1) > 1 ? ['revision' => $raw['revision']] : [])];
    }

    /** @return array{plan:?float,fact:?float,represented:int,invalid:int} */
    private function totals(Collection $cells): array
    {
        $invalid = $cells->filter(fn (array $cell): bool => $cell['plan'] === null || $cell['fact'] === null)->count();
        $comparable = $cells->isNotEmpty() && $invalid === 0;

        return ['plan' => $comparable ? round($cells->sum('plan'), 4) : null, 'fact' => $comparable ? round($cells->sum('fact'), 4) : null,
            'represented' => $cells->count(), 'invalid' => $invalid];
    }

    /** @return array{totals:array,history:array} */
    public function overview(?string $from, ?string $to, string $today, ?array $periodTotals = null): array
    {
        $totals = $periodTotals ?? $this->period($from, $to)['totals'];
        $history = [];
        if (! $totals['represented']) {
            $dates = DB::table('ssz_rows')->where('superseded', false)->where('is_total', false)->where('report_date', '<=', $to ?? $today)
                ->whereNotIn('canonical_unit', SszWorkbook::EXCLUDED_UNITS)
                ->where(fn ($query) => $query->whereNotNull('plan')->orWhereNotNull('fact'))
                ->distinct()->orderByDesc('report_date')->limit(7)->pluck('report_date');
            $dates = $dates->merge($this->published->recentDates($to ?? $today))->unique()->sortDesc()->take(7);
            if ($dates->isNotEmpty()) {
                $history = $this->period($dates->last(), $dates->first())['days'];
            }
        }

        return ['totals' => $totals, 'history' => $history];
    }

    public function record(string $id): array
    {
        if (preg_match('/^daily:(\d{4}-\d{2}-\d{2}):(\d+):\d+$/D', $id, $match)) {
            $record = $this->published->rows($match[1], $match[1], (int) $match[2])->firstWhere('id', $id);
            abort_if($record === null, 404);

            return $record;
        }
        $row = DB::table('ssz_rows')->where('id', $id)->firstOrFail(['source_row', 'revision']);

        $record = json_decode($row->source_row, true, flags: JSON_THROW_ON_ERROR);
        unset($record['throughFormVersion']);
        if ($row->revision > 1) {
            $record['revision'] = (int) $row->revision;
        }

        return $record;
    }
}
