<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\DataEntryRevision;
use App\Models\Division;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DataEntryService
{
    public function __construct(private readonly DataEntryValidator $validator) {}

    public function canAccessDivision(MoonshineUser $user, int $divisionId): bool
    {
        return $user->canAccessAdmin() && $divisionId > 0 && ($user->isSuperUser() || (int) $user->division_id === $divisionId);
    }

    public function scopeAssignments(MoonshineUser $user): Builder
    {
        $query = DataEntryAssignment::query()
            ->when(! $user->canAccessAdmin(), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->where('is_active', true)
            ->whereIn('form_key', array_keys(config('data_entry.forms')))
            ->when(! $user->isSuperUser(), fn (Builder $query) => $query->where('division_id', $user->division_id ?? 0));

        return $query;
    }

    public function context(MoonshineUser $user, array $query, bool $monitoring = false): array
    {
        abort_unless($user->canAccessAdmin(), 403);

        $filters = Validator::make($query, [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'division_id' => ['nullable', 'integer', 'min:1'],
            'form' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        $date = $filters['date'] ?? (config('data_entry.launch_date')
            ? app(ReportingCalendar::class)->entryDate() : now(ReportingCalendar::ZONE)->toDateString());
        $divisions = Division::query()
            ->when(! $user->isSuperUser(), fn (Builder $builder) => $builder->whereKey($user->division_id ?? 0))
            ->orderBy('name')->get();
        $divisionId = $filters['division_id'] ?? $user->division_id ?? $divisions->first()?->id;
        if ($divisionId !== null) {
            abort_unless($this->canAccessDivision($user, (int) $divisionId), 403);
        }
        $division = $divisions->firstWhere('id', $divisionId);
        abort_if(isset($filters['division_id']) && ! $division, 404);

        $allAssignments = $this->scopeAssignments($user)->with('division')
            ->when($monitoring, fn (Builder $q) => $q->whereNotIn('form_key', DataEntryAssignment::eventKeys()))
            ->when(config('data_entry.launch_date') && ($monitoring || ! $user->isSuperUser()), fn (Builder $q) => $q->where(fn (Builder $eligible) => $eligible->whereIn('form_key', DataEntryAssignment::eventKeys())->orWhere('created_at', '<',
                CarbonImmutable::parse($date, ReportingCalendar::ZONE)->addDay()->setTimezone(config('app.timezone')))))
            ->get();
        $catalogueOrder = array_flip(array_keys(config('data_entry.forms')));
        $assignments = $allAssignments->where('division_id', $division?->id)
            ->sortBy(fn (DataEntryAssignment $assignment) => $catalogueOrder[$assignment->form_key])->values();
        $month = CarbonImmutable::parse($date)->startOfMonth()->toDateString();
        $allReports = DataEntryReport::query()->whereIn('assignment_id', $allAssignments->modelKeys())
            ->where(fn (Builder $builder) => $builder->whereDate('report_date', $date)->orWhereDate('report_date', $month))
            ->with('assignment')->get()->filter(
                fn (DataEntryReport $report): bool => $report->report_date->toDateString() === $this->periodDate($report->assignment->form_key, $date),
            )->toBase()->keyBy('assignment_id');
        $stateIds = $allAssignments->filter(fn (DataEntryAssignment $item): bool => config('data_entry.forms.'.$item->form_key.'.period') === 'state')->modelKeys();
        foreach ($this->latestStateReports($stateIds, $date) as $id => $stateReport) {
            if (! $allReports->has($id)) {
                $allReports->put($id, $stateReport);
            }
        }
        $reports = $allReports->only($assignments->modelKeys());
        $context = compact('date', 'division', 'divisions', 'assignments', 'reports') + [
            'stats' => $this->counts($assignments, $reports),
        ];
        if (! $monitoring) {
            return $context;
        }
        abort_unless($user->isSuperUser(), 403);
        $journal = DataEntryReport::query()
            ->whereHas('assignment', fn (Builder $builder) => $builder->where('division_id', $division?->id ?? 0)->whereIn('form_key', array_keys(config('data_entry.forms') + config('data_entry.archived_forms'))))
            ->withExists(['revisions as has_publication' => fn (Builder $builder) => $builder->where('status', DataEntryReport::STATUS_COMPLETED)])
            ->with(['assignment.division', 'updater'])->orderByDesc('report_date')->orderByDesc('updated_at')->limit(100)->get();
        $control = $divisions->map(fn (Division $item) => [
            'division' => $item->name,
            ...$this->counts($allAssignments->where('division_id', $item->id), $allReports),
        ])->all();

        return $context + compact('journal', 'control');
    }

    public function deleteReport(DataEntryReport $report, int $version): void
    {
        $assignment = $report->assignment;
        $definition = $this->definition($assignment);
        DB::transaction(function () use ($report, $assignment, $version, $definition): void {
            Division::query()->lockForUpdate()->findOrFail($assignment->division_id);
            $report = DataEntryReport::query()->lockForUpdate()->findOrFail($report->id);
            if ($report->version !== $version) {
                throw ValidationException::withMessages(['version' => 'Запись изменилась. Проверьте её перед удалением.']);
            }
            if ($assignment->form_key === 'quality_positions' && $report->revisions()->where('status', DataEntryReport::STATUS_COMPLETED)->exists()) {
                throw ValidationException::withMessages(['report' => 'Опубликованные позиции удаляются по отдельности в журнале «Позиции актов брака».']);
            }

            $versions = DB::table('form_versions')->whereIn('revision_id', $report->revisions()->reorder()->select('id'))->pluck('id');
            if ($versions->isNotEmpty()) {
                $tables = array_column($definition['tables'], 'table');
                if (isset($definition['table'])) {
                    $tables[] = $definition['table'];
                }
                if ($assignment->form_key === 'emergency_updates') {
                    $tables[] = 'entry_emergency_updates';
                }
                foreach (array_unique($tables) as $table) {
                    DB::table($table)->whereIn('form_version_id', $versions)->delete();
                }
                DB::table('published_report_forms')->whereIn('form_version_id', $versions)->delete();
                DB::table('form_versions')->whereIn('id', $versions)->delete();
            }

            $taskIds = $assignment->form_key === 'emergency_updates'
                ? $report->revisions()->where('status', DataEntryReport::STATUS_COMPLETED)->get(['snapshot'])
                    ->flatMap(fn ($revision) => array_column($revision->snapshot['registered_tasks'] ?? [], 'task_id'))->unique()->values()->all()
                : [];
            $report->delete();
            if ($taskIds === []) {
                return;
            }
            $tasks = EmergencyTask::query()->whereKey($taskIds)->orderBy('id')->lockForUpdate()->get(['id']);
            if (DB::table('entry_emergency_updates')->whereIn('task_id', $tasks->modelKeys())->exists()) {
                throw ValidationException::withMessages(['report' => 'На задания этой записи ссылается журнал исполнения. Сначала удалите связанные записи исполнения.']);
            }
            EmergencyTask::query()->whereKey($tasks->modelKeys())->forceDelete();
        });
    }

    public function latestStateReports(array $assignmentIds, string $date): Collection
    {
        $latest = DB::table('data_entry_reports')->select('assignment_id')->selectRaw('MAX(report_date) as effective_date')
            ->whereIn('assignment_id', $assignmentIds)->where('status', DataEntryReport::STATUS_COMPLETED)
            ->where('report_date', '<', CarbonImmutable::parse($date)->addDay()->toDateString())->groupBy('assignment_id');

        return DataEntryReport::query()->joinSub($latest, 'latest_state', fn ($join) => $join
            ->on('data_entry_reports.assignment_id', '=', 'latest_state.assignment_id')
            ->on('data_entry_reports.report_date', '=', 'latest_state.effective_date'))
            ->select('data_entry_reports.*')->with('assignment.division')->get()->keyBy('assignment_id');
    }

    public function updateAssignments(MoonshineUser $user, array $input): int
    {
        abort_unless($user->isSuperUser(), 403);
        $data = Validator::make($input, [
            'division_id' => ['required', 'integer', Rule::exists('divisions', 'id')],
            'forms' => ['nullable', 'array', 'max:'.count(config('data_entry.forms'))],
            'forms.*' => ['required', 'string', 'distinct', Rule::in(array_keys(config('data_entry.forms')))],
        ])->validate();

        DB::transaction(function () use ($data): void {
            Division::query()->lockForUpdate()->findOrFail($data['division_id']);
            $forms = $data['forms'] ?? [];
            DataEntryAssignment::query()->where('division_id', $data['division_id'])
                ->whereNotIn('form_key', $forms)->update(['is_active' => false]);
            foreach ($forms as $formKey) {
                DataEntryAssignment::query()->updateOrCreate([
                    'division_id' => $data['division_id'], 'form_key' => $formKey,
                ], ['is_active' => true]);
            }
        });

        return (int) $data['division_id'];
    }

    private function counts(Collection $assignments, Collection $reports): array
    {
        $selectedReports = $reports->only($assignments->pluck('id')->all());

        return [
            'total' => $assignments->count(),
            'empty' => $assignments->count() - $selectedReports->count(),
            'draft' => $selectedReports->where('status', DataEntryReport::STATUS_DRAFT)->count(),
            'completed' => $selectedReports->where('status', DataEntryReport::STATUS_COMPLETED)->count(),
        ];
    }

    public function definition(DataEntryAssignment $assignment): array
    {
        if ($assignment->form_key === 'emergency_updates' && config('data_entry.emergency_updates_enabled')) {
            return config('data_entry.emergency_execution');
        }
        $definition = config('data_entry.forms.'.$assignment->form_key) ?? config('data_entry.archived_forms.'.$assignment->form_key);
        abort_unless(is_array($definition), 404);

        return $definition;
    }

    public function periodDate(string $key, string $date): string
    {
        return config("data_entry.forms.$key.period") === 'month'
            ? CarbonImmutable::parse($date)->startOfMonth()->toDateString()
            : $date;
    }

    public function payload(DataEntryReport $report): array
    {
        if ($report->assignment->form_key === 'quality_positions') {
            return $report->status === DataEntryReport::STATUS_DRAFT
                ? ($report->revisions()->first()?->snapshot ?? ['values' => [], 'rows' => [], 'no_events' => []])
                : ['values' => [], 'rows' => [], 'no_events' => []];
        }
        if ($report->assignment->isEmergencyRegister()) {
            return ['values' => [], 'rows' => ['tasks' => array_map(EmergencyTaskRegister::editorRow(...), $report->revisions()->first()?->snapshot['registered_tasks'] ?? [])], 'no_events' => []];
        }
        $definition = $this->definition($report->assignment);
        $values = [];
        if (isset($definition['model'])) {
            $entry = $definition['model']::query()->where('report_id', $report->id)->first();
            $values = $entry === null ? [] : Arr::only($entry->attributesToArray(), array_keys($definition['fields']));
        }
        $rows = [];
        $journalRowKeys = [];
        foreach ($definition['tables'] as $key => $table) {
            $entries = $table['model']::query()->where('report_id', $report->id)->orderBy('position')->get();
            $rows[$key] = $entries
                ->map(fn ($entry): array => ['_row_id' => $entry->id, ...Arr::only($entry->attributesToArray(), array_keys($table['fields']))])
                ->all();
            if (in_array($report->assignment->form_key, ['safety_events', 'fan_daily_fact'], true)) {
                $journalRowKeys[$key] = $entries->map(fn ($entry): string => (string) ($entry->journal_key ?? $entry->id))->all();
            }
        }

        return ['values' => $values, 'rows' => $rows, 'no_events' => $report->no_events ?? []]
            + ($journalRowKeys === [] ? [] : ['journal_row_keys' => $journalRowKeys]);
    }

    public function save(MoonshineUser $user, DataEntryAssignment $assignment, array $input): DataEntryReport
    {
        abort_unless(config('data_entry.forms.'.$assignment->form_key), 404);
        abort_unless($this->canAccessDivision($user, (int) $assignment->division_id) && $assignment->is_active, 403);
        if ($assignment->form_key === 'quality_positions') {
            $today = now(ReportingCalendar::ZONE)->toDateString();
            $date = Validator::make($input, ['report_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.$today]])->validate()['report_date'];
            abort_unless($user->isSuperUser() || $date === $today, 403);

            return $this->saveForm($user, $assignment, $input);
        }
        if (in_array($assignment->form_key, DataEntryAssignment::eventKeys(), true) && ! $user->isSuperUser() && config('data_entry.launch_date')) {
            abort_unless(($input['report_date'] ?? null) === now(ReportingCalendar::ZONE)->toDateString(), 403);

            return $this->saveForm($user, $assignment, $input);
        }
        if (! $user->isSuperUser() && config('data_entry.launch_date')) {
            $date = Validator::make($input, ['report_date' => ['required', 'date_format:Y-m-d']])->validate()['report_date'];
            abort_if($assignment->created_at?->timezone(ReportingCalendar::ZONE)->toDateString() > $date, 403);

            return app(ReportWindowLock::class)->write($assignment->division_id, $date,
                fn (): DataEntryReport => $this->saveForm($user, $assignment, $input));
        }

        return $this->saveForm($user, $assignment, $input);
    }

    private function saveForm(MoonshineUser $user, DataEntryAssignment $assignment, array $input): DataEntryReport
    {
        $definition = $this->definition($assignment);
        $data = $this->validator->validate($input, $definition, $assignment->form_key);
        $reportingDate = $data['report_date'];
        $data['report_date'] = $this->periodDate($assignment->form_key, $data['report_date']);
        $this->validateBusinessRules($assignment, $data);

        return DB::transaction(function () use ($user, $assignment, $definition, $data, $reportingDate): DataEntryReport {
            Division::query()->lockForUpdate()->findOrFail($assignment->division_id);
            if (isset($data['rows']['updates']) && $assignment->form_key === 'emergency_updates') {
                EmergencyTask::query()->whereIn('id', array_column($data['rows']['updates'] ?? [], 'task_id'))
                    ->orderBy('id')->lockForUpdate()->get();
                $this->validateBusinessRules($assignment, $data);
            }
            $locked = DataEntryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            abort_unless($locked->is_active && $this->canAccessDivision($user, (int) $locked->division_id), 403);
            $report = DataEntryReport::query()->where('assignment_id', $locked->id)
                ->whereDate('report_date', $data['report_date'])->lockForUpdate()->first();
            if ($locked->form_key === 'attendance_daily' && config('data_entry.launch_date') && ! $user->isSuperUser() && $report !== null
                && ($report->status === DataEntryReport::STATUS_COMPLETED
                    || $report->revisions()->where('status', DataEntryReport::STATUS_COMPLETED)->exists())) {
                abort(403, 'Подтверждённую явку может исправить только администратор.');
            }
            if (($report?->version ?? 0) !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'Отчёт уже изменён. Обновите страницу перед сохранением.']);
            }
            $report ??= new DataEntryReport(['assignment_id' => $locked->id, 'created_by' => $user->id]);
            $report->fill([
                'report_date' => $data['report_date'], 'status' => $data['intent'],
                'no_events' => collect($definition['tables'])->map(fn (array $table, string $key): bool => (bool) ($data['no_events'][$key] ?? false))->all(),
                'version' => (int) $data['version'] + 1, 'updated_by' => $user->id,
                'completed_at' => $data['intent'] === DataEntryReport::STATUS_COMPLETED ? now() : null,
            ])->save();

            $snapshot = $this->storeEntries($report, $definition, $data, $user);
            $revision = $report->revisions()->create([
                'version' => $report->version, 'status' => $report->status, 'user_id' => $user->id,
                'snapshot' => $snapshot, 'reporting_date' => $reportingDate,
                'ingress_id' => request()->server('DASHBOARD_REQUEST_ID') ?: null,
            ]);

            if ($report->status === DataEntryReport::STATUS_COMPLETED && ! $locked->isEmergencyRegister() && $locked->form_key !== 'quality_positions') {
                app(DailyReportPublication::class)->publishForm($locked, $revision, $reportingDate, $user);
            }

            return $report;
        });
    }

    private function storeEntries(DataEntryReport $report, array $definition, array $data, MoonshineUser $user): array
    {
        if ($report->assignment->form_key === 'quality_positions') {
            return app(QualityPositionRegister::class)->snapshot($report, $data['rows']['positions'] ?? [], $user);
        }
        if ($report->assignment->isEmergencyRegister()) {
            return app(EmergencyTaskRegister::class)->snapshot($report, $user, $data['rows']['tasks']);
        }
        if (isset($definition['model'])) {
            $definition['model']::query()->updateOrCreate(['report_id' => $report->id],
                array_replace(array_fill_keys(array_keys($definition['fields']), null), $data['values'] ?? []));
        }
        foreach ($definition['tables'] as $key => $table) {
            $existing = $table['model']::query()->where('report_id', $report->id)->get()->keyBy('id');
            $retained = [];
            foreach ($data['rows'][$key] ?? [] as $position => $row) {
                $id = $row['_row_id'] ?? null;
                if ($id !== null && ! $existing->has($id)) {
                    throw ValidationException::withMessages(["rows.$key" => 'Строка не принадлежит этому отчёту. Обновите страницу.']);
                }
                $entry = $id === null ? new $table['model'](['report_id' => $report->id]) : $existing->get($id);
                $entry->fill([
                    ...array_fill_keys(array_keys($table['fields']), null),
                    ...Arr::except($row, ['_row_id']), 'position' => $position,
                ])->save();
                $retained[] = $entry->id;
            }
            $table['model']::query()->where('report_id', $report->id)->whereNotIn('id', $retained)->delete();
        }

        return $this->payload($report);
    }

    public function correctPublished(
        string $form,
        object $record,
        DataEntryReport $report,
        MoonshineUser $user,
        ?array $input,
    ): ?array {
        $assignment = $report->assignment;
        $definition = $this->definition($assignment);
        $published = $report->revisions()->findOrFail($record->revision_id)->snapshot;
        $working = $this->payload($report);
        $isDraft = $report->status === DataEntryReport::STATUS_DRAFT;
        $date = $record->report_date;
        $table = match ($form) {
            'safety_events' => 'events',
            'fan_daily_fact' => 'releases',
            default => null,
        };
        $empty = false;
        if ($table === null) {
            $published['values'] = $input ?? [];
            $working['values'] = $published['values'];
            $empty = $input === null;
        } else {
            $tableName = $definition['tables'][$table]['table'];
            $frozen = DB::table($tableName)->where('form_version_id', $record->form_version_id)->orderBy('position')->get();
            $journalKeys = [];
            $published['rows'][$table] = $frozen->map(function (object $row) use ($definition, $published, $table, &$journalKeys): array {
                $workingId = $published['rows'][$table][$row->position]['_row_id'] ?? null;
                $journalKeys[] = (string) ($row->journal_key ?? $workingId ?? '-'.$row->id);

                return Arr::only((array) $row, array_keys($definition['tables'][$table]['fields']))
                    + ($workingId === null ? [] : ['_row_id' => $workingId]);
            })->all();
            $position = $frozen->search(fn (object $row): bool => $row->id === $record->id);
            $original = $published['rows'][$table][$position];
            $rowId = $original['_row_id'] ?? null;
            $replacement = $input === null ? null : array_replace($original, $input);
            array_splice($published['rows'][$table], $position, 1, $replacement === null ? [] : [$replacement]);
            $journalKey = $journalKeys[$position];
            if ($replacement === null) {
                array_splice($journalKeys, $position, 1);
            }
            $empty = $published['rows'][$table] === [];
            $workingPosition = $rowId === null
                ? ($isDraft ? false : ($position < count($working['rows'][$table]) ? $position : false))
                : array_search((int) $rowId, array_column($working['rows'][$table], '_row_id'), true);
            if ($workingPosition === false) {
                $identity = $form === 'safety_events' ? 'event_number' : 'release_key';
                $workingPosition = collect($working['rows'][$table])->search(fn (array $candidate): bool => filled($original[$identity] ?? null)
                    && mb_strtolower($candidate[$identity] ?? '') === mb_strtolower($original[$identity]));
            }

            if ($workingPosition !== false) {
                array_splice($working['rows'][$table], $workingPosition, 1, $replacement === null ? [] : [
                    array_replace($working['rows'][$table][$workingPosition], Arr::except($replacement, '_row_id')),
                ]);
            } elseif ($replacement !== null) {
                $working['rows'][$table][] = Arr::except($replacement, '_row_id');
            }
            if ($replacement !== null || $working['rows'][$table] !== []) {
                $working['no_events'][$table] = false;
            }
        }

        if (! $empty) {
            $published = $this->validateCorrection($form, $definition, $published, $date);
        } else {
            $published['journal_empty'] = true;
        }
        if ($table === null && $empty) {
            $definition['model']::query()->where('report_id', $report->id)->delete();
        } else {
            if ($table === null) {
                $working['values'] = $published['values'];
            }
            $working = $this->storeEntries($report, $definition, $working, $user);
        }

        $after = null;
        if ($input !== null) {
            if ($table === null) {
                $after = $published['values'];
            } else {
                $newPosition = $workingPosition === false ? count($working['rows'][$table]) - 1 : $workingPosition;
                $workingId = $working['rows'][$table][$newPosition]['_row_id'];
                $published['rows'][$table][$position]['_row_id'] = $workingId;
                DB::table($tableName)->where('id', $workingId)->update(['journal_key' => $journalKey]);
                $working['journal_row_keys'][$table][$newPosition] = $journalKey;
                $after = Arr::except($published['rows'][$table][$position], '_row_id');
            }
        }
        if ($table !== null) {
            $published['journal_row_keys'][$table] = $journalKeys;
        }
        $revision = $this->journalRevision($report, $user, $published, $date, DataEntryReport::STATUS_COMPLETED);
        app(DailyReportPublication::class)->publishForm($assignment, $revision, $date, $user);
        if ($isDraft && $table !== null) {
            $this->journalRevision($report, $user, $working, $date, DataEntryReport::STATUS_DRAFT);
        }

        return $after;
    }

    public function validateCorrection(string $form, array $definition, array $payload, string $date, bool $complete = true): array
    {
        return Arr::only($this->validator->validate([
            ...$payload, 'report_date' => $date, 'version' => 0,
            'intent' => $complete ? 'completed' : 'draft', 'payload_complete' => 1,
        ], $definition, $form), ['values', 'rows', 'no_events']);
    }

    public function journalRevision(DataEntryReport $report, MoonshineUser $user, array $payload, string $date, string $status): DataEntryRevision
    {
        $report->update([
            'version' => $report->version + 1, 'status' => $status, 'updated_by' => $user->id,
            'no_events' => $payload['no_events'] ?? [],
            'completed_at' => $status === DataEntryReport::STATUS_COMPLETED ? now() : null,
        ]);

        return $report->revisions()->create([
            'version' => $report->version, 'status' => $status, 'user_id' => $user->id,
            'snapshot' => $payload, 'reporting_date' => $date,
            'ingress_id' => request()->server('DASHBOARD_REQUEST_ID') ?: null,
        ]);
    }

    public function validateBusinessRules(DataEntryAssignment $assignment, array $data): void
    {
        $errors = [];
        $completed = $data['intent'] === 'completed';
        if ($assignment->isEmergencyRegister()) {
            return;
        }
        $key = $assignment->form_key;
        $emergencyTasks = $key === 'emergency_updates'
            ? EmergencyTask::query()->where('division_id', $assignment->division_id)
                ->where('issue_date', '<=', $data['report_date'])
                ->whereIn('id', array_column($data['rows']['updates'] ?? [], 'task_id'))->get()->keyBy('id')
            : collect();
        foreach ($data['rows'] ?? [] as $tableKey => $rows) {
            $identifiers = [];
            foreach ($rows as $index => $row) {
                $path = "rows.$tableKey.$index";
                if ($key === 'emergency_updates') {
                    $task = $emergencyTasks->get($row['task_id'] ?? null);
                    if (isset($row['task_id']) && ! $task) {
                        $errors["$path.task_id"] = 'Выберите задание своего подразделения, выданное не позже отчётных суток.';
                    }
                    if ($task && isset($row['position_number']) && $row['position_number'] > count($task->positions ?? [])) {
                        $errors["$path.position_number"] = 'Такой позиции в задании нет.';
                    }
                    if ($completed && filled($row['new_due_date'] ?? null) && blank($row['due_basis'] ?? null)) {
                        $errors["$path.due_basis"] = 'Укажите основание изменения установленного срока.';
                    }
                    if ($completed && ($row['state'] ?? null) === 'Выполнено' && blank($row['actual_date'] ?? null)) {
                        $errors["$path.actual_date"] = 'Укажите дату фактического выполнения.';
                    }
                    if (isset($row['actual_date']) && ($row['actual_date'] > $data['report_date'] || ($task && $row['actual_date'] < $task->issue_date))) {
                        $errors["$path.actual_date"] = 'Фактическая дата должна быть между выдачей задания и отчётными сутками.';
                    }
                }
                if ($key === 'quality_act_link' && isset($row['record_id'])
                    && ! DB::table('quality_act_records')->where('id', $row['record_id'])->where('act_date', '<=', $data['report_date'])->exists()) {
                    $errors["$path.record_id"] = 'Выберите запись реестра с датой акта не позже отчётных суток.';
                }
                if ($key === 'fan_daily_fact' && filled($row['release_key'] ?? null)) {
                    [$planned, $model] = array_pad(explode(' | ', $row['release_key'], 2), 2, null);
                    $release = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $planned) && $model !== null
                        ? DB::table('fan_schedule_rows')->where('planned_date', $planned)->where('model', $model)->first() : null;
                    if (! $release || $release->model !== $model || $release->planned_date !== $planned) {
                        $errors["$path.release_key"] = 'Выберите существующий выпуск из графика.';
                    } elseif ($completed && $release->actual_date !== null && $release->actual_date >= $data['report_date']) {
                        $errors["$path.release_key"] = 'За эту дату выпуск уже учтён в исходном графике. Выберите другую строку или дату.';
                    }
                }
                $identifier = match ($key) {
                    'emergency_updates' => isset($row['task_id']) ? $row['task_id'].'|'.($row['position_number'] ?? 'task') : null,
                    'safety_events' => isset($row['event_number']) ? mb_strtolower(trim($row['event_number'])) : null,
                    default => null,
                };
                if ($identifier !== null && in_array($identifier, $identifiers, true)) {
                    $errors[$path] = 'Эта запись уже присутствует в форме.';
                }
                $identifiers[] = $identifier;
                if ($key === 'safety_events') {
                    if (isset($row['event_date']) && $row['event_date'] > $data['report_date']) {
                        $errors["$path.event_date"] = 'Дата происшествия не может быть позже отчётной даты.';
                    }
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function metrics(DataEntryReport $report, ?array $data = null): array
    {
        $data ??= $this->payload($report);
        $values = $data['values'];

        return match ($report->assignment->form_key) {
            'attendance_daily' => isset($values['plan'], $values['actual']) ? [
                'Отсутствуют, чел.' => $values['plan'] - $values['actual'],
                'Явка, %' => $this->attendancePercent((int) $values['actual'], (int) $values['plan']),
            ] : [],
            default => [],
        };
    }

    private function attendancePercent(int $actual, int $plan): float|string
    {
        if ($plan <= 0) {
            return '—';
        }
        $raw = $actual / $plan * 100;
        for ($digits = 2; $digits < 10; $digits++) {
            $rounded = round($raw, $digits);
            if ($actual === $plan || $rounded !== 100.0) {
                return $rounded;
            }
        }

        return $raw;
    }
}
