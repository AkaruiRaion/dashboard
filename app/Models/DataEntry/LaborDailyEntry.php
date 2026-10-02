<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class LaborDailyEntry extends ReportEntry
{
    protected $table = 'entry_labor_daily';

    protected $fillable = [
        'report_id',
        'planned_hours',
        'actual_hours',
        'elapsed_working_days',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'planned_hours' => 'decimal:3',
            'actual_hours' => 'decimal:3',
            'elapsed_working_days' => 'integer',
        ];
    }
}
