<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EmergencyTaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmergencyTask extends Model
{
    /** @use HasFactory<EmergencyTaskFactory> */
    use HasFactory;

    public const array STATES = ['Нет сведений', 'В работе', 'Выполнено частично', 'Выполнено'];

    public const array UPDATE_STATES = ['Без изменений', ...self::STATES, 'Доклад не представлен', 'Новых АЗ не было'];

    protected $fillable = ['number', 'issue_date', 'recipient', 'division_id', 'owner', 'summary', 'description',
        'reason', 'due_date', 'due_text', 'provided_division', 'object', 'source', 'initial_state', 'preliminary', 'positions'];

    protected function casts(): array
    {
        return ['positions' => 'array', 'preliminary' => 'boolean'];
    }
}
