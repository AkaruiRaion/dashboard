<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class SszPlanEntry extends ReportEntry
{
    protected $table = 'entry_ssz_plans';

    protected $fillable = ['report_id', 'position', 'target_division_id', 'plan', 'manufacture', 'new_parts', 'repair', 'nk38', 'fan', 'nk86', 'otp_make', 'otp_delivery',
        'correction', 'correction_reason', 'deviation', 'oun'];
}
