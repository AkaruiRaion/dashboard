<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class QualityMeasureBalance extends ReportEntry
{
    protected $table = 'entry_quality_measures';

    protected $fillable = [
        'report_id',
        'position',
        'unfulfilled',
    ];

    protected function casts(): array
    {
        return [
            'unfulfilled' => 'integer',
        ];
    }
}
