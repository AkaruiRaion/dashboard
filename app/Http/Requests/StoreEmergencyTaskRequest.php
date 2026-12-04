<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\EmergencyTask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmergencyTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canRegisterEmergencyTasks() ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_array($rows = $this->input('tasks'))) {
            foreach ($rows as $index => $row) {
                if ($this->input('intent') !== 'draft' && is_array($row) && is_string($row['positions_text'] ?? null)) {
                    $rows[$index]['positions'] = EmergencyTask::parsePositions($row['positions_text']);
                }
            }
            $this->merge(['tasks' => $rows]);
        }
        if ($this->has('positions_text') && is_string($this->input('positions_text'))) {
            $this->merge(['positions' => EmergencyTask::parsePositions($this->input('positions_text'))]);
        }
    }

    public function rules(): array
    {
        $rules = [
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
            ...EmergencyTask::positionRules(),
        ];
        if (! $this->hasAny(['tasks', 'intent'])) {
            return $rules;
        }
        $rules['number'] = ['required', 'string', 'max:100'];
        if ($this->has('intent')) {
            $rules['task_id'] = ['nullable', 'integer', 'min:1', 'distinct'];
        }
        $batch = ['batch_complete' => ['required', 'accepted'], 'tasks' => ['required', 'array', 'list', 'min:1', 'max:100'], 'tasks.*' => ['array:'.implode(',', array_filter(array_keys($rules), fn ($key) => ! str_contains($key, '.')))]];
        if ($this->has('intent')) {
            $batch += [
                'intent' => ['required', Rule::in(['draft', 'completed'])],
                'scope_division' => $rules['division_id'],
                'report_date' => ['required', 'date_format:Y-m-d'],
                'revision' => ['nullable', 'integer', 'min:0'],
                'task_editor_ready' => ['required', 'accepted'],
            ];
            $batch['scope_division'][0] = 'required';
        }
        foreach ($rules as $key => $constraints) {
            if ($this->input('intent') === 'draft' && $constraints[0] === 'required') {
                $constraints[0] = 'nullable';
            }
            $batch['tasks.*.'.$key] = $constraints;
        }

        return $batch;
    }

    public function messages(): array
    {
        return ['number.unique' => 'Задание с таким номером и датой уже зарегистрировано.',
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
