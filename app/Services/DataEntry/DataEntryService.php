<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntry\DailyOutputPlan;
use App\Models\DataEntry\LaborDailyEntry;
use App\Models\DataEntry\LaborMonthlyPlan;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use App\Models\ProductType;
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
        $query = DataEntryAssignment::query()->forDailyReport()
            ->when(! $user->canAccessAdmin(), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->where('is_active', true)
            ->whereIn('form_key', array_keys(config('data_entry.forms')))
            ->when(! $user->isSuperUser(), fn (Builder $query) => $query->where('division_id', $user->division_id ?? 0));

        return $query;
    }

    public function context(MoonshineUser $user, array $query): array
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
            ->when(config('data_entry.launch_date'), fn (Builder $q) => $q->where('created_at', '<',
                CarbonImmutable::parse($date, ReportingCalendar::ZONE)->addDay()->setTimezone(config('app.timezone'))))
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
        $journal = DataEntryReport::query()
            ->whereHas('assignment', fn (Builder $builder) => $builder->where('division_id', $division?->id ?? 0)->whereIn('form_key', array_keys(config('data_entry.forms'))))
            ->with(['assignment.division', 'updater'])->orderByDesc('report_date')->orderByDesc('updated_at')->limit(100)->get();
        $control = $divisions->map(fn (Division $item) => [
            'division' => $item->name,
            ...$this->counts($allAssignments->where('division_id', $item->id), $allReports),
        ])->all();

        return compact('date', 'division', 'divisions', 'assignments', 'reports', 'journal', 'control') + [
            'stats' => $this->counts($assignments, $reports),
        ];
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
        $definition = config('data_entry.forms.'.$assignment->form_key);
        abort_unless(is_array($definition), 404);
        if ($assignment->form_key === 'shift_output' && ! $assignment->division->shift_has_repair) {
            unset($definition['tables']['shifts']['fields']['repair_plan'], $definition['tables']['shifts']['fields']['repair_fact']);
        }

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
        $definition = $this->definition($report->assignment);
        $values = [];
        if (isset($definition['model'])) {
            $entry = $definition['model']::query()->where('report_id', $report->id)->first();
            $values = $entry === null ? [] : Arr::only($entry->attributesToArray(), array_keys($definition['fields']));
        }
        $rows = [];
        foreach ($definition['tables'] as $key => $table) {
            $rows[$key] = $table['model']::query()->where('report_id', $report->id)->orderBy('position')->get()
                ->map(fn ($entry): array => ['_row_id' => $entry->id, ...Arr::only($entry->attributesToArray(), array_keys($table['fields']))])
                ->all();
        }

        return ['values' => $values, 'rows' => $rows, 'no_events' => $report->no_events ?? []];
    }

    public function save(MoonshineUser $user, DataEntryAssignment $assignment, array $input): DataEntryReport
    {
        abort_if($assignment->form_key === 'emergency_updates' && ! config('data_entry.emergency_updates_enabled'), 403);
        abort_unless($this->canAccessDivision($user, (int) $assignment->division_id) && $assignment->is_active, 403);
        if (config('data_entry.launch_date')) {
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
            if ($assignment->form_key === 'emergency_updates') {
                EmergencyTask::query()->whereIn('id', array_column($data['rows']['updates'] ?? [], 'task_id'))
                    ->orderBy('id')->lockForUpdate()->get();
                $this->validateBusinessRules($assignment, $data);
            }
            $locked = DataEntryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            abort_unless($locked->is_active && $this->canAccessDivision($user, (int) $locked->division_id), 403);
            $report = DataEntryReport::query()->where('assignment_id', $locked->id)
                ->whereDate('report_date', $data['report_date'])->lockForUpdate()->first();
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

            if (isset($definition['model'])) {
                $definition['model']::query()->updateOrCreate(['report_id' => $report->id],
                    array_replace(array_fill_keys(array_keys($definition['fields']), null), $data['values'] ?? []));
            }
            foreach ($definition['tables'] as $key => $table) {
                $existing = $table['model']::query()->where('report_id', $report->id)->get()->keyBy('id');
                if ($assignment->form_key === 'equipment_daily') {
                    // Release unique division keys before replacing or swapping rows in this transaction.
                    foreach ($existing as $entry) {
                        $entry->nomen_division_id = null;
                        $entry->save();
                    }
                }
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
            $report->revisions()->create([
                'version' => $report->version, 'status' => $report->status, 'user_id' => $user->id,
                'snapshot' => $this->payload($report), 'reporting_date' => $reportingDate,
                'ingress_id' => request()->server('DASHBOARD_REQUEST_ID') ?: null,
            ]);

            return $report;
        });
    }

    public function validateBusinessRules(DataEntryAssignment $assignment, array $data): void
    {
        $errors = [];
        $values = $data['values'] ?? [];
        $completed = $data['intent'] === 'completed';
        $key = $assignment->form_key;
        $emergencyTasks = $key === 'emergency_updates'
            ? EmergencyTask::query()->where('division_id', $assignment->division_id)
                ->where('issue_date', '<=', $data['report_date'])
                ->whereIn('id', array_column($data['rows']['updates'] ?? [], 'task_id'))->get()->keyBy('id')
            : collect();
        if ($key === 'equipment_daily_division' && isset($values['total'], $values['repair'], $values['idle'])
            && $values['total'] < $values['repair'] + $values['idle']) {
            $errors['values.total'] = 'Ремонт и простой не могут превышать общее количество оборудования.';
        }
        $productDivisions = $key === 'production_plan'
            ? ProductType::query()->whereIn('id', array_column($data['rows']['items'] ?? [], 'product_type_id'))->pluck('product_division_id', 'id')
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
                $identifier = match ($key) {
                    'emergency_updates' => isset($row['task_id']) ? $row['task_id'].'|'.($row['position_number'] ?? 'task') : null,
                    'safety_events' => isset($row['event_number']) ? mb_strtolower(trim($row['event_number'])) : null,
                    'equipment_daily' => isset($row['nomen_division_id']) ? (int) $row['nomen_division_id'] : null,
                    'shift_output', 'shift_output_pdo' => $row['shift'] ?? null,
                    'production_plan' => isset($row['identifier'], $row['product_type_id'], $row['kind'])
                        ? $row['product_type_id'].'|'.$row['kind'].'|'.mb_strtolower(trim($row['identifier'])) : null,
                    'engine_tests' => isset($row['engine_number']) ? mb_strtolower(trim($row['engine_number'])) : null,
                    'packaging' => isset($row['station']) ? mb_strtolower(trim($row['station'])) : null,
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
                    if (isset($row['document_date']) && ($row['document_date'] > $data['report_date'] || $row['document_date'] < ($row['event_date'] ?? ''))) {
                        $errors["$path.document_date"] = 'Дата акта должна быть между датой происшествия и отчётной датой.';
                    }
                    if ($completed && (filled($row['document_number'] ?? null) !== filled($row['document_date'] ?? null)
                        || (filled($row['document_form'] ?? null) && blank($row['document_number'] ?? null)))) {
                        $errors["$path.document_number"] = 'Укажите номер и дату акта.';
                    }
                }
                if ($key === 'equipment_daily' && isset($row['total'], $row['planned_repair'], $row['unplanned_repair'])
                    && $row['total'] < $row['planned_repair'] + $row['unplanned_repair']) {
                    $errors["$path.total"] = 'Количество оборудования в ремонте превышает общее количество.';
                }
                if ($key === 'shift_output') {
                    $behind = collect(['new', 'repair'])->contains(
                        fn (string $prefix): bool => isset($row[$prefix.'_plan'], $row[$prefix.'_fact']) && $row[$prefix.'_fact'] < $row[$prefix.'_plan']
                    );
                    if ($completed && ($behind || ($row['deviations'] ?? 0) > 0)) {
                        foreach (['reason', 'responsible'] as $field) {
                            if (blank($row[$field] ?? null)) {
                                $errors["$path.$field"] = 'При отклонении укажите причину и виновника.';
                            }
                        }
                    }
                }
                if ($key === 'engine_tests' && $completed && ($row['state'] ?? null) === 'Снят с испытания') {
                    foreach (['removal_reason', 'responsible', 'measures', 'deadline'] as $field) {
                        if (blank($row[$field] ?? null)) {
                            $errors["$path.$field"] = 'Для снятого с испытания двигателя укажите причину, виновника, мероприятия и срок.';
                        }
                    }
                }
                if ($key === 'packaging' && isset($row['total'], $row['remaining']) && $row['remaining'] > $row['total']) {
                    $errors["$path.remaining"] = 'Остаток не может превышать общее количество транспортных мест.';
                }
                if ($key === 'emergency_daily' && $completed && ($row['state'] ?? null) === 'Просрочено' && blank($row['manager'] ?? null)) {
                    $errors["$path.manager"] = 'Для просроченного задания укажите руководителя.';
                }
                if ($key === 'production_plan') {
                    if (isset($row['product_type_id'], $row['product_division_id'])
                        && (int) $productDivisions->get($row['product_type_id']) !== (int) $row['product_division_id']) {
                        $errors["$path.product_type_id"] = 'Продукция не принадлежит выбранному направлению изделий.';
                    }
                    foreach (['assembly', 'testing'] as $stage) {
                        if (filled($row[$stage.'_start'] ?? null) && filled($row[$stage.'_end'] ?? null)
                            && $row[$stage.'_end'] < $row[$stage.'_start']) {
                            $errors["$path.{$stage}_end"] = 'Окончание этапа не может быть раньше начала.';
                        }
                    }
                    if (filled($row['shipment_date'] ?? null) && filled($row['actual_shipment_date'] ?? null)
                        && $row['actual_shipment_date'] < $row['shipment_date']) {
                        $errors["$path.actual_shipment_date"] = 'Окончание отгрузки не может быть раньше начала.';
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
        $ratio = static fn (float $fact, float $plan): float|string => $plan > 0 ? round($fact / $plan * 100, 1) : '—';

        return match ($report->assignment->form_key) {
            'attendance_daily' => isset($values['plan'], $values['actual']) ? [
                'Отсутствуют, чел.' => $values['absent'] ?? '—',
                'Явка, %' => $this->attendancePercent((int) $values['actual'], (int) $values['plan']),
            ] : [],
            'equipment_daily' => $this->equipmentMetrics($data['rows']['equipment'] ?? []),
            'equipment_daily_division' => isset($values['total'], $values['repair'], $values['idle']) ? [
                'Работает' => $values['total'] - $values['repair'] - $values['idle'],
                'В работе, %' => $ratio($values['total'] - $values['repair'] - $values['idle'], $values['total']),
            ] : [],
            'daily_output' => $this->outputMetrics($report, $values),
            'labor_daily' => $this->laborMetrics($report),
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

    private function equipmentMetrics(array $rows): array
    {
        if ($rows === [] || collect($rows)->contains(fn (array $row): bool => ! isset($row['total'], $row['planned_repair'], $row['unplanned_repair']))) {
            return [];
        }
        $total = array_sum(array_column($rows, 'total'));
        $working = $total - array_sum(array_column($rows, 'planned_repair')) - array_sum(array_column($rows, 'unplanned_repair'));

        return ['Работает' => $working, 'В работе, %' => $total > 0 ? round(100 * $working / $total, 1) : '—'];
    }

    private function outputMetrics(DataEntryReport $report, array $values): array
    {
        $plan = DailyOutputPlan::query()->whereHas('report', function ($query) use ($report): void {
            $query->where('status', DataEntryReport::STATUS_COMPLETED)->whereDate('report_date', $report->report_date)
                ->whereHas('assignment', fn ($assignment) => $assignment->where('division_id', $report->assignment->division_id)->where('form_key', 'daily_output_plan'));
        })->first();
        if (! $plan || ! isset($values['positions_fact'], $values['hours_fact'])) {
            return [];
        }

        return [
            'Выполнение по позициям, %' => $plan->positions_plan > 0 ? round($values['positions_fact'] / $plan->positions_plan * 100, 1) : '—',
            'Выполнение по нормо-часам, %' => (float) $plan->hours_plan > 0 ? round((float) $values['hours_fact'] / (float) $plan->hours_plan * 100, 1) : '—',
        ];
    }

    private function laborMetrics(DataEntryReport $report): array
    {
        $month = $report->report_date->copy()->startOfMonth();
        $plans = LaborMonthlyPlan::query()->with('nomenDivision')->whereNotNull('nomen_division_id')
            ->whereHas('report', function ($query) use ($report, $month): void {
                $query->where('status', DataEntryReport::STATUS_COMPLETED)->whereDate('report_date', $month)
                    ->whereHas('assignment', fn ($assignment) => $assignment->where('division_id', $report->assignment->division_id)->where('form_key', 'labor_monthly'));
            })->get()->keyBy('nomen_division_id');
        $totals = LaborDailyEntry::query()->with('nomenDivision')->whereNotNull('nomen_division_id')
            ->whereHas('report', function ($query) use ($report, $month): void {
                $query->where('status', DataEntryReport::STATUS_COMPLETED)
                    ->whereDate('report_date', '>=', $month)->whereDate('report_date', '<=', $report->report_date)
                    ->whereHas('assignment', fn ($assignment) => $assignment->where('division_id', $report->assignment->division_id)->where('form_key', 'labor_daily'));
            })->selectRaw('nomen_division_id, SUM(planned_hours) as planned, SUM(actual_hours) as actual')
            ->groupBy('nomen_division_id')->get()->keyBy('nomen_division_id');

        $metrics = [];
        foreach ($plans->keys()->merge($totals->keys())->unique() as $id) {
            $plan = $plans->get($id);
            $total = $totals->get($id);
            $name = ($plan ?? $total)->nomenDivision->name.' (#'.$id.')';
            $metrics[$name.' · План месяца, н-ч'] = $plan?->planned_hours ?? 'Месячный план не заполнен';
            $metrics[$name.' · План с начала месяца, н-ч (заполненные отчёты)'] = $total?->planned ?? '0.000';
            $metrics[$name.' · Факт с начала месяца, н-ч (заполненные отчёты)'] = $total?->actual ?? '0.000';
            $metrics[$name.' · Выполнение плана с начала месяца, %'] = (float) $total?->planned > 0
                ? round((float) $total->actual / (float) $total->planned * 100, 1) : '—';
        }

        return $metrics;
    }
}
