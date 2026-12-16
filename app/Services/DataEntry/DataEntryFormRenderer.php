<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\EmergencyTask;
use App\MoonShine\Fields\ModalRows;
use App\MoonShine\Pages\DataEntryPage;
use App\Services\Dashboard\EmergencyQuery;
use App\Services\Dashboard\FanScheduleQuery;
use App\Services\Dashboard\PublishedSsz;
use App\Services\Dashboard\QualityQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use MoonShine\Support\DTOs\Select\Option;
use MoonShine\Support\Enums\HttpMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Badge;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Field;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Switcher;
use MoonShine\UI\Fields\Text;
use MoonShine\UI\Fields\Textarea;

class DataEntryFormRenderer
{
    private array $options = [];

    public function __construct(private readonly DataEntryService $service) {}

    public function deleteButton(): ActionButton
    {
        return ActionButton::make('Удалить', static fn (array|DataEntryReport $item): string => route('moonshine.data-entry.destroy', $item['id']))
            ->error()->withConfirm(
                title: static fn (array|DataEntryReport $item): string => 'Удалить запись за '.$item['report_date']->format('d.m.Y').'?',
                content: 'Все версии этой записи и внесённые через неё данные будут удалены. Отменить удаление нельзя.',
                button: 'Удалить запись',
                fields: static fn (array|DataEntryReport $item): array => [Hidden::make('version')->setValue($item['version'])],
                method: HttpMethod::DELETE,
            );
    }

