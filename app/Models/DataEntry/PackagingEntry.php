<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class PackagingEntry extends ReportEntry
{
    protected $table = 'entry_packaging';

    protected $fillable = [
        'report_id',
        'position',
        'project',
        'station',
        'plan',
        'fact',
        'total',
        'remaining',
    ];

    protected function casts(): array
    {
        return [
            'plan' => 'integer',
            'fact' => 'integer',
            'total' => 'integer',
            'remaining' => 'integer',
        ];
    }
}
