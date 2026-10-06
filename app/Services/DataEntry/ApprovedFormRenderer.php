<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\NomenDivision;
use App\Models\ProductDivision;
use App\Models\ProductType;
use App\MoonShine\Fields\ModalRows;
use Carbon\CarbonImmutable;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Badge;
use MoonShine\UI\Components\Collapse;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Heading;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Metrics\Wrapped\ValueMetric;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Field;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Switcher;
use MoonShine\UI\Fields\Text;
use MoonShine\UI\Fields\Textarea;

class ApprovedFormRenderer
{
    private array $options = [];

    public function __construct(private readonly ApprovedDataEntryService $service) {}

    public function render(DataEntryAssignment $assignment, ?DataEntryReport $report, string $date): Box
    {
        $definition = config('data_entry.forms.'.$assignment->form_key);
        $prefix = 'entries.'.$assignment->id;
        if (old($prefix.'.report_date') !== null && old($prefix.'.report_date') !== $date) {
            request()->session()->forget('_old_input.'.$prefix);
        }
        $values = $report === null ? ['values' => [], 'rows' => [], 'no_events' => []] : (
            $this->service->supports($assignment->form_key) ? $this->service->payload($report) : [
                'values' => $report->values ?? [],
                'rows' => $report->rows->groupBy('table_key')->map->pluck('data')->toArray(),
                'no_events' => $report->no_events ?? [],
            ]
        );
        $values += [
            'assignment_id' => $assignment->id, 'report_date' => $date,
            'version' => old($prefix.'.version', $report?->version ?? 0),
        ];
        $isLaborForm = in_array($assignment->form_key, ['labor_monthly', 'labor_daily'], true);
        if ($isLaborForm) {
            $values['rows']['divisions'] = $this->laborRows(
                old($prefix.'.rows.divisions', $values['rows']['divisions'] ?? []),
            );
        }
        $fields = [
            Hidden::make($prefix.'.assignment_id'),
            Hidden::make($prefix.'.report_date'),
            Hidden::make($prefix.'.version'),
        ];

        if ($definition['fields'] !== []) {
            $fields[] = Grid::make(collect($definition['fields'])->map(
                fn (array $field, string $key): Column => Column::make([$this->field($field, $prefix.'.values.'.$key)], 6),
            )->values()->all());
        }
        foreach ($definition['tables'] as $key => $table) {
            if ($isLaborForm && $key === 'divisions') {
                array_push($fields, ...$this->laborFields($prefix, $table, $values['rows']['divisions']));

                continue;
            }
            $rowFields = collect($table['fields'])->map(fn (array $field, string $column): Field => $this->field($field, $column))->values()->all();
            if (isset($table['model'])) {
                array_unshift($rowFields, Hidden::make('_row_id'));
            }
            $fields[] = Box::make(e($table['title']), [
                Switcher::make('Нет данных', $prefix.'.no_events.'.$key)
                    ->hint('Отметьте отсутствие событий, если строк нет.'),
                ModalRows::make($table['title'], $prefix.'.rows.'.$key)->fields($rowFields)
                    ->creatable(limit: $key === 'measures' ? 1 : 200)
                    ->hint('Подтверждённые строки сохраняются в базу вместе с формой.'),
            ]);
        }
        if ($definition['tables'] !== [] && ! $isLaborForm) {
            $fields[] = Hidden::make($prefix.'.modal_rows')->setValue(1);
        }
        $fields[] = Hidden::make($prefix.'.payload_complete')->setValue(1);

        $period = ($definition['period'] ?? 'day') === 'month'
            ? 'Месяц: '.CarbonImmutable::parse($date)->format('m.Y')
            : 'Дата: '.CarbonImmutable::parse($date)->format('d.m.Y');
        $components = [
            Flex::make([
                // Badge::make(e($assignment->division->name), 'gray'),
                Badge::make($period, 'gray'),
                $this->statusBadge($report?->status),
            ])->justifyAlign('start'),
        ];
        if (filled($definition['description'] ?? null)) {
            $components[] = Alert::make()->content(e($definition['description']));
        }
        // if ($report && $this->service->supports($assignment->form_key)) {
        //     $metrics = $this->service->metrics($report, $values);
        //     if ($metrics !== []) {
        //         $components[] = Box::make('Показатели сохранённой версии', [
        //             Grid::make(collect($metrics)->map(fn ($value, string $label) => ValueMetric::make($label)->value($value)->columnSpan(4, 12))->values()->all()),
        //         ]);
        //     }
        // }
        $components[] = FormBuilder::make(route('moonshine.data-entry.save', ['assignment' => $assignment->id]))
            ->name('data-entry-'.$assignment->id)->errorsAbove(false)
            ->fields($fields)->fill(['entries' => [$assignment->id => $values]])
            ->submit('Сохранить черновик', ['name' => 'entries['.$assignment->id.'][intent]', 'value' => 'draft', 'formnovalidate' => true])
            ->buttons([
                ActionButton::make('Завершить заполнение')->primary()->customAttributes([
                    'type' => 'submit', 'name' => 'entries['.$assignment->id.'][intent]', 'value' => 'completed',
                ]),
            ]);
        if (isset($definition['resource']) && request()->user()?->isSuperUser()) {
            $components[] = ActionButton::make('Журнал этой формы', app($definition['resource'])->getIndexPageUrl());
        }
        if ($report?->attachments->isNotEmpty()) {
            $components[] = $this->attachments($report);
        }

        if ($isLaborForm) {
            $components = [
                $components[0],
                Collapse::make('Показатели по подразделениям', array_slice($components, 1))->persist(false),
            ];
        }

        return Box::make(e($definition['title']), $components)->customAttributes(['id' => 'entry-'.$assignment->id]);
    }

