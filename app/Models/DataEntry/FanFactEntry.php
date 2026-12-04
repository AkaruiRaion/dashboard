<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class FanFactEntry extends ReportEntry
{
    protected $table = 'entry_fan_facts';

    protected $fillable = ['report_id', 'position', 'release_key', 'quantity'];
}
