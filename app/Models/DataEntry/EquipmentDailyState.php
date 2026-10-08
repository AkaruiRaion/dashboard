<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use App\Models\NomenDivision;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EquipmentDailyState extends ReportEntry
{
    protected $table = 'entry_equipment_daily';

    protected $fillable = [
        'report_id',
        'position',
        'nomen_division_id',
        'total',
        'planned_repair',
        'unplanned_repair',
    ];

    /** @return BelongsTo<NomenDivision, $this> */
    public function nomenDivision(): BelongsTo
    {
        return $this->belongsTo(NomenDivision::class);
    }

    protected function casts(): array
    {
        return [
            'nomen_division_id' => 'integer',
            'position' => 'integer',
            'total' => 'integer',
            'planned_repair' => 'integer',
            'unplanned_repair' => 'integer',
        ];
    }
}
