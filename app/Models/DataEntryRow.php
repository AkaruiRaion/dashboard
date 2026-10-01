<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DataEntryRow extends Model
{
    public $timestamps = false;

    protected $fillable = ['report_id', 'table_key', 'position', 'data'];

    protected function casts(): array
    {
        return ['report_id' => 'integer', 'position' => 'integer', 'data' => 'array'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DataEntryReport::class);
    }
}
