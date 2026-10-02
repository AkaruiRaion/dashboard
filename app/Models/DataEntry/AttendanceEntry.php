<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class AttendanceEntry extends ReportEntry
{
    protected $table = 'entry_attendance';

    protected $fillable = [
        'report_id',
        'plan',
        'actual',
        'unexcused',
    ];

    protected function casts(): array
    {
        return [
            'plan' => 'integer',
            'actual' => 'integer',
            'unexcused' => 'integer',
        ];
    }
}
