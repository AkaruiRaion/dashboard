<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class DailyOutputEntry extends ReportEntry
{
    protected $table = 'entry_daily_outputs';

    protected $fillable = [
        'report_id',
        'positions_plan',
        'positions_fact',
        'hours_plan',
        'hours_fact',
    ];

    protected function casts(): array
    {
        return [
            'positions_plan' => 'integer',
            'positions_fact' => 'integer',
            'hours_plan' => 'decimal:3',
            'hours_fact' => 'decimal:3',
        ];
    }
}