    public function render(DataEntryAssignment $assignment, ?DataEntryReport $report, string $date, array $window = []): Box
    {
        $definition = $this->service->definition($assignment);
        $prefix = 'entries.'.$assignment->id;
        if (old($prefix.'.report_date') !== null && old($prefix.'.report_date') !== $date) {
            request()->session()->forget('_old_input.'.$prefix);
        }
        $values = $report === null ? ['values' => [], 'rows' => [], 'no_events' => []] : $this->service->payload($report);
        $carried = ($definition['period'] ?? 'day') === 'state' && $report !== null && $report->report_date->toDateString() !== $date;
        if ($carried) {
            foreach ($values['rows'] as &$rows) {
                foreach ($rows as &$row) {
                    unset($row['_row_id']);
                }
                unset($row);
            }
            unset($rows);
        }
        $values += [
            'assignment_id' => $assignment->id, 'report_date' => $date,
            'version' => old($prefix.'.version', $carried ? 0 : ($report?->version ?? 0)),
        ];
        $fields = [
            Hidden::make($prefix.'.assignment_id'),
            Hidden::make($prefix.'.report_date'),
            Hidden::make($prefix.'.version'),
        ];

        if ($assignment->form_key === 'emergency_updates' && ! $assignment->isEmergencyRegister()) {
            $tasks = app(EmergencyQuery::class)->choices($assignment->division_id, $date);
            $this->options['emergency_task'] = $tasks->mapWithKeys(fn (EmergencyTask $task): array => [$task->id => '№ '.$task->number.' · '.$task->issue_date.' · '.$task->summary])->all();
            $fields[] = FlexibleRender::make(view('moonshine.emergency-help', [
                'tasks' => $tasks, 'registerUrl' => app(DataEntryPage::class)->getUrl().'#emergency-entry',
            ]));
        }

        if (in_array($assignment->form_key, ['ssz_plan', 'ssz_fact'], true)) {
            $isPlanner = $assignment->form_key === 'ssz_plan';
            $published = app(PublishedSsz::class)->rows($date, $date, $isPlanner ? null : $assignment->division_id);
            $fields[] = FlexibleRender::make(view('moonshine.ssz-counterpart', [
                'isPlanner' => $isPlanner, 'rows' => $published, 'assignment' => $assignment,
                'fact' => old($prefix.'.values.fact', $values['values']['fact'] ?? null),
            ]));
        }
        if ($assignment->form_key === 'attendance_daily') {
            $numbers = [];
            foreach (['plan', 'actual', 'unexcused'] as $key) {
                $numbers[] = $this->field($definition['fields'][$key], $prefix.'.values.'.$key);
            }
            $fields[] = Grid::make([
                Column::make($numbers, 6, 12),
                Column::make([$this->field($definition['fields']['comment'], $prefix.'.values.comment')], 6, 12),
            ]);
        } elseif ($definition['fields'] !== []) {
            $fields[] = Grid::make(collect($definition['fields'])->map(
                fn (array $field, string $key): Column => Column::make([$this->field($field, $prefix.'.values.'.$key)], 6),
            )->values()->all());
        }
        foreach ($definition['tables'] as $key => $table) {
            if ($assignment->form_key === 'quality_act_link') {
                $fields[] = FlexibleRender::make(view('moonshine.quality-act-link', [
                    'assignment' => $assignment, 'prefix' => $prefix, 'values' => $values,
                    'records' => app(QualityQuery::class)->choices($date),
                ]));

                continue;
            }
            $rowFields = collect($table['fields'])->map(fn (array $field, string $column): Field => $this->field($field, $column))->values()->all();
            if ($assignment->isEmergencyRegister()) {
                $fields[] = ModalRows::make($table['title'], $prefix.'.rows.'.$key)->emergencyTasks($date)
                    ->fields($rowFields)->creatable(limit: $table['max_rows']);

                continue;
            }
            array_unshift($rowFields, Hidden::make('_row_id'));
            if ($assignment->form_key === 'safety_events') {
                $fields[] = ModalRows::make('Карточка происшествия', $prefix.'.rows.'.$key)->safetyJournal()->fields($rowFields)->creatable(limit: 200);

                continue;
            }
            if ($assignment->form_key === 'fan_daily_fact') {
                $fields[] = ModalRows::make($table['title'], $prefix.'.rows.'.$key)->fields($rowFields)->creatable(limit: 200);

                continue;
            }
            if ($assignment->form_key === 'quality_positions') {
                $fields[] = ModalRows::make($table['title'], $prefix.'.rows.'.$key)->qualityPositions()
                    ->fields($rowFields)->creatable(limit: $table['max_rows']);

                continue;
            }
            $fields[] = Box::make(e($table['title']), [
                Switcher::make('Нет данных', $prefix.'.no_events.'.$key)
                    ->hint('Отметьте отсутствие событий, если строк нет.'),
                ModalRows::make($table['title'], $prefix.'.rows.'.$key)->fields($rowFields)
                    ->creatable(limit: 200)
                    ->hint('Подтверждённые строки сохраняются в базу вместе с формой.'),
            ]);
        }
        if ($definition['tables'] !== []) {
            $fields[] = Hidden::make($prefix.'.modal_rows')->setValue(1);
        }
        $fields[] = Hidden::make($prefix.'.payload_complete')->setValue(1);

        $period = ($definition['period'] ?? 'day') === 'month'
            ? 'Месяц: '.CarbonImmutable::parse($date)->format('m.Y')
            : 'Дата: '.CarbonImmutable::parse($date)->format('d.m.Y');
        $components = [
            Flex::make([
                // Badge::make(e($assignment->division->name), 'gray'),
                Badge::make($period, 'gray')->customAttributes($assignment->isEmergencyRegister() ? ['id' => 'emergency-entry'] : []),
                ...($definition['period'] === 'event' && ! $report ? [Badge::make('По мере необходимости', 'gray')] : [$this->statusBadge($report?->status)]),
            ])->justifyAlign('start'),
        ];
        if ($window && in_array($definition['period'], ['state', 'month'], true)) {
            $components[] = Alert::make()->content('Проверьте значения за '.CarbonImmutable::parse($date)->format('d.m.Y').'. Для ежедневного подтверждения сохраните форму.');
        } elseif ($carried) {
            $components[] = Alert::make()->content('Действуют данные от '.$report->report_date->format('d.m.Y').'. Повторное заполнение не требуется. Сохраняйте форму только при изменении состояния.');
        }
        $description = ($window ? ($definition['reporting_description'] ?? null) : null) ?? ($definition['description'] ?? null);
        if (filled($description)) {
            $components[] = Alert::make()->content(e($description));
        }
        $components[] = FormBuilder::make(route('moonshine.data-entry.save', ['assignment' => $assignment->id, ...$window]))
            ->name('data-entry-'.$assignment->id)->errorsAbove(false)
            ->fields($fields)->fill(['entries' => [$assignment->id => $values]])
            ->submit('Сохранить черновик', ['name' => 'entries['.$assignment->id.'][intent]', 'value' => 'draft', 'formnovalidate' => true])
            ->buttons([
                ActionButton::make(match ($assignment->form_key) {
                    'quality_positions' => 'Опубликовать позиции',
                    'fan_daily_fact' => 'Опубликовать выпуск',
                    'emergency_updates' => 'Опубликовать задания',
                    default => 'Сохранить форму',
                })->primary()->customAttributes([
                    'type' => 'submit', 'name' => 'entries['.$assignment->id.'][intent]', 'value' => 'completed',
                ]),
            ]);
        if (isset($definition['resource']) && ($assignment->form_key === 'quality_positions' || request()->user()?->isSuperUser())) {
            $components[] = ActionButton::make('Журнал этой формы', app($definition['resource'])->getIndexPageUrl());
        }

        return Box::make(e($definition['title']), $components)->customAttributes(['id' => 'entry-'.$assignment->id]);
    }

