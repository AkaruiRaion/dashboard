<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as LaravelValidator;

class DataEntryValidator
{
    public function validate(array $input, array $definition, string $formKey): array
    {
        if (in_array($formKey, ['labor_monthly', 'labor_daily'], true) && is_array($input['rows']['divisions'] ?? null)) {
            $input['rows']['divisions'] = $this->mergeLaborPlaceholders($input['rows']['divisions']);
        }
        $completed = ($input['intent'] ?? null) === 'completed';
        $fields = $definition['fields'];
        $tables = $definition['tables'];
        $rules = [
            'report_date' => ['required', 'date_format:Y-m-d'],
            'version' => ['required', 'integer', 'min:0', 'max:4294967294'],
            'intent' => ['required', Rule::in(['draft', 'completed'])],
            'payload_complete' => ['required', 'accepted'],
            'modal_rows' => ['nullable', 'boolean'],
            'row_editors' => ['nullable', ...$this->arrayRules(array_keys($tables))],
            'values' => ['nullable', ...$this->arrayRules(array_keys($fields))],
            'rows' => ['nullable', ...$this->arrayRules(array_keys($tables))],
            'no_events' => ['nullable', ...$this->arrayRules(array_keys($tables))],
            'note' => ['prohibited'],
            'attachments' => ['prohibited'],
        ];
        $attributes = [
            'report_date' => 'Дата отчёта', 'version' => 'Версия', 'intent' => 'Действие',
            'note' => 'Примечание', 'attachments' => 'Вложения',
        ];

        foreach ($fields as $key => $field) {
            $rules["values.$key"] = $this->fieldRules($field, $completed);
            $attributes["values.$key"] = $field['label'];
        }

        foreach ($tables as $key => $table) {
            if (in_array($input['modal_rows'] ?? null, [true, 1, '1'], true)) {
                $rules["row_editors.$key"] = ['required', 'accepted'];
            }
            $rules["rows.$key"] = ['nullable', 'array', 'max:'.($table['max_rows'] ?? 200)];
            $rules["rows.$key.*"] = $this->arrayRules([...array_keys($table['fields']), '_row_id']);
            $rules["rows.$key.*._row_id"] = ['nullable', 'integer', 'min:1', 'distinct'];
            $rules["no_events.$key"] = ['nullable', 'boolean'];
            $attributes["rows.$key"] = $table['title'];
            foreach ($table['fields'] as $fieldKey => $field) {
                $rules["rows.$key.*.$fieldKey"] = $this->fieldRules($field, $completed);
                if ($formKey === 'ssz_plan' && $fieldKey === 'target_division_id') {
                    $rules["rows.$key.*.$fieldKey"][] = 'distinct';
                }
                if ($fieldKey === 'nomen_division_id' && (in_array($formKey, ['labor_monthly', 'labor_daily'], true)
                    || ($formKey === 'quality_daily' && $key === 'measures'))) {
                    $rules["rows.$key.*.$fieldKey"][] = 'distinct';
                }
                $attributes["rows.$key.*.$fieldKey"] = $field['label'];
            }
        }

        $validator = Validator::make($input, $rules, [
            'payload_complete.required' => 'Форма передана не полностью. Уменьшите количество строк и повторите сохранение.',
            'payload_complete.accepted' => 'Форма передана не полностью. Повторите сохранение.',
            'row_editors.*.required' => 'Редактор строк не загружен. Обновите страницу перед сохранением.',
            'row_editors.*.accepted' => 'Редактор строк не загружен. Обновите страницу перед сохранением.',
            'rows.divisions.*.nomen_division_id.distinct' => 'Это подразделение уже добавлено в форму.',
            'rows.measures.*.nomen_division_id.distinct' => 'Укажите одну итоговую строку мероприятий для каждого подразделения.',
            'required' => 'Заполните поле «:attribute».',
            'array' => 'Поле «:attribute» содержит недопустимые данные.',
            'integer' => 'Поле «:attribute» должно содержать целое число.',
            'numeric' => 'Поле «:attribute» должно содержать число.',
            'decimal' => 'В поле «:attribute» указано слишком много знаков после запятой.',
            'min.numeric' => 'Поле «:attribute» не может быть меньше :min.',
            'max.numeric' => 'Поле «:attribute» не может быть больше :max.',
            'date_format' => 'Укажите корректную дату в поле «:attribute».',
            'in' => 'Выберите допустимое значение поля «:attribute».',
            'exists' => 'Выбранное подразделение не существует.',
        ], $attributes);

        $validator->after(function (LaravelValidator $validator) use ($input, $tables, $completed, $formKey): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ($tables as $key => $table) {
                $rows = $input['rows'][$key] ?? [];
                $noEvents = (bool) ($input['no_events'][$key] ?? false);
                if ($noEvents && count($rows) > 0) {
                    $validator->errors()->add("rows.$key", 'Удалите строки или снимите отметку «Нет данных за период».');
                } elseif ($completed && ! $noEvents && count($rows) === 0) {
                    $validator->errors()->add("rows.$key", 'Добавьте хотя бы одну строку или отметьте «Нет данных за период».');
                }

                foreach ($rows as $index => $row) {
                    if (! is_int($index) || $index < 0) {
                        $validator->errors()->add("rows.$key", 'Недопустимый номер строки.');

                        continue;
                    }

                }
            }

            if ($formKey === 'attendance_daily') {
                $values = $input['values'] ?? [];
                if (isset($values['plan'], $values['actual']) && $values['actual'] > $values['plan']) {
                    $validator->errors()->add('values.actual', 'Явочная численность не может превышать плановую.');
                } elseif (isset($values['plan'], $values['actual'], $values['absent']) && (int) $values['actual'] + (int) $values['absent'] !== (int) $values['plan']) {
                    $validator->errors()->add('values.absent', 'Сумма фактической численности и отсутствующих должна равняться плану.');
                }
                if (isset($values['absent'], $values['unexcused']) && $values['unexcused'] > $values['absent']) {
                    $validator->errors()->add('values.unexcused', 'Неявок без причины не может быть больше общего числа отсутствующих.');
                }
            }
        });

