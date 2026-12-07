<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\EmergencyTask;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RegisterInput
{
    public function __construct(private EngineRegister $engines) {}

    public function import(string $dataset, array $rows, bool $replace, string $source): array
    {
        if ($dataset === 'map') {
            return $this->engines->import($rows, $replace, $source);
        }
        if ($dataset === 'ssz') {
            throw ValidationException::withMessages(['workbook' => 'Загрузите дневные листы через «Импорт данных → ССЗ».']);
        }

        $fields = RegisterWorkbook::fields($dataset);
        $header = $rows[1] ?? null;
        unset($rows[1]);
        if ($header !== array_values($fields) || ! $rows) {
            throw ValidationException::withMessages(['workbook' => 'Заполните хотя бы одну строку и сохраните заголовки шаблона.']);
        }

        return DB::transaction(function () use ($dataset, $rows, $replace, $source, $fields): array {
            $revision = DB::table('register_input_revisions')->where('dataset', $dataset);
            (clone $revision)->lockForUpdate()->firstOrFail();
            $counts = ['added' => 0, 'skipped' => 0, 'replaced' => 0];
            $rules = $this->rules($dataset);
            foreach ($rows as $line => $cells) {
                try {
                    if (array_diff(array_keys($cells), range(0, count($fields) - 1))) {
                        throw ValidationException::withMessages(['workbook' => 'Лишние столбцы.']);
                    }
                    $data = [];
                    foreach (array_keys($fields) as $index => $key) {
                        $text = trim((string) ($cells[$index] ?? ''));
                        $data[$key] = $text === '' ? null : $text;
                    }
                    if ($dataset === 'emergency') {
                        $data['positions'] = EmergencyTask::parsePositions($data['positions_text'] ?? '');
                    }
                    $row = Validator::make($data, $rules, [], $fields)->validate();
                    $status = $this->store($dataset, $row, $replace, $source, $line);
                    $counts[$status]++;
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['workbook' => 'Строка '.$line.'. '.collect($e->errors())->flatten()->first()]);
                }
            }
            if ($counts['added'] || $counts['replaced']) {
                $revision->increment('revision');
            }

            return $counts;
        }, 3);
    }

    private function rules(string $dataset): array
    {
        $text = ['required', 'string', 'max:255', 'not_regex:/^=/'];
        $optional = ['nullable', 'string', 'max:255', 'not_regex:/^=/'];
        $number = ['required', 'integer', 'between:0,4294967295'];
        $date = ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];
        $optionalDate = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];

        return match ($dataset) {
            'equipment' => ['year' => ['required', 'integer', 'between:1900,9998'], 'month' => ['required', 'integer', 'between:1,12'], 'unit' => $text, 'unit_label' => $text,
                'park' => $number, 'plan' => $number, 'fact' => ['nullable', 'integer', 'between:0,4294967295'], 'unplanned' => $number, 'snapshot' => $optionalDate],
            'emergency' => ['number' => ['required', 'string', 'max:100'], 'issue_date' => $date, 'recipient' => $text, 'summary' => $text,
                'description' => ['required', 'string', 'max:20000'], 'owner' => $optional, 'due_date' => $optionalDate, 'source' => ['required', 'string', 'max:5000'],
                'initial_state' => ['required', Rule::in(EmergencyTask::STATES)], 'reason' => ['nullable', 'string', 'max:5000'], 'due_text' => $optional,
                'provided_division' => $optional, 'object' => $optional, 'preliminary' => ['nullable', 'boolean'], 'positions_text' => ['nullable', 'string', 'max:30000'], ...EmergencyTask::positionRules()],
        };
    }

    private function store(string $dataset, array $row, bool $replace, string $source, int $line): string
    {
        [$table,$keys] = match ($dataset) {
            'emergency' => ['emergency_tasks', ['number', 'issue_date']],
            'equipment' => ['equipment_repair_archive', ['year', 'month', 'unit']],
        };
        $key = Arr::only($row, $keys);
        $query = DB::table($table)->where($key);
        $existing = (clone $query)->lockForUpdate()->first();
        if ($existing && ! $replace) {
            return 'skipped';
        }
        if ($dataset === 'equipment') {
            if ($row['snapshot'] && substr($row['snapshot'], 0, 7) !== sprintf('%04d-%02d', $row['year'], $row['month'])) {
                throw ValidationException::withMessages(['snapshot' => 'Дата среза должна относиться к указанному месяцу.']);
            }
            $row += ['source_key' => $existing->source_key ?? 'input:'.hash('sha256', json_encode($key, JSON_THROW_ON_ERROR)),
                'source_year' => $row['year'], 'source_row' => $line, 'source' => $source];
        } else {
            unset($row['positions_text']);
            $positions = $row['positions'];
            if ($existing && json_decode($existing->positions ?? '[]', true) != $positions
                && DB::table('entry_emergency_updates')->where('task_id', $existing->id)->whereNotNull('position_number')->exists()) {
                throw ValidationException::withMessages(['positions' => 'К позициям задания привязаны ранее сохранённые сообщения. Состав позиций изменить нельзя.']);
            }
            $row['positions'] = json_encode($positions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $row['preliminary'] ??= false;
            $row['updated_at'] = now();
            if (! $existing) {
                $row['created_at'] = $row['updated_at'];
            }
        }
        if ($existing) {
            $query->update($row);

            return 'replaced';
        }
        DB::table($table)->insert($row);

        return 'added';
    }
}
