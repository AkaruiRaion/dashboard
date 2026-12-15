<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class QualityQuery
{
    public function positions(): Builder
    {
        return DB::table('quality_act_records')->whereNull('deleted_at');
    }

    private function periodQuery(?string $from, ?string $to, ?string $unit): Builder
    {
        $query = $this->positions()->whereBetween('act_date', [$from, $to]);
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
        return $this->positions()->distinct()->pluck('unit')
            ->mapWithKeys(fn (string $unit): array => [$unit => Division::dashboardName($unit)]);
    }

    public function count(?string $from, ?string $to, ?string $unit = null): ?int
    {
        return $this->periodQuery($from, $to, $unit)->count() ?: null;
    }

    /** @return array{count:?int,days:Collection<int,object>} */
    public function overview(?string $from, ?string $to): array
    {
        $days = $this->periodQuery($from, $to, null)->selectRaw('act_date as date, COUNT(*) as count')
            ->groupBy('act_date')->orderBy('act_date')->get();

        return ['count' => $days->isEmpty() ? null : (int) $days->sum('count'), 'days' => $days];
    }

    private function causeLabel(string $cause): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/\s*,\s*/u', ', ', $cause)));
    }

    /** @return Collection<int,string> */
    public function causes(): Collection
    {
        return $this->positions()->whereNotNull('cause')->distinct()->pluck('cause')
            ->map(fn (string $cause): string => $this->causeLabel($cause))
            ->filter(fn (string $cause): bool => $cause !== '')
            ->unique(fn (string $cause): string => mb_strtolower($cause))->values();
    }

    /** @return array{rows:Collection,count:?int,quantity:?int,lastDate:?string} */
    public function period(?string $from, ?string $to, ?string $unit, ?string $search, ?string $excludedCause = null): array
    {
        $rows = $this->periodQuery($from, $to, $unit)->orderBy('act_date')->orderBy('id')->get([
            'id', 'act_date', 'act_number', 'unit', 'culprit', 'part', 'part_name', 'product', 'quantity', 'deviation_code', 'cause', 'operation',
            'source_key', 'source_file', 'sheet', 'source_row', 'reported_date', 'version',
        ]);
        if (filled($excludedCause)) {
            $excluded = mb_strtolower($this->causeLabel($excludedCause));
            $rows = $rows->reject(fn (object $row): bool => mb_strtolower($this->causeLabel($row->cause ?? '')) === $excluded)->values();
        }
        if (filled($search)) {
            $rows = $rows->filter(fn (object $row): bool => mb_stripos(implode(' ', [
                $row->part, $row->part_name, $row->product, $row->act_number, $row->cause,
            ]), $search) !== false)->values();
        }
        foreach ($rows as $row) {
            $row->unit_label = Division::dashboardName($row->unit);
            $row->source_label = $this->sourceLabel($row);
            unset($row->source_key);
        }

        return [
            'rows' => $rows, 'count' => $rows->count() ?: null,
            'quantity' => $rows->isNotEmpty() && ! $rows->contains('quantity', '===', null) ? $rows->sum('quantity') : null,
            'lastDate' => $this->positions()->max('act_date'),
        ];
    }

    public function record(int $id): array
    {
        $row = $this->positions()->where('id', $id)->firstOrFail();
        $row->source_label = $this->sourceLabel($row);
        unset($row->source_key, $row->deleted_at, $row->mssql_identity, $row->mssql_content_hash, $row->mssql_act_date);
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
        return $this->positions()->where('act_date', '<=', $reportDate)->orderByDesc('act_date')->orderBy('id')
            ->get(['id', 'act_number', 'act_date', 'unit', 'culprit', 'part', 'part_name', 'product', 'quantity',
                'deviation_code', 'cause', 'operation', 'sheet', 'source_row']);
    }

    public function attention(string $from, string $to, bool $preview): Collection
    {
        return $this->periodQuery($from, $to, null)->orderByDesc('act_date')->orderBy('id')
            ->when($preview, fn (Builder $query) => $query->limit(3))
            ->get(['id', 'act_date', 'unit', 'part', 'cause', 'source_key', 'source_file', 'version'])
            ->each(function (object $row): void {
                $row->source_label = $this->sourceLabel($row);
                unset($row->source_key);
            });
    }

    private function sourceLabel(object $row): string
    {
        return str_starts_with($row->source_key, QualityPositionRegister::MSSQL_SOURCE_PREFIX)
            ? QualityPositionRegister::sourceLabel($row)
            : ($row->source_file ?? 'Ручной ввод');
    }
}
