<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use App\Models\Division;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencySummary extends ReportEntry
{
    protected $table = 'entry_emergency_summaries';

    protected $fillable = [
        'report_id',
        'position',
        'issuer_division_id',
        'quantity',
        'state',
        'deadline',
        'manager',
    ];

    public function issuerDivision(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'issuer_division_id');
    }

    protected function casts(): array
    {
        return [
            'issuer_division_id' => 'integer',
            'quantity' => 'integer',
            'deadline' => 'date:Y-m-d',
        ];
    }
}
