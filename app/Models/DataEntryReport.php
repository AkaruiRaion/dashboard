<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\DataEntryReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonInterface $report_date
 */
class DataEntryReport extends Model
{
    /** @use HasFactory<DataEntryReportFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'assignment_id',
        'report_date',
        'status',
        'no_events',
        'version',
        'created_by',
        'updated_by',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'assignment_id' => 'integer',
            'report_date' => 'date',
            'no_events' => 'array',
            'version' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(DataEntryAssignment::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(DataEntryRevision::class, 'report_id')->orderByDesc('version');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(MoonshineUser::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(MoonshineUser::class, 'updated_by');
    }
}
