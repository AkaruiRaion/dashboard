<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use App\Models\DataEntryReport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

abstract class ReportEntry extends Model
{
    public $timestamps = false;

    public function report(): BelongsTo
    {
        return $this->belongsTo(DataEntryReport::class, 'report_id');
    }
}