    public function archive(DataEntryReport $report): Box
    {
        $definition = $this->service->definition($report->assignment);
        if ($report->assignment->form_key === 'emergency_updates') {
            $batches = $report->revisions()->with('user')->get()->filter(fn ($revision) => isset($revision->snapshot['registered_tasks']));
            if ($batches->isNotEmpty()) {
                return Box::make('Аварийные задания · '.$report->report_date->format('d.m.Y'), [
                    FlexibleRender::make(view('moonshine.emergency-history', ['batches' => $batches, 'fields' => config('data_entry.forms.emergency_updates.tables.tasks.fields'), 'divisions' => $this->divisionOptions()])),
                ]);
            }
        }
        $payload = $this->service->payload($report);
        if ($report->assignment->isEmergencyRegister() && isset($report->revisions()->first()?->snapshot['rows']['updates'])) {
            $definition = config('data_entry.emergency_execution');
            $payload = $report->revisions()->first()->snapshot;
        }
        $components = [
            Alert::make()->content('Сохранённый отчёт · '.$report->report_date->format('d.m.Y').' · '.e($report->assignment->division->name)),
            $this->statusBadge($report->status),
        ];
        if ($report->assignment->form_key === 'quality_positions') {
            $table = $definition['tables']['positions'];
            foreach ($report->revisions()->where('status', DataEntryReport::STATUS_COMPLETED)->get() as $revision) {
                $components[] = Box::make('Публикация · версия '.$revision->version, [
                    $this->archiveRows($table, $revision->snapshot['rows']['positions'] ?? []),
                ]);
            }
            if ($report->status === DataEntryReport::STATUS_COMPLETED) {
                return Box::make(e($definition['title']), $components);
            }
        }
        foreach ($definition['fields'] ?? [] as $key => $field) {
            $components[] = Text::make($field['label'], $key)->setValue($this->displayValue($field, $payload['values'][$key] ?? null))->previewMode();
        }
        foreach ($definition['tables'] ?? [] as $key => $table) {
            $components[] = Box::make(e($table['title']), [
                ($report->no_events[$key] ?? false)
                    ? Alert::make()->content('Отмечено отсутствие данных / событий за период.')
                    : $this->archiveRows($table, $payload['rows'][$key] ?? []),
            ]);
        }

        return Box::make(e($definition['title'] ?? $report->assignment->form_key), $components);
    }

    private function archiveRows(array $table, array $rows): TableBuilder
    {
        $rows = array_map(function (array $row) use ($table): array {
            foreach ($table['fields'] as $column => $field) {
                $row[$column] = $this->displayValue($field, $row[$column] ?? null);
            }

            return $row;
        }, $rows);

        return TableBuilder::make(collect($table['fields'])->map(fn (array $field, string $column): Text => Text::make($field['label'], $column))->values()->all(), $rows);
    }

