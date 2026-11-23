<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class QualityQuery
{
    private function periodQuery(?string $from, ?string $to, ?string $unit): Builder
    {
        $query = DB::table('quality_act_records')->whereBetween('act_date', [$from, $to]);
        if ($unit !== null) {
            $aliases = $this->unitLabels()->filter(fn (string $label): bool => $label === $unit)->keys()
                ->map(fn (string|int $key): string => (string) $key);
            $query->whereIn('unit', $aliases);
        }

        return $query;
    }

    /** @return Collection<string,string> Original worksheet names mapped to dashboard labels. */
    public function unitLabels(): Collection
    {
        return DB::table('quality_act_records')->distinct()->pluck('unit')
            ->mapWithKeys(fn (string $unit): array => [$unit => Division::dashboardName($unit)]);
    }

    public function count(?string $from, ?string $to, ?string $unit = null): ?int
    {
        return $this->periodQuery($from, $to, $unit)->count() ?: null;
    }

    /** @return array{rows:Collection,count:?int,quantity:?int} */
    public function period(?string $from, ?string $to, ?string $unit, ?string $search): array
    {
        $rows = $this->periodQuery($from, $to, $unit)->orderBy('act_date')->orderBy('id')->get([
            'id', 'act_date', 'act_number', 'unit', 'culprit', 'part', 'part_name', 'product', 'quantity', 'deviation_code', 'cause', 'operation',
        ]);
        if (filled($search)) {
            $rows = $rows->filter(fn (object $row): bool => mb_stripos(implode(' ', [
                $row->part, $row->part_name, $row->product, $row->act_number, $row->cause,
            ]), $search) !== false)->values();
        }
        foreach ($rows as $row) {
            $row->unit_label = Division::dashboardName($row->unit);
        }

        return [
            'rows' => $rows, 'count' => $rows->count() ?: null,
            'quantity' => $rows->isNotEmpty() && ! $rows->contains('quantity', '===', null) ? $rows->sum('quantity') : null,
        ];
    }

    public function record(int $id): array
    {
        $row = DB::table('quality_act_records')->where('id', $id)->firstOrFail();
        $current = DB::table('daily_report_versions')->groupBy('daily_report_id')->selectRaw('MAX(id) as id');
        $mentions = DB::table('entry_quality_act_links as link')
            ->join('published_report_forms as p', 'p.form_version_id', '=', 'link.form_version_id')
            ->joinSub($current, 'current', 'current.id', '=', 'p.daily_report_version_id')
            ->join('daily_report_versions as v', 'v.id', '=', 'current.id')
            ->join('daily_reports as r', 'r.id', '=', 'v.daily_report_id')->where('link.record_id', $id)
            ->orderByDesc('r.report_date')->orderBy('v.division_name')->get(['r.report_date', 'v.division_name']);

        return [...(array) $row, 'unit_label' => Division::dashboardName($row->unit), 'mentions' => $mentions];
    }

    public function choices(string $reportDate): Collection
    {
        return DB::table('quality_act_records')->where('act_date', '<=', $reportDate)->orderByDesc('act_date')->orderBy('id')
            ->get(['id', 'act_number', 'act_date', 'unit', 'culprit', 'part', 'part_name', 'product', 'quantity',
                'deviation_code', 'cause', 'operation', 'sheet', 'source_row']);
    }
}
