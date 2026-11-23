<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DataEntryRevision extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['report_id', 'version', 'status', 'user_id', 'snapshot', 'reporting_date', 'ingress_id'];

    protected function casts(): array
    {
        return ['report_id' => 'integer', 'version' => 'integer', 'user_id' => 'integer', 'snapshot' => 'array'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DataEntryReport::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(MoonshineUser::class);
    }
}
