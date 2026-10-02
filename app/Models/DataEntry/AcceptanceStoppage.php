<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class AcceptanceStoppage extends ReportEntry
{
    protected $table = 'entry_acceptance_stoppages';

    protected $fillable = [
        'report_id',
        'position',
        'reason',
        'initiator',
    ];

    protected function casts(): array
    {
        return [];
    }
}
