<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class SafetyEvent extends ReportEntry
{
    use HasFactory;

    protected $table = 'entry_safety_events';

    protected $fillable = ['report_id', 'position', 'event_number', 'event_date', 'description', 'severity', 'equipment', 'causes', 'measures', 'document_number', 'document_date', 'document_form', 'source_label'];
}
