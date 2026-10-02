<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class QualityDefect extends ReportEntry
{
    protected $table = 'entry_quality_defects';

    protected $fillable = [
        'report_id',
        'position',
        'designation',
        'name',
        'quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }
}
