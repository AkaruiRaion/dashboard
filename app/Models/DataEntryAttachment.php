<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DataEntryAttachment extends Model
{
    protected $fillable = ['report_id', 'uploaded_by', 'disk', 'path', 'original_name', 'mime_type', 'size'];

    protected function casts(): array
    {
        return ['report_id' => 'integer', 'uploaded_by' => 'integer', 'size' => 'integer'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DataEntryReport::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(MoonshineUser::class, 'uploaded_by');
    }
}
