<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DataEntryAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DataEntryAssignment extends Model
{
    /** @use HasFactory<DataEntryAssignmentFactory> */
    use HasFactory;

    protected $fillable = ['division_id', 'form_key', 'is_active'];

    protected function casts(): array
    {
        return ['division_id' => 'integer', 'is_active' => 'boolean'];
    }

    public function isEmergencyRegister(): bool
    {
        return $this->form_key === 'emergency_updates' && ! config('data_entry.emergency_updates_enabled');
    }

    public static function eventKeys(): array
    {
        $keys = ['safety_events', 'quality_positions', 'fan_daily_fact'];

        return config('data_entry.emergency_updates_enabled') ? $keys : [...$keys, 'emergency_updates'];
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(DataEntryReport::class, 'assignment_id');
    }
}
