<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use App\Models\NomenDivision;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialResourceEntry extends ReportEntry
{
    protected $table = 'entry_material_resources';

    protected $fillable = [
        'report_id',
        'position',
        'nomen_division_id',
        'designation',
        'quantity',
        'material',
        'deficit',
    ];

    /** @return BelongsTo<NomenDivision, $this> */
    public function nomenDivision(): BelongsTo
    {
        return $this->belongsTo(NomenDivision::class);
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'nomen_division_id' => 'integer',
            'quantity' => 'integer',
            'deficit' => 'integer',
        ];
    }
}
