<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\EmergencyTask;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RegisterInput
{
    public function __construct(private EngineRegister $engines) {}

    public function import(string $dataset, array $rows, bool $replace, string $source, ?string $sheet = null): array
    {
        if ($dataset === 'map') {
            return $this->engines->import($rows, $replace, $source);
        }
        if ($dataset === 'ssz') {
            throw ValidationException::withMessages(['workbook' => 'Загрузите дневные листы через «Импорт данных → ССЗ».']);
        }

        $fields = RegisterWorkbook::fields($dataset);
        $location = $dataset === 'equipment' ? 'Лист «'.($sheet ?? RegisterWorkbook::NAMES['equipment']).'». ' : '';
        $header = $rows[1] ?? null;
        unset($rows[1]);
        if ($header !== array_values($fields) || ! $rows) {
            throw ValidationException::withMessages(['workbook' => $location.'Заполните хотя бы одну строку и сохраните заголовки шаблона.']);
        }

        return DB::transaction(function () use ($dataset, $rows, $replace, $source, $fields, $location): array {
            $revision = DB::table('register_input_revisions')->where('dataset', $dataset);
            if (in_array($dataset, ['equipment', 'emergency'], true) && DB::getDriverName() === 'sqlite') {
                $revision->increment('revision', 0);
            }
            $nextRevision = (clone $revision)->lockForUpdate()->firstOrFail()->revision + 1;
            $counts = ['added' => 0, 'skipped' => 0, 'replaced' => 0];
            $rules = $this->rules($dataset);
            $messages = $dataset === 'equipment' ? [
                'required' => 'Заполните поле «:attribute».',
                'integer' => 'Поле «:attribute» должно содержать целое число.',
                'between' => 'Поле «:attribute» должно быть в диапазоне от :min до :max.',
                'date_format' => 'Поле «:attribute» должно содержать дату в формате ГГГГ-ММ-ДД.',
            ] : [];
            $seen = [];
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
                    $row = Validator::make($data, $rules, $messages, $fields)->validate();
                    $status = $dataset === 'equipment'
                        ? $this->storeEquipment($row, $replace, $source, $line, $nextRevision, $seen)
                        : $this->storeEmergency($row, $replace, $source);
                    $counts[$status]++;
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['workbook' => $location.'Строка '.$line.'. '.collect($e->errors())->flatten()->first()]);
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
            'equipment' => ['year' => ['required', 'integer', 'between:1900,9998'], 'month' => ['required', 'integer', 'between:1,12'], 'unit' => $text, 'unit_label' => $optional,
                'park' => $number, 'plan' => $number, 'fact' => ['nullable', 'integer', 'between:0,4294967295'], 'unplanned' => $number, 'snapshot' => $optionalDate],
            'emergency' => ['number' => ['required', 'string', 'max:100'], 'issue_date' => $date, 'recipient' => $text, 'summary' => $text,
                'description' => ['required', 'string', 'max:20000'], 'owner' => $optional, 'due_date' => $optionalDate, 'source' => ['required', 'string', 'max:5000'],
                'initial_state' => ['required', Rule::in(EmergencyTask::STATES)], 'reason' => ['nullable', 'string', 'max:5000'], 'due_text' => $optional,
                'provided_division' => $optional, 'object' => $optional, 'preliminary' => ['nullable', 'boolean'], 'positions_text' => ['nullable', 'string', 'max:30000'], ...EmergencyTask::positionRules()],
        };
    }

    private function storeEquipment(array $row, bool $replace, string $source, int $line, int $revision, array &$seen): string
    {
        if ($row['snapshot'] !== null && substr($row['snapshot'], 0, 7) !== sprintf('%04d-%02d', $row['year'], $row['month'])) {
            throw ValidationException::withMessages(['snapshot' => 'Дата среза должна относиться к указанному месяцу.']);
        }

        $key = Arr::only($row, ['year', 'month', 'unit']);
        $query = DB::table('equipment_repair_archive')->where($key);
        $existing = (clone $query)->lockForUpdate()->first();
        $sourceKey = $existing->source_key ?? 'input:'.hash('sha256', json_encode($key, JSON_THROW_ON_ERROR));
        if (isset($seen[$sourceKey])) {
            throw ValidationException::withMessages(['unit' => "Повторяется сочетание года, месяца и кода цеха из строки {$seen[$sourceKey]}."]);
        }
        $seen[$sourceKey] = $line;
        if ($existing && ! $replace) {
            return 'skipped';
        }

        $row['snapshot'] ??= $existing->snapshot ?? null;
        $row['unit_label'] ??= $existing->unit_label ?? $row['unit'];
        $metrics = ['park', 'plan', 'fact', 'unplanned'];
        foreach ($metrics as $metric) {
            $row[$metric] = $row[$metric] === null ? null : (int) $row[$metric];
        }
        if ($existing) {
            $previous = (array) $existing;
            $previousMetrics = array_map(fn (int|string|null $value): ?int => $value === null ? null : (int) $value, Arr::only($previous, $metrics));
            if ($row['snapshot'] === $existing->snapshot && Arr::only($row, $metrics) === $previousMetrics) {
                return 'skipped';
            }
            DB::table('equipment_repair_versions')->insert([
                'source_key' => $sourceKey,
                'revision' => $revision,
                'previous' => json_encode($previous, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'recorded_at' => now(),
            ]);
        }

        $row += ['source_key' => $sourceKey, 'source_year' => $row['year'], 'source_row' => $line, 'source' => $source];

        return $this->persist($query, $row, $existing !== null);
    }

    private function storeEmergency(array $row, bool $replace, string $source): string
    {
        $key = Arr::only($row, ['number', 'issue_date']);
        if (DB::table('emergency_task_import_keys')->where($key)->exists()) {
            throw ValidationException::withMessages(['number' => 'Задание было исправлено или удалено администратором. Исключите строку из файла импорта.']);
        }
        $query = DB::table('emergency_tasks')->where($key);
        $existing = (clone $query)->lockForUpdate()->first();
        if ($existing?->deleted_at !== null) {
            throw ValidationException::withMessages(['number' => 'Задание было исключено из учёта.']);
        }
        if ($existing && ! $replace) {
            return 'skipped';
        }

        unset($row['positions_text']);
        $positions = $row['positions'];
        if ($existing && json_decode($existing->positions ?? '[]', true) != $positions
            && DB::table('entry_emergency_updates')->where('task_id', $existing->id)->whereNotNull('position_number')->exists()) {
            throw ValidationException::withMessages(['positions' => 'К позициям задания привязаны ранее сохранённые сообщения. Состав позиций изменить нельзя.']);
        }
        $row['positions'] = json_encode($positions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $row['preliminary'] ??= false;
        $row['import_file'] = $source;
        $row['updated_at'] = now();
        if (! $existing) {
            $row['created_at'] = $row['updated_at'];
        }

        return $this->persist($query, $row, $existing !== null);
    }

    private function persist(Builder $query, array $row, bool $existing): string
    {
        if ($existing) {
            $query->update($row);

            return 'replaced';
        }
        $query->insert($row);

        return 'added';
    }
}
