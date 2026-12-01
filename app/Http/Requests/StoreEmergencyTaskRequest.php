<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\EmergencyTask;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmergencyTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user?->canAccessAdmin() && ($user->isSuperUser()
            || app(DataEntryService::class)->scopeAssignments($user)->where('form_key', 'emergency_updates')->exists());
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('positions_text') && is_string($this->input('positions_text'))) {
            $positions = [];
            foreach (preg_split('/\R/u', $this->input('positions_text')) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $parts = array_map('trim', explode('|', $line));
                $positions[] = ['object' => $parts[0], 'qty' => filled($parts[1] ?? null) ? $parts[1] : null,
                    'unit' => $parts[2] ?? null, 'due' => filled($parts[3] ?? null) ? $parts[3] : null,
                    ...count($parts) > 4 ? ['invalid_format' => true] : []];
            }
            $this->merge(['positions' => $positions]);
        }
    }

    public function rules(): array
    {
        return [
            'number' => ['required', 'string', 'max:100', Rule::unique('emergency_tasks')->where('issue_date', $this->input('issue_date'))],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'recipient' => ['required', 'string', 'max:255'],
            'division_id' => ['nullable', 'integer', 'exists:divisions,id',
                ...$this->user()->isSuperUser() ? [] : [Rule::in([$this->user()->division_id])]],
            'owner' => ['nullable', 'string', 'max:255'],
            'summary' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:20000'],
            'reason' => ['nullable', 'string', 'max:5000'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'due_text' => ['nullable', 'string', 'max:255'],
            'provided_division' => ['nullable', 'string', 'max:255'],
            'object' => ['nullable', 'string', 'max:255'],
            'source' => ['required', 'string', 'max:5000'],
            'initial_state' => ['required', Rule::in(EmergencyTask::STATES)],
            'preliminary' => ['nullable', 'boolean'],
            'positions_text' => ['nullable', 'string', 'max:30000'],
            'positions' => ['nullable', 'array', 'max:200'],
            'positions.*' => ['array:object,qty,unit,due'],
            'positions.*.object' => ['required', 'string', 'max:255'],
            'positions.*.qty' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:1000000000'],
            'positions.*.unit' => ['nullable', 'string', 'max:100'],
            'positions.*.due' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return ['number.unique' => 'Задание с таким номером и датой уже зарегистрировано. Добавьте сообщение об исполнении.',
            'required' => 'Заполните поле «:attribute».', 'date_format' => 'Укажите корректную дату в поле «:attribute».',
            'division_id.in' => 'Можно регистрировать задания только своего подразделения.',
            'positions.*.array' => 'Формат позиции: объект | количество | единица | срок ГГГГ-ММ-ДД.'];
    }

    public function attributes(): array
    {
        return ['number' => 'Номер АЗ', 'issue_date' => 'Дата выдачи', 'recipient' => 'Адресат',
            'summary' => 'Краткое поручение', 'description' => 'Полное поручение', 'source' => 'Источник / основание',
            'initial_state' => 'Состояние', 'positions.*.object' => 'Объект позиции'];
    }
}
