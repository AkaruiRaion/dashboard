<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class QualityActLink extends ReportEntry
{
    protected $fillable = ['report_id', 'position', 'record_id'];

    protected $table = 'entry_quality_act_links';
}
