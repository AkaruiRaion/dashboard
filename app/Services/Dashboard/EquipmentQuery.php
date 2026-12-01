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
        $columns = ['unit', 'month', 'park', 'plan', 'fact', 'unplanned', 'snapshot'];
        if (! $overview) {
            array_push($columns, 'unit_label', 'source', 'source_row');
        }
        $rows = DB::table('equipment_repair_archive')->where('year', $year)
            ->orderBy('month')->orderBy('source_row')->get($columns);

        return compact('year', 'years', 'rows');
    }
}
