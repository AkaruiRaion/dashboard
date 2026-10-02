<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class LaborMonthlyPlan extends ReportEntry
{
    protected $table = 'entry_labor_monthly_plans';

    protected $fillable = [
        'report_id',
        'planned_hours',
        'working_days',
    ];

    protected function casts(): array
    {
        return [
            'planned_hours' => 'decimal:3',
            'working_days' => 'integer',
        ];
    }
}