        $validated = $validator->validate();
        foreach ($tables as $key => $table) {
            $validated['rows'][$key] = array_values($validated['rows'][$key] ?? []);
        }

        return $validated;
    }

    private function mergeLaborPlaceholders(array $rows): array
    {
        $assigned = [];
        foreach ($rows as $row) {
            if (is_array($row) && filled($row['_row_id'] ?? null) && filled($row['nomen_division_id'] ?? null)) {
                $assigned[] = (string) $row['nomen_division_id'];
            }
        }

        // A historical row can be assigned to a division already displayed as an empty input row.
        return array_filter($rows, static function ($row) use ($assigned): bool {
            if (! is_array($row) || ! in_array((string) ($row['nomen_division_id'] ?? ''), $assigned, true)) {
                return true;
            }
            foreach ($row as $key => $value) {
                if ($key !== 'nomen_division_id' && (filled($value) || ! in_array($key, ['_row_id', 'planned_hours', 'actual_hours', 'reason'], true))) {
                    return true;
                }
            }

            return false;
        });
    }

    private function arrayRules(array $keys): array
    {
        return $keys === [] ? ['array', 'max:0'] : ['array:'.implode(',', $keys)];
    }

    private function fieldRules(array $field, bool $completed): array
    {
        $rules = [$completed && $field['required'] ? 'required' : 'nullable'];

        return array_merge($rules, match ($field['type']) {
            'number' => ['integer', 'min:'.($field['min'] ?? 0), 'max:1000000000'],
            'decimal' => ['numeric', 'decimal:0,'.($field['scale'] ?? 2), 'min:'.($field['min'] ?? 0), 'max:1000000000'],
            'hours' => ['numeric', 'decimal:0,3', 'min:0', 'max:1000000000'],
            'percent' => ['integer', 'min:0', 'max:100'],
            'date' => ['date_format:Y-m-d'],
            'select' => ['string', Rule::in($field['options'])],
            'division' => ['integer', Rule::exists('divisions', 'id')],
            'quality_act', 'emergency_task' => ['integer', 'min:1'],
            'product_division' => ['integer', Rule::exists('product_divisions', 'id')],
            'product_type' => ['integer', Rule::exists('product_types', 'id')],
            'nomen_division' => ['integer', Rule::exists('nomen_divisions', 'id')],
            'textarea' => ['string', 'max:5000'],
            default => ['string', 'max:255'],
        });
    }
}
