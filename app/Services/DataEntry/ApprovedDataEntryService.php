<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntry\LaborDailyEntry;
use App\Models\DataEntry\LaborMonthlyPlan;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovedDataEntryService
{
    public function __construct(private readonly DataEntryValidator $validator) {}

    public function supports(string $key): bool
    {
        return config("data_entry_approved.$key") !== null;
    }

    public function periodDate(string $key, string $date): string
    {
        return config("data_entry_approved.$key.period") === 'month'
            ? CarbonImmutable::parse($date)->startOfMonth()->toDateString()
            : $date;
    }

    public function payload(DataEntryReport $report): array
    {
        $definition = config('data_entry_approved.'.$report->assignment->form_key);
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
        $access = app(DataEntryService::class);
        abort_unless($access->canAccessDivision($user, (int) $assignment->division_id) && $assignment->is_active, 403);
        $definition = config('data_entry_approved.'.$assignment->form_key);
        abort_unless(is_array($definition), 404);
        $data = $this->validator->validate($input, $definition, $assignment->form_key);
        $data['report_date'] = $this->periodDate($assignment->form_key, $data['report_date']);
        $this->validateBusinessRules($assignment, $data);

        return DB::transaction(function () use ($user, $assignment, $definition, $data, $access): DataEntryReport {
            $locked = DataEntryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            abort_unless($locked->is_active && $access->canAccessDivision($user, (int) $locked->division_id), 403);
            $report = DataEntryReport::query()->where('assignment_id', $locked->id)
                ->whereDate('report_date', $data['report_date'])->lockForUpdate()->first();
            if (($report?->version ?? 0) !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'Отчёт уже изменён. Обновите страницу перед сохранением.']);
            }
            $report ??= new DataEntryReport(['assignment_id' => $locked->id, 'created_by' => $user->id]);
            $report->fill([
                'report_date' => $data['report_date'], 'status' => $data['intent'],
                'values' => null,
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
                'snapshot' => $this->payload($report),
            ]);

            return $report;
        });
    }

    private function validateBusinessRules(DataEntryAssignment $assignment, array $data): void
    {
        $errors = [];
        $values = $data['values'] ?? [];
        $completed = $data['intent'] === 'completed';
        $key = $assignment->form_key;
        if ($key === 'equipment_daily' && isset($values['total'], $values['planned_repair'], $values['unplanned_repair'])
            && $values['total'] < $values['planned_repair'] + $values['unplanned_repair']) {
            $errors['values.total'] = 'Количество оборудования в ремонте превышает общее количество.';
        }
        if ($key === 'labor_monthly' && isset($values['working_days'])
            && ($values['working_days'] < 1 || $values['working_days'] > CarbonImmutable::parse($data['report_date'])->daysInMonth)) {
            $errors['values.working_days'] = 'Укажите число рабочих дней от 1 до числа дней месяца.';
        }
        if ($key === 'labor_daily' && isset($values['elapsed_working_days'])
            && $values['elapsed_working_days'] > CarbonImmutable::parse($data['report_date'])->day) {
            $errors['values.elapsed_working_days'] = 'Число прошедших рабочих дней превышает число календарных дней.';
        }

        foreach ($data['rows'] ?? [] as $tableKey => $rows) {
            $identifiers = [];
            foreach ($rows as $index => $row) {
                $path = "rows.$tableKey.$index";
                $identifier = match ($key) {
                    'shift_output' => $row['shift'] ?? null,
                    'production_plan' => isset($row['identifier'], $row['product_type_id'], $row['kind'])
                        ? $row['product_type_id'].'|'.$row['kind'].'|'.mb_strtolower(trim($row['identifier'])) : null,
                    'engine_tests' => isset($row['engine_number']) ? mb_strtolower(trim($row['engine_number'])) : null,
                    'packaging' => isset($row['project']) ? mb_strtolower(trim($row['project'])) : null,
                    default => null,
                };
                if ($identifier !== null && in_array($identifier, $identifiers, true)) {
                    $errors[$path] = 'Эта запись уже присутствует в форме.';
                }
                $identifiers[] = $identifier;
                if ($key === 'shift_output') {
                    if (isset($row['equipment_total'], $row['equipment_repair'], $row['equipment_idle'])
                        && $row['equipment_total'] < $row['equipment_repair'] + $row['equipment_idle']) {
                        $errors["$path.equipment_total"] = 'Ремонт и простой не могут превышать общее количество оборудования.';
                    }
                    $behind = collect(['new', 'repair', 'transport'])->contains(
                        fn (string $prefix): bool => isset($row[$prefix.'_plan'], $row[$prefix.'_fact']) && $row[$prefix.'_fact'] < $row[$prefix.'_plan']
                    );
                    if ($completed && ($behind || ($row['deviations'] ?? 0) > 0)) {
                        foreach (['reason', 'responsible', 'measures'] as $field) {
                            if (blank($row[$field] ?? null)) {
                                $errors["$path.$field"] = 'При отклонении укажите причину, виновника и мероприятия.';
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
                    foreach (['assembly', 'testing'] as $stage) {
                        if (filled($row[$stage.'_start'] ?? null) && filled($row[$stage.'_end'] ?? null)
                            && $row[$stage.'_end'] < $row[$stage.'_start']) {
                            $errors["$path.{$stage}_end"] = 'Окончание этапа не может быть раньше начала.';
                        }
                    }
                }
                if ($key === 'quality_daily' && $tableKey === 'measures' && count($rows) > 1) {
                    $errors["rows.$tableKey"] = 'Укажите один общий остаток невыполненных мероприятий подразделения.';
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
                'Отсутствуют, чел.' => $values['plan'] - $values['actual'],
                'Явка, %' => $ratio($values['actual'], $values['plan']),
            ] : [],
            'equipment_daily' => isset($values['total'], $values['planned_repair'], $values['unplanned_repair']) ? [
                'Работает' => $values['total'] - $values['planned_repair'] - $values['unplanned_repair'],
                'В работе, %' => $ratio($values['total'] - $values['planned_repair'] - $values['unplanned_repair'], $values['total']),
            ] : [],
            'daily_output' => isset($values['positions_plan'], $values['positions_fact'], $values['hours_plan'], $values['hours_fact']) ? [
                'Выполнение по позициям, %' => $ratio($values['positions_fact'], $values['positions_plan']),
                'Выполнение по нормо-часам, %' => $ratio((float) $values['hours_fact'], (float) $values['hours_plan']),
            ] : [],
            'labor_daily' => $this->laborMetrics($report, $values),
            default => [],
        };
    }

    private function laborMetrics(DataEntryReport $report, array $values): array
    {
        $month = $report->report_date->copy()->startOfMonth();
        $plan = LaborMonthlyPlan::query()->whereHas('report', function ($query) use ($report, $month): void {
            $query->where('status', DataEntryReport::STATUS_COMPLETED)->whereDate('report_date', $month)
                ->whereHas('assignment', fn ($assignment) => $assignment->where('division_id', $report->assignment->division_id)->where('form_key', 'labor_monthly'));
        })->first();
        if (! $plan || ! $plan->working_days || ! isset($values['elapsed_working_days'])) {
            return ['Равномерный план' => 'Заполните месячный план'];
        }
        $totals = LaborDailyEntry::query()->whereHas('report', function ($query) use ($report, $month): void {
            $query->where('status', DataEntryReport::STATUS_COMPLETED)
                ->whereDate('report_date', '>=', $month)->whereDate('report_date', '<=', $report->report_date)
                ->whereHas('assignment', fn ($assignment) => $assignment->where('division_id', $report->assignment->division_id)->where('form_key', 'labor_daily'));
        })->selectRaw('SUM(planned_hours) as planned, SUM(actual_hours) as actual')->first();
        $evenPlan = (float) $plan->planned_hours * $values['elapsed_working_days'] / $plan->working_days;

        return [
            'План месяца, н-ч' => $plan->planned_hours,
            'План с начала месяца, н-ч (заполненные отчёты)' => $totals->planned ?? '0.000',
            'Факт с начала месяца, н-ч (заполненные отчёты)' => $totals->actual ?? '0.000',
            'Выполнение плана с начала месяца, %' => (float) $totals->planned > 0 ? round((float) $totals->actual / (float) $totals->planned * 100, 1) : '—',
            'Равномерный план, н-ч' => round($evenPlan, 3),
            'Выполнение равномерного плана, %' => $evenPlan > 0 ? round((float) $totals->actual / $evenPlan * 100, 1) : '—',
        ];
    }
}
