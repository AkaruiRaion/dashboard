<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class ShiftOutputEntry extends ReportEntry
{
    protected $table = 'entry_shift_outputs';

    protected $fillable = [
        'report_id',
        'position',
        'shift',
        'new_plan',
        'new_fact',
        'repair_plan',
        'repair_fact',
        'deviations',
        'reason',
        'responsible',
    ];

    protected function casts(): array
    {
        return [
            'new_plan' => 'integer',
            'new_fact' => 'integer',
            'repair_plan' => 'integer',
            'repair_fact' => 'integer',
            'deviations' => 'integer',
        ];
    }
}
