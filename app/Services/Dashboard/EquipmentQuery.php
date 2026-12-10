<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EquipmentQuery
{
    /** @return array{year:int,years:Collection,rows:Collection} */
    public function period(?int $year = null, bool $overview = false): array
    {
        $years = DB::table('equipment_repair_archive')->distinct()->orderByDesc('year')->pluck('year');
        $year ??= $years->first() ?? (int) now()->format('Y');
        $columns = ['archive.unit', 'archive.month', 'archive.park', 'archive.plan', 'archive.fact', 'archive.unplanned', 'archive.snapshot'];
        $query = DB::table('equipment_repair_archive as archive')->where('archive.year', $year)
            ->orderBy('archive.month')->orderBy('archive.source_row')->select($columns);
        if (! $overview) {
            $query->leftJoin('equipment_divisions as division', 'division.number', '=', 'archive.unit')
                ->addSelect('archive.source', 'archive.source_row', 'archive.unit_label as archive_label')
                ->selectRaw('COALESCE(division.short_name, FIRST_VALUE(archive.unit_label) OVER (
                    PARTITION BY archive.unit ORDER BY archive.month DESC
                )) as unit_label');
        }
        $rows = $query->get();

        return compact('year', 'years', 'rows');
    }
}