    private function displayValue(array $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if ($field['type'] === 'quality_act') {
            $record = DB::table('quality_act_records')->where('id', $value)->first();

            return $record ? '№ '.$record->act_number.' · '.CarbonImmutable::parse($record->act_date)->format('d.m.Y').' · '.$record->part.' · '.$record->sheet.'!'.$record->source_row : '—';
        }
        if ($field['type'] === 'emergency_task') {
            $task = DB::table('emergency_tasks')->where('id', $value)->first();

            return $task ? '№ '.$task->number.' · '.$task->issue_date.' · '.$task->summary : '—';
        }
        if ($field['type'] === 'division') {
            return $this->divisionOptions()[$value] ?? $value;
        }

        return $value;
    }

    public function field(array $definition, string $column): Field
    {
        $label = e($definition['label']);
        if ($definition['required'] ?? false) {
            $label .= ' <span class="required">*</span>';
        }

        $field = match ($definition['type']) {
            'hidden_id' => Hidden::make($column),
            'integer' => Number::make($label, $column)->step(1),
            'boolean' => Select::make($label, $column)->options([0 => 'Нет', 1 => 'Да'])->native(),
            'number' => Number::make($label, $column)->min($definition['min'] ?? 0)->step(1),
            'decimal' => Number::make($label, $column)->min($definition['min'] ?? 0)->step(10 ** -($definition['scale'] ?? 2)),
            'hours' => Number::make($label, $column)->min(0)->step(0.001),
            'percent' => Number::make($label, $column)->min(0)->max(100)->step(1),
            'date' => Date::make($label, $column),
            'textarea' => Textarea::make($label, $column)->customAttributes(['rows' => 2, 'maxlength' => $definition['max'] ?? 5000]),
            'select' => Select::make($label, $column)->options(array_combine($definition['options'], $definition['options']))->nullable(),
            'fan_release' => Select::make($label, $column)->options($this->fanReleaseOptions())
                ->customAttributes(['placeholder' => 'Выберите дату и изделие'])->searchable()
                ->addPlugin('fan_release_tags'),
            'emergency_task' => Select::make($label, $column)->options($this->options['emergency_task'] ?? [])->nullable()->searchable(),
            'division' => Select::make($label, $column)->options($this->divisionOptions())->nullable()->searchable(),
            default => Text::make($label, $column)->customAttributes(['maxlength' => $definition['max'] ?? 255]),
        };

        if (in_array($column, ['owner', 'executor_name'], true)) {
            $field->customAttributes(['data-task-name' => $column]);
        }

        return $field->nullable();
    }

    private function divisionOptions(): array
    {
        return $this->options['division'] ??= Division::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return list<Option> */
    private function fanReleaseOptions(): array
    {
        return $this->options['fan_release'] ??= app(FanScheduleQuery::class)->months()->pluck('rows')->collapse()
            ->sortBy([['planned_date', 'desc'], ['model', 'asc']])
            ->map(static function (object $row): Option {
                $date = CarbonImmutable::parse($row->planned_date)->format('d.m.Y');
                $fact = $row->fact === null ? 'нет данных' : $row->fact.' шт.';
                $summary = "План: $row->plan шт. · Факт: $fact";

                return Option::make("$date · $row->model · $summary", $row->planned_date.' | '.$row->model)
                    ->customAttributes([
                        'data-release-date' => $date,
                        'data-release-model' => $row->model,
                        'data-release-summary' => $summary,
                    ]);
            })->values()->all();
    }

    public function statusLabel(?string $status): string
    {
        return match ($status) {
            'draft' => 'Черновик',
            'completed' => 'Заполнено',
            default => 'Не заполнено',
        };
    }

    private function statusBadge(?string $status): Badge
    {
        return Badge::make($this->statusLabel($status), match ($status) {
            'draft' => 'yellow', 'completed' => 'green', default => 'gray',
        });
    }
}
