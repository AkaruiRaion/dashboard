<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

class SszFactEntry extends ReportEntry
{
    protected $table = 'entry_ssz_facts';

    protected $fillable = ['report_id', 'fact', 'manufacture', 'new_parts', 'repair', 'nk38', 'fan', 'nk86', 'otp_make', 'otp_delivery',
        'correction', 'correction_reason', 'deviation', 'oun'];
}
