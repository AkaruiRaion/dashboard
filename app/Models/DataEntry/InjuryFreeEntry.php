<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class InjuryFreeEntry extends ReportEntry
{
    use HasFactory;

    protected $table = 'entry_injury_free_days';

    protected $fillable = ['report_id', 'days'];

    protected function casts(): array
    {
        return ['days' => 'integer'];
    }
}
