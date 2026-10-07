<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class DailyOutputPlan extends ReportEntry
{
    protected $table = 'entry_daily_output_plans';

    protected $fillable = [
        'report_id',
        'positions_plan',
        'hours_plan',
    ];

    protected function casts(): array
    {
        return [
            'positions_plan' => 'integer',
            'hours_plan' => 'decimal:3',
        ];
    }
}
