<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryReport;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmergencyTaskRegister
{
    public function lockImports(): void
    {
        $revision = DB::table('register_input_revisions')->where('dataset', 'emergency');
        if (DB::getDriverName() === 'sqlite') {
            $revision->increment('revision', 0);
        }
        $revision->lockForUpdate()->firstOrFail();
    }

    public function correct(object $record, ?DataEntryReport $report, MoonshineUser $user, ?array $input): ?array
    {
        $task = EmergencyTask::query()->findOrFail($record->id);
        $messages = DB::table('entry_emergency_updates')->where('task_id', $task->id);
        $originalKey = Arr::only($task->getAttributes(), ['number', 'issue_date']);
        $after = null;
        if ($input === null) {
            $task->delete();
        } else {
            $definition = config('data_entry.forms.emergency_updates');
            $entry = app(DataEntryService::class);
            $row = $entry->validateCorrection('emergency_updates', $definition, ['rows' => ['tasks' => [$input]]], $task->issue_date)['rows']['tasks'][0];
            $row['positions'] = EmergencyTask::parsePositions($row['positions_text'] ?? '');
            Validator::make($row, [
                ...EmergencyTask::positionRules(),
                'number' => [Rule::unique('emergency_tasks')->where('issue_date', $row['issue_date'])->ignore($task->id)],
            ])->validate();
            $task->fill(Arr::only($row, $task->getFillable()));
            if ($task->isDirty(['division_id', 'issue_date']) && $messages->exists()) {
                throw ValidationException::withMessages(['task' => 'У задания есть сообщения об исполнении. Дату выдачи и подразделение изменить нельзя.']);
            }
            $previousPositions = array_map(Arr::sortRecursive(...), $task->getOriginal('positions') ?? []);
            if ($previousPositions !== array_map(Arr::sortRecursive(...), $row['positions'])
                && (clone $messages)->whereNotNull('position_number')->exists()) {
                throw ValidationException::withMessages(['positions_text' => 'К позициям задания привязаны сообщения. Состав и порядок позиций защищены.']);
            }
            $task->journal_revision++;
            $task->save();
            $after = self::editorRow(Arr::only($task->attributesToArray(), $task->getFillable()));
        }
        DB::table('emergency_task_import_keys')->insertOrIgnore([
            $originalKey, Arr::only($task->getAttributes(), ['number', 'issue_date']),
        ]);
        if ($report !== null) {
            $this->syncRegistration($report, $task, $user, $after);
        }

        return $after;
    }

    private function syncRegistration(DataEntryReport $report, EmergencyTask $task, MoonshineUser $user, ?array $after): void
    {
        $working = $report->revisions()->firstOrFail();
        $published = $report->revisions()->where('status', DataEntryReport::STATUS_COMPLETED)->firstOrFail();
        $entry = app(DataEntryService::class);
        $date = $report->report_date->toDateString();
        $revise = static function (array $snapshot) use ($task, $after): array {
            $snapshot['registered_tasks'] = collect($snapshot['registered_tasks'] ?? [])->flatMap(
                fn (array $row): array => (int) ($row['task_id'] ?? 0) !== $task->id ? [$row] : (
                    $after === null ? [] : [[...$after, 'positions' => $task->positions, 'task_id' => $task->id]]
                ),
            )->values()->all();

            return $snapshot;
        };
        $entry->journalRevision($report, $user, $revise($published->snapshot), $date, DataEntryReport::STATUS_COMPLETED);
        if ($working->status === DataEntryReport::STATUS_DRAFT) {
            $entry->journalRevision($report, $user, $revise($working->snapshot), $date, DataEntryReport::STATUS_DRAFT);
        }
    }

    public static function editorRow(array $row): array
    {
        if (! isset($row['positions_text']) && ! empty($row['positions'])) {
            $row['positions_text'] = implode("\n", array_map(fn (array $position) => implode(' | ', [
                $position['object'] ?? '', $position['qty'] ?? '', $position['unit'] ?? '', $position['due'] ?? '',
            ]), $row['positions']));
        }
        unset($row['positions']);
        $row['preliminary'] = (int) ($row['preliminary'] ?? 0);

        return $row;
    }

    public function snapshot(DataEntryReport $report, MoonshineUser $user, array $rows): array
    {
        $published = $report->revisions()->where('status', 'completed')->first()?->snapshot;
        $previous = $published['registered_tasks'] ?? [];
        $registered = collect($previous)->pluck('task_id')->sort()->values();
        $submitted = collect($rows)->pluck('task_id')->filter()->map(fn ($id) => (int) $id)->sort()->values();
        if ($registered->all() !== $submitted->all()) {
            throw ValidationException::withMessages(['tasks' => 'Зарегистрированные задания должны остаться в форме. Откройте её заново.']);
        }
        foreach ($rows as $index => $row) {
            if (! $user->isSuperUser()) {
                if (isset($row['division_id']) && (int) $row['division_id'] !== $user->division_id) {
                    throw ValidationException::withMessages(["rows.tasks.$index.division_id" => 'Можно регистрировать задания только своего подразделения.']);
                }
                $rows[$index]['division_id'] = $user->division_id;
            }
            if ($report->status === DataEntryReport::STATUS_COMPLETED) {
                $rows[$index]['positions'] = EmergencyTask::parsePositions($row['positions_text'] ?? '');
                Validator::make($rows[$index], EmergencyTask::positionRules())->validate();
                $task = empty($row['task_id']) ? new EmergencyTask : EmergencyTask::query()->lockForUpdate()->findOrFail($row['task_id']);
                $rows[$index]['preliminary'] = (int) ($row['preliminary'] ?? 0);
                try {
                    $task->fill(Arr::only($rows[$index], $task->getFillable()));
                    $task->registration_report_id ??= $report->id;
                    $task->save();
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['number' => 'Задание с таким номером и датой уже зарегистрировано.']);
                }
                $rows[$index]['task_id'] = $task->id;
            }
        }

        return ['registered_tasks' => $rows];
    }
}
