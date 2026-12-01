<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use App\Models\MoonshineUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttentionQuery
{
    public function __construct(
        private readonly EmergencyQuery $emergency,
        private readonly SafetyQuery $safety,
        private readonly SszQuery $ssz,
    ) {}

    /** @return array<string,string|null> Accessible sections with their record endpoints. */
    public function sources(MoonshineUser $user, ?string $to): array
    {
        $sources = [];
        foreach (['safety', 'emergency', 'quality', 'ssz'] as $kind) {
            if ($user->canViewSection($kind)) {
                $sources[$kind] = $kind === 'safety' ? null : route("dashboard.$kind.record", ['id' => '__id__', 'through' => $kind === 'emergency' ? $to : null]);
            }
        }

        return $sources;
    }

    /** @return Collection<int,array> */
    public function rows(array $sources, ?string $from, ?string $to, bool $preview = false, ?array $safetyEvents = null, ?array $sszRecords = null): Collection
    {
        $rows = collect();
        if (! $from || ! $to) {
            return $rows;
        }
        if (array_key_exists('safety', $sources)) {
            foreach ($safetyEvents ?? $this->safety->period($from, $to)['events'] as $event) {
                if ($event->event_date <= $to) {
                    $rows->push(['kind' => 'safety', 'id' => $event->id, 'date' => $event->event_date,
                        'unit' => Division::dashboardName($event->division_name ?? ''), 'object' => $event->equipment,
                        'problem' => $event->description, 'status' => 'Событие', 'source' => $event->source_label, 'event' => $event]);
                }
            }
        }
        if (isset($sources['emergency'])) {
            $rows = $rows->concat($this->emergency->attention($from, $to, $preview));
        }
        if (isset($sources['quality'])) {
            $acts = DB::table('quality_act_records')->whereBetween('act_date', [$from, $to])
                ->orderByDesc('act_date')->orderBy('id')->when($preview, fn ($query) => $query->limit(3))
                ->get(['id', 'act_date', 'unit', 'part', 'cause', 'source_file']);
            foreach ($acts as $act) {
                $rows->push(['kind' => 'quality', 'id' => $act->id, 'date' => $act->act_date,
                    'unit' => Division::dashboardName($act->unit), 'object' => $act->part,
                    'problem' => $act->cause, 'status' => 'Запись источника', 'source' => $act->source_file]);
            }
        }
        if (isset($sources['ssz'])) {
            $records = collect($sszRecords ?? $this->ssz->period($from, $to)['records'])
                ->filter(fn (array $row): bool => filled($row['note']) || filled($row['correctionReason']))
                ->groupBy(fn (array $row): string => $row['date'].'|'.$row['unit']);
            foreach ($records as $group) {
                $first = $group->first();
                $notes = $group->map(fn (array $row): string => filled($row['note']) ? $row['note'] : $row['correctionReason']);
                $rows->push(['kind' => 'ssz', 'id' => $first['id'], 'date' => $first['date'], 'unit' => $first['unit'],
                    'object' => 'ССЗ', 'source' => $first['file'] ?? $first['sheet'], 'problem' => $notes->unique()->implode(' · '), 'status' => 'Из источника',
                    'records' => $group->count() > 1 ? $group->values()->all() : []]);
            }
        }

        $priority = ['Событие' => 0, 'Просрочено' => 1, 'Открыто' => 2];
        $sorted = $rows->sort(fn (array $a, array $b): int => strcmp($b['date'], $a['date'])
            ?: (($priority[$a['status']] ?? 3) <=> ($priority[$b['status']] ?? 3)));

        return ($preview ? $sorted->take(3) : $sorted)->values();
    }
}
