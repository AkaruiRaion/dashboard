<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class EquipmentDivisionState extends ReportEntry
{
    protected $table = 'entry_equipment_divisions';

    protected $fillable = [
        'report_id',
        'total',
        'repair',
        'idle',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'integer',
            'repair' => 'integer',
            'idle' => 'integer',
        ];
    }
}
