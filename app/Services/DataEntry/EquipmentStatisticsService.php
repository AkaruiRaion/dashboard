<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntry\EquipmentDailyState;
use App\Models\DataEntry\EquipmentDivisionState;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\NomenDivision;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class EquipmentStatisticsService
{
    public function sources(): Collection
    {
        return DataEntryAssignment::query()->where('form_key', 'equipment_daily')->with('division')->get()
            ->sortBy('division.name')->mapWithKeys(fn (DataEntryAssignment $assignment): array => [
                $assignment->id => $assignment->division->name.($assignment->is_active ? '' : ' (архив)'),
            ]);
    }

    public function filters(array $query): array
    {
        $filters = Validator::make(array_replace(['date' => now()->toDateString(), 'source_id' => null, 'nomen_division_id' => null], $query), [
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'source_id' => ['nullable', 'integer', Rule::exists('data_entry_assignments', 'id')->where('form_key', 'equipment_daily')],
            'nomen_division_id' => ['nullable', 'integer', Rule::exists('nomen_divisions', 'id')],
        ], [], ['date' => 'Дата сверки', 'source_id' => 'Ответственный', 'nomen_division_id' => 'Номенклатурное подразделение'])->validate();
        if (empty($filters['source_id'])) {
            $sources = $this->sources();
            $available = app(DataEntryService::class)->latestStateReports($sources->keys()->all(), $filters['date']);
            $filters['source_id'] = $available->count() === 1 ? $available->keys()->first()
                : ($sources->count() === 1 ? $sources->keys()->first() : null);
        }

        return $filters;
    }

    public function summary(array $filters): array
    {
        $reference = empty($filters['source_id']) ? null
            : app(DataEntryService::class)->latestStateReports([$filters['source_id']], $filters['date'])->get($filters['source_id']);
        $referenceRows = $reference === null ? collect() : EquipmentDailyState::query()->where('report_id', $reference->id)->get();
        $unmapped = $referenceRows->whereNull('nomen_division_id')->count();
        $referenceRows = $referenceRows->whereNotNull('nomen_division_id')->keyBy('nomen_division_id');
        $reports = DataEntryReport::query()->whereDate('report_date', $filters['date'])
            ->whereHas('assignment', fn ($query) => $query->where('form_key', 'equipment_daily_division'))
            ->with('assignment')->get()->keyBy('id');
        $entries = EquipmentDivisionState::query()->whereIn('report_id', $reports->keys())->get();
        $unmapped += $entries->whereNull('nomen_division_id')->count();
        $entries = $entries->whereNotNull('nomen_division_id')->groupBy('nomen_division_id');
        $divisions = NomenDivision::query()->when($filters['nomen_division_id'], fn ($query, $id) => $query->whereKey($id))
            ->orderBy('name')->get();
        $rows = [];
        foreach ($divisions as $division) {
            $ref = $referenceRows->get($division->id);
            $candidates = $entries->get($division->id, collect());
            $ambiguous = $candidates->count() > 1;
            $entry = $candidates->count() === 1 ? $candidates->first() : null;
            $report = $entry === null ? null : $reports->get($entry->report_id);
            $central = $this->values($ref?->total, $ref?->planned_repair, $ref?->unplanned_repair);
            $local = $this->values($entry?->total, $entry?->repair, $entry?->idle);
            $comparable = $central['valid'] && $local['valid'] && $report?->status === 'completed';
            $delta = [];
            foreach (['total', 'repair', 'idle', 'working'] as $key) {
                $delta[$key] = $comparable ? $local[$key] - $central[$key] : null;
            }
            $different = $comparable && ($delta['total'] !== 0 || $delta['repair'] !== 0 || $delta['idle'] !== 0);
            $referenceStatus = $ref === null ? 'Нет данных 10.1' : ($central['valid'] ? 'Заполнено' : 'Неполные данные 10.1');
            $localStatus = $ambiguous ? 'Несколько отчётов 10.2 — уточните подразделение' : ($report === null ? 'Нет отчёта 10.2' : ($report->status !== 'completed' ? 'Черновик 10.2' : ($local['valid'] ? 'Заполнено' : 'Неполные данные 10.2')));
            $rows[] = [
                'id' => $division->id, 'name' => $division->name, 'reference' => $central, 'local' => $local,
                'delta' => $delta, 'comparable' => $comparable, 'different' => $different,
                'reference_status' => $referenceStatus, 'local_status' => $localStatus,
                'status' => $comparable ? ($different ? 'Расхождение' : 'Совпадает')
                    : implode(' · ', array_filter([$referenceStatus !== 'Заполнено' ? $referenceStatus : null, $localStatus !== 'Заполнено' ? $localStatus : null])),
            ];
        }
        $paired = collect($rows)->where('comparable', true);
        $totals = [];
        foreach (['reference', 'local'] as $source) {
            $totals[$source] = [];
            foreach (['total', 'repair', 'idle'] as $key) {
                $totals[$source][] = (int) $paired->sum($source.'.'.$key);
            }
        }

        return [
            'rows' => $rows, 'reference_date' => $reference?->report_date->format('d.m.Y'),
            'source_name' => $reference?->assignment->division->name,
            'compared' => $paired->count(), 'different' => $paired->where('different', true)->count(),
            'missing' => count($rows) - $paired->count(), 'unmapped' => $unmapped,
            'charts' => ['totals' => $totals, 'compared' => $paired->count()],
        ];
    }

    private function values(?int $total, ?int $repair, ?int $idle): array
    {
        $valid = $total !== null && $repair !== null && $idle !== null
            && min($total, $repair, $idle) >= 0 && $repair + $idle <= $total;

        return compact('total', 'repair', 'idle', 'valid') + ['working' => $valid ? $total - $repair - $idle : null];
    }
}
