<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class EquipmentDailyState extends ReportEntry
{
    protected $table = 'entry_equipment_daily';

    protected $fillable = [
        'report_id',
        'total',
        'planned_repair',
        'unplanned_repair',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'integer',
            'planned_repair' => 'integer',
            'unplanned_repair' => 'integer',
        ];
    }
}
