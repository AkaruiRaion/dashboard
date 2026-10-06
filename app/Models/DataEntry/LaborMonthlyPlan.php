<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use App\Models\NomenDivision;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LaborMonthlyPlan extends ReportEntry
{
    protected $table = 'entry_labor_monthly_plans';

    protected $fillable = [
        'report_id',
        'planned_hours',
        'nomen_division_id',
        'position',
    ];

    /** @return BelongsTo<NomenDivision, $this> */
    public function nomenDivision(): BelongsTo
    {
        return $this->belongsTo(NomenDivision::class);
    }

    protected function casts(): array
    {
        return [
            'planned_hours' => 'decimal:3',
            'nomen_division_id' => 'integer',
            'position' => 'integer',
        ];
    }
}
