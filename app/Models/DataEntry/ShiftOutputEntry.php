<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class ShiftOutputEntry extends ReportEntry
{
    protected $table = 'entry_shift_outputs';

    protected $fillable = [
        'report_id',
        'position',
        'shift',
        'new_plan',
        'new_fact',
        'repair_plan',
        'repair_fact',
        'transport_plan',
        'transport_fact',
        'deviations',
        'reason',
        'responsible',
        'equipment_total',
        'equipment_repair',
        'equipment_idle',
        'measures',
        'defects',
    ];

    protected function casts(): array
    {
        return [
            'new_plan' => 'integer',
            'new_fact' => 'integer',
            'repair_plan' => 'integer',
            'repair_fact' => 'integer',
            'transport_plan' => 'integer',
            'transport_fact' => 'integer',
            'deviations' => 'integer',
            'equipment_total' => 'integer',
            'equipment_repair' => 'integer',
            'equipment_idle' => 'integer',
            'defects' => 'integer',
        ];
    }
}
