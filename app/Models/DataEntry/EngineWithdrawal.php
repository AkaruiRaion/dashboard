<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class EngineWithdrawal extends ReportEntry
{
    protected $table = 'entry_engine_withdrawals';

    protected $fillable = [
        'report_id',
        'position',
        'engine_number',
        'stopped_at',
        'operating_hours',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'stopped_at' => 'date:Y-m-d',
            'operating_hours' => 'decimal:3',
        ];
    }
}
