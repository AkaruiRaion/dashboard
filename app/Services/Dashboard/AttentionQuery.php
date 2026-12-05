<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use App\Models\MoonshineUser;
use Illuminate\Support\Collection;

class AttentionQuery
{
    public function __construct(
        private readonly EmergencyQuery $emergency,
        private readonly SszQuery $ssz,
        private readonly QualityQuery $quality,
    ) {}

    /** @return array<string,string> Accessible sources with their attention detail endpoints. */
    public function sources(MoonshineUser $user, ?string $to): array
    {
        if (! $user->canViewAttention()) {
            return [];
        }
        $sources = [];
        foreach (MoonshineUser::ATTENTION_SOURCES as $kind) {
            $sources[$kind] = route('dashboard.deviations.record', ['kind' => $kind, 'id' => '__id__', 'through' => $kind === 'emergency' ? $to : null]);
        }

        return $sources;
    }

    /** @return Collection<int,array> */
    public function rows(?string $from, ?string $to, bool $preview = false, ?array $sszRecords = null): Collection
    {
        if (! $from || ! $to) {
            return collect();
        }

        $rows = $this->emergency->attention($from, $to, $preview);
        foreach ($this->quality->attention($from, $to, $preview) as $act) {
            $rows->push(['kind' => 'quality', 'id' => $act->id, 'date' => $act->act_date,
                'unit' => Division::dashboardName($act->unit), 'object' => $act->part,
                'problem' => $act->cause, 'status' => 'Запись источника', 'source' => $act->source_file ?? 'Ручной ввод',
                'version' => $act->version]);
        }
        foreach ($sszRecords ?? $this->ssz->period($from, $to)['records'] as $row) {
            $problem = filled($row['note']) ? $row['note'] : $row['correctionReason'];
            if (filled($problem)) {
                $rows->push(['kind' => 'ssz', 'id' => $row['id'], 'date' => $row['date'], 'unit' => $row['unit'],
                    'object' => 'ССЗ', 'source' => $row['file'] ?? $row['sheet'], 'problem' => $problem, 'status' => 'Из источника']);
            }
        }

        $priority = ['Просрочено' => 0, 'Открыто' => 1];
        $sorted = $rows->sort(fn (array $a, array $b): int => strcmp($b['date'], $a['date'])
            ?: (($priority[$a['status']] ?? 2) <=> ($priority[$b['status']] ?? 2)));

        return ($preview ? $sorted->take(3) : $sorted)->values();
    }
}
