<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use App\Models\NomenDivision;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QualityMeasureBalance extends ReportEntry
{
    protected $table = 'entry_quality_measures';

    protected $fillable = [
        'report_id',
        'nomen_division_id',
        'position',
        'unfulfilled',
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
            'unfulfilled' => 'integer',
        ];
    }
}
