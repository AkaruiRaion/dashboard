<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class EngineTestEntry extends ReportEntry
{
    protected $table = 'entry_engine_tests';

    protected $fillable = [
        'report_id',
        'position',
        'engine_number',
        'plan',
        'fact',
        'state',
        'removal_reason',
        'responsible',
        'measures',
        'deadline',
    ];

    protected function casts(): array
    {
        return [
            'plan' => 'integer',
            'fact' => 'integer',
            'deadline' => 'date:Y-m-d',
        ];
    }
}
