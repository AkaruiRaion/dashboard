<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class EmergencyUpdate extends ReportEntry
{
    protected $table = 'entry_emergency_updates';

    protected $fillable = ['report_id', 'position', 'task_id', 'position_number', 'state', 'done', 'cumulative',
        'actual_date', 'expected_date', 'remaining', 'new_due_date', 'due_basis', 'basis'];
}
