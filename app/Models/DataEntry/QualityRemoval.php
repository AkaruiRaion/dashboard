<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class QualityRemoval extends ReportEntry
{
    protected $table = 'entry_quality_removals';

    protected $fillable = [
        'report_id',
        'position',
        'engine_number',
        'removed_at',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'removed_at' => 'date:Y-m-d',
        ];
    }
}
