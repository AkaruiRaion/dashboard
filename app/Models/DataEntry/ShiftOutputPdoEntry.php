<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class ShiftOutputPdoEntry extends ReportEntry
{
    protected $table = 'entry_shift_outputs_pdo';

    protected $fillable = [
        'report_id',
        'position',
        'shift',
        'plan',
        'fact',
        'deviation',
        'correction',
        'reason',
        'correction_deadline',
        'problematic_questions',
        'work_date',
        'with_whom_discussed',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'plan' => 'integer',
            'fact' => 'integer',
            'deviation' => 'integer',
            'correction' => 'integer',
            'correction_deadline' => 'date:Y-m-d',
            'work_date' => 'date:Y-m-d',
        ];
    }
}
