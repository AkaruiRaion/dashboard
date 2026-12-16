<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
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
        $originalKey = Arr::only($task->getAttributes(), ['number', 'issue_date']);
        $after = null;
        if ($input === null) {
            $task->delete();
        } else {
            $definition = config('data_entry.forms.emergency_updates');
            $entry = app(DataEntryService::class);
            $row = $entry->validateCorrection('emergency_updates', $definition, ['rows' => ['tasks' => [$input]]], $task->issue_date)['rows']['tasks'][0];
            $this->publish($task, $row, Division::query()->findOrFail($row['division_id'])->name);
            $after = self::editorRow($task->attributesToArray());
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
        $revise = static function (array $snapshot, bool $draft = false) use ($task, $after): array {
            $changes = $after === null ? null : [...$after, 'recipient' => $task->recipient];
            if ($draft && $changes !== null) {
                $changes = Arr::only($changes, array_keys($task->getChanges()));
            }
            $snapshot['registered_tasks'] = collect($snapshot['registered_tasks'] ?? [])->flatMap(
                fn (array $row): array => (int) ($row['task_id'] ?? 0) !== $task->id ? [$row] : (
                    $changes === null ? [] : [[...$row, ...$changes]]
                ),
            )->values()->all();

            return $snapshot;
        };
        $entry->journalRevision($report, $user, $revise($published->snapshot), $date, DataEntryReport::STATUS_COMPLETED);
        if ($working->status === DataEntryReport::STATUS_DRAFT) {
            $entry->journalRevision($report, $user, $revise($working->snapshot, draft: true), $date, DataEntryReport::STATUS_DRAFT);
        }
    }

    public static function editorRow(array $row): array
    {
        return Arr::only($row, array_keys(config('data_entry.forms.emergency_updates.tables.tasks.fields')));
    }

    private function publish(EmergencyTask $task, array $row, string $recipient): void
    {
        $columns = array_diff(array_keys(config('data_entry.forms.emergency_updates.tables.tasks.fields')), ['task_id']);
        $task->fill(array_replace(array_fill_keys($columns, null), Arr::only($row, $columns)));
        if ($task->exists && $task->isDirty(['division_id', 'issue_date'])
            && DB::table('entry_emergency_updates')->where('task_id', $task->id)->exists()) {
            throw ValidationException::withMessages(['task' => 'У задания есть сообщения об исполнении. Дату выдачи и подразделение изменить нельзя.']);
        }
        if (! $task->exists) {
            $task->source = 'Назначаемая форма';
        }
        if (! $task->exists || $task->isDirty('division_id')) {
            $task->recipient = $recipient;
        }
        if (! $task->exists || $task->getOriginal('summary') === str($task->getOriginal('description'))->squish()->limit(250)->toString()) {
            $task->summary = str($task->description)->squish()->limit(250)->toString();
        }
        if ($task->exists && $task->isDirty()) {
            $task->journal_revision++;
        }
        try {
            $task->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['number' => 'Задание с таким номером и датой уже зарегистрировано.']);
        }
    }

    public function snapshot(DataEntryReport $report, MoonshineUser $user, array $rows): array
    {
        $published = $report->revisions()->where('status', 'completed')->first()?->snapshot;
        $previous = $published['registered_tasks'] ?? [];
        $registered = collect($previous)->pluck('task_id')->map(fn ($id): int => (int) $id)->sort()->values();
        $submitted = collect($rows)->pluck('task_id')->filter()->map(fn ($id) => (int) $id)->sort()->values();
        if ($registered->all() !== $submitted->all()) {
            throw ValidationException::withMessages(['tasks' => 'Зарегистрированные задания должны остаться в форме. Откройте её заново.']);
        }
        $divisions = Division::query()->whereKey(array_column($rows, 'division_id'))->pluck('name', 'id');
        $tasks = EmergencyTask::query()->where('registration_report_id', $report->id)
            ->whereKey($registered->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($tasks->count() !== $registered->count()) {
            throw ValidationException::withMessages(['tasks' => 'Состав заданий изменился. Откройте форму заново.']);
        }
        foreach ($rows as $index => $row) {
            $recipient = $divisions->get($row['division_id'] ?? null);
            if (isset($row['division_id']) && $recipient === null) {
                throw ValidationException::withMessages(["rows.tasks.$index.division_id" => 'Выбранное подразделение не существует.']);
            }
            if ($report->status === DataEntryReport::STATUS_DRAFT) {
                $rows[$index] = [...self::editorRow($row), 'recipient' => $recipient];

                continue;
            }
            $task = isset($row['task_id']) ? $tasks->get($row['task_id']) : new EmergencyTask;
            if (! $task->exists) {
                $task->registration_report_id = $report->id;
                $task->author_id = $user->id;
            }
            $this->publish($task, $row, $recipient);
            $rows[$index] = [...self::editorRow($task->attributesToArray()), 'recipient' => $task->recipient, 'task_id' => $task->id];
        }

        return ['registered_tasks' => $rows];
    }
}