    private function laborRows(array $rows): array
    {
        $present = array_column($rows, 'nomen_division_id');
        foreach ($this->options('nomen_division') as $id => $name) {
            if (! in_array($id, $present)) {
                $rows[] = ['nomen_division_id' => $id];
            }
        }

        return $rows;
    }

    private function laborFields(string $prefix, array $table, array $rows): array
    {
        if ($rows === []) {
            return [Alert::make()->content('В справочнике пока нет подразделений номенклатурного плана. Добавьте их, чтобы заполнить форму.')];
        }

        $fields = [];
        $reasons = [];
        $names = $this->options('nomen_division');
        foreach ($rows as $index => $row) {
            $path = $prefix.'.rows.divisions.'.$index;
            $name = $names[$row['nomen_division_id'] ?? null] ?? null;
            $fields[] = Hidden::make($path.'._row_id');
            if ($name !== null) {
                $fields[] = Hidden::make($path.'.nomen_division_id');
                $label = Heading::make($name, 6);
            } else {
                $label = $this->field($table['fields']['nomen_division_id'], $path.'.nomen_division_id')
                    ->hint('Выберите подразделение для ранее сохранённых показателей.');
            }
            $columns = [Column::make([$label], 4)];
            foreach (['planned_hours', 'actual_hours'] as $column) {
                if (isset($table['fields'][$column])) {
                    $columns[] = Column::make([$this->field($table['fields'][$column], $path.'.'.$column)], 4);
                }
            }
            $fields[] = Grid::make($columns, 2)->customAttributes([
                'class' => 'items-center',
                'data-labor-division' => $row['nomen_division_id'] ?? 'unassigned',
            ]);

            if (isset($table['fields']['reason'])) {
                $reasons[] = $this->field([
                    ...$table['fields']['reason'],
                    'label' => $name ?? 'Ранее сохранённая строка',
                ], $path.'.reason');
            }
        }
        if ($reasons !== []) {
            $fields[] = Collapse::make('Причины отклонений (при необходимости)', $reasons)
                ->open(old($prefix.'.rows') !== null)->persist(false);
        }

        return $fields;
    }

    public function archive(DataEntryReport $report): Box
    {
        $definition = config('data_entry.forms.'.$report->assignment->form_key);
        $payload = $this->service->supports($report->assignment->form_key) ? $this->service->payload($report) : [
            'values' => $report->values ?? [],
            'rows' => $report->rows->groupBy('table_key')->map->pluck('data')->toArray(),
        ];
        $components = [
            Alert::make()->content('Сохранённый отчёт · '.$report->report_date->format('d.m.Y').' · '.e($report->assignment->division->name)),
            $this->statusBadge($report->status),
        ];
        foreach ($definition['fields'] ?? [] as $key => $field) {
            $components[] = Text::make($field['label'], $key)->setValue($this->displayValue($field, $payload['values'][$key] ?? null))->previewMode();
        }
        foreach ($definition['tables'] ?? [] as $key => $table) {
            $rows = array_map(function (array $row) use ($table): array {
                foreach ($table['fields'] as $column => $field) {
                    $row[$column] = $this->displayValue($field, $row[$column] ?? null);
                }

                return $row;
            }, $payload['rows'][$key] ?? []);
            $components[] = Box::make(e($table['title']), [
                ($report->no_events[$key] ?? false)
                    ? Alert::make()->content('Отмечено отсутствие данных / событий за период.')
                    : TableBuilder::make(collect($table['fields'])->map(fn (array $field, string $column): Text => Text::make($field['label'], $column))->values()->all(), $rows),
            ]);
        }
        if ($report->attachments->isNotEmpty()) {
            $components[] = $this->attachments($report);
        }

        return Box::make(e($definition['title'] ?? $report->assignment->form_key), $components);
    }

    private function displayValue(array $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (in_array($field['type'], ['division', 'product_division', 'product_type', 'nomen_division'], true)) {
            return $this->options($field['type'])[$value] ?? $value;
        }

        return $value;
    }

    private function field(array $definition, string $column): Field
    {
        $label = $definition['label'].(($definition['required'] ?? false) ? ' *' : '');
        $field = match ($definition['type']) {
            'number' => Number::make($label, $column)->min(0)->step(1),
            'decimal' => Number::make($label, $column)->min(0)->step(0.01),
            'hours' => Number::make($label, $column)->min(0)->step(0.001),
            'percent' => Number::make($label, $column)->min(0)->max(100)->step(1),
            'date' => Date::make($label, $column),
            'textarea' => Textarea::make($label, $column)->customAttributes(['rows' => 2, 'maxlength' => 5000]),
            'select' => Select::make($label, $column)->options(array_combine($definition['options'], $definition['options']))->nullable(),
            'division', 'product_division', 'product_type', 'nomen_division' => Select::make($label, $column)->options($this->options($definition['type']))->nullable()->searchable(),
            default => Text::make($label, $column)->customAttributes(['maxlength' => 255]),
        };

        return $field->nullable();
    }

    private function options(string $type): array
    {
        $model = match ($type) {
            'division' => Division::class,
            'nomen_division' => NomenDivision::class,
            'product_division' => ProductDivision::class,
            'product_type' => ProductType::class,
        };

        return $this->options[$type] ??= $model::query()->orderBy('name')->pluck('name', 'id')->all();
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

    private function attachments(DataEntryReport $report): Box
    {
        return Box::make('Ранее прикреплённые файлы', [
            TableBuilder::make([Text::make('Файл', 'original_name')], $report->attachments->toArray())->buttons([
                ActionButton::make('Скачать', static fn (array $item): string => route('moonshine.data-entry.attachment', ['attachment' => $item['id']])),
            ]),
        ]);
    }
}
