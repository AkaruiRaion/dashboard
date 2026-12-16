<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EmergencyTaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmergencyTask extends Model
{
    /** @use HasFactory<EmergencyTaskFactory> */
    use HasFactory;

    use SoftDeletes;

    public const array STATES = ['Нет сведений', 'В работе', 'Выполнено частично', 'Выполнено'];

    public const array UPDATE_STATES = ['Без изменений', ...self::STATES, 'Доклад не представлен', 'Новых АЗ не было'];

    protected $fillable = ['number', 'issue_date', 'recipient', 'division_id', 'owner', 'summary', 'description',
        'reason', 'due_date', 'due_text', 'provided_division', 'object', 'source', 'initial_state', 'preliminary', 'positions',
        'approved_by', 'monthly_plan', 'quarterly_plan', 'product', 'part', 'lead_name', 'executor_name',
        'executor_phone', 'shop_head', 'alternative_review', 'completion_report'];

    public static function parsePositions(string $text): array
    {
        $positions = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $positions[] = ['object' => $parts[0], 'qty' => filled($parts[1] ?? null) ? $parts[1] : null,
                'unit' => $parts[2] ?? null, 'due' => filled($parts[3] ?? null) ? $parts[3] : null,
                ...count($parts) > 4 ? ['invalid_format' => true] : []];
        }

        return $positions;
    }

    public static function positionRules(): array
    {
        return [
            'positions' => ['nullable', 'array', 'max:200'],
            'positions.*' => ['array:object,qty,unit,due'],
            'positions.*.object' => ['required', 'string', 'max:255'],
            'positions.*.qty' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:1000000000'],
            'positions.*.unit' => ['nullable', 'string', 'max:100'],
            'positions.*.due' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    protected function casts(): array
    {
        return ['positions' => 'array', 'preliminary' => 'boolean', 'monthly_plan' => 'integer', 'quarterly_plan' => 'integer'];
    }
}
