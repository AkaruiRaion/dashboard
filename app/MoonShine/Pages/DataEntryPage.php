<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\DataEntryRevision;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\Services\DataEntry\DataEntryService;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Badge;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Metrics\Wrapped\ValueMetric;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Field;
use MoonShine\UI\Fields\File;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Json;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Switcher;
use MoonShine\UI\Fields\Text;
use MoonShine\UI\Fields\Textarea;

class DataEntryPage extends Page
{
    public function getTitle(): string
    {
        return 'Внесение данных';
    }

    /** @param array<string, int|string|null> $query */
    public function entryUrl(array $query = []): string
    {
        return $this->getUrl().($query === [] ? '' : '?'.http_build_query($query));
    }

    protected function components(): iterable
    {
        $user = auth()->guard(config('moonshine.auth.guard', 'moonshine'))->user();
        abort_unless($user instanceof MoonshineUser, 403);
        $context = app(DataEntryService::class)->context($user, request()->query());

        if (old('assignment_id') !== null && (
            (int) old('assignment_id') !== $context['selected']?->id
            || old('report_date') !== $context['date']
        )) {
            request()->session()->forget('_old_input');
        }

        if ($context['division'] === null) {
            return [Alert::make(type: 'warning')->content(
                $user->isSuperUser()
                    ? 'Сначала создайте подразделение в справочнике «Подразделения».'
                    : 'Для вашей учётной записи не назначено подразделение. Обратитесь к администратору.',
            )];
        }

        $tabs = [
            Tab::make('Формы внесения', $this->formComponents($context))->setId('forms')->active(),
            Tab::make('Журнал записей', [$this->journal($context)])->setId('journal'),
            Tab::make('Контроль заполнения', [$this->control($context)])->setId('control'),
        ];

        if ($user->isSuperUser()) {
            $tabs[] = Tab::make('Назначение форм', [$this->assignments($context)])->setId('assignments');
        }

        $messages = [];
        if ($message = session('data_entry_success')) {
            $messages[] = Alert::make(type: 'success')->content(e($message));
        }
        if (($errors = session('errors')) && $errors->any()) {
            $messages[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }

        return [
            ...$messages,
            Alert::make(icon: 'information-circle')->content(
                'Ежедневная отчётность подразделения. Сохраните промежуточные данные как черновик или завершите заполнение. Проверка и модерация не требуются.',
            ),
            $this->filters($context, $user),
            Grid::make([
                ValueMetric::make('Всего форм')->value($context['stats']['total'])->columnSpan(3, 6),
                ValueMetric::make('Не заполнено')->value($context['stats']['empty'])->columnSpan(3, 6),
                ValueMetric::make('Черновик')->value($context['stats']['draft'])->columnSpan(3, 6),
                ValueMetric::make('Заполнено')->value($context['stats']['completed'])->columnSpan(3, 6),
            ]),
            Tabs::make($tabs),
        ];
    }

    /** @param array<string, mixed> $context */
    private function filters(array $context, MoonshineUser $user): Box
    {
        $fields = [Column::make([Date::make('Отчётная дата', 'date')->required()], 4)];
        if ($user->isSuperUser()) {
            $fields[] = Column::make([
                Select::make('Подразделение', 'division_id')
                    ->options($context['divisions']->pluck('name', 'id')->all())->searchable(),
            ], 8);
        }

        return Box::make(e($context['division']->name), [
            FormBuilder::make($this->getUrl(), FormMethod::GET)->name('data-entry-filter')
                ->fields([Grid::make($fields)])
                ->fill(['date' => $context['date'], 'division_id' => $context['division']->id])
                ->submit('Показать'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<ComponentContract>
     */
    private function formComponents(array $context): array
    {
        if ($context['assignments']->isEmpty()) {
            return [Alert::make(type: 'warning')->content(
                'Для подразделения пока не назначены формы. Администратор может назначить их на вкладке «Назначение форм».',
            )];
        }

        $cards = $context['assignments']->map(function (DataEntryAssignment $assignment) use ($context): Column {
            $definition = config('data_entry.forms.'.$assignment->form_key);
            $report = $context['reports']->get($assignment->id);

            return Column::make([
                Box::make(e($definition['number'].' · '.$definition['title']), [
                    Flex::make([
                        Badge::make(e($definition['group']), 'gray'),
                        $this->statusBadge($report?->status),
                    ])->justifyAlign('start'),
                    Alert::make(icon: 'information-circle')->content(e($definition['description'])),
                    ActionButton::make(
                        $context['selected']?->id === $assignment->id ? 'Открытая форма' : 'Открыть форму',
                        $this->entryUrl(['date' => $context['date'], 'division_id' => $assignment->division_id, 'form' => $assignment->id]).'#entry-editor',
                    )->icon('pencil-square'),
                ]),
            ], 4);
        })->all();

        $components = [Box::make('Каталог форм', [Grid::make($cards)])];
        if ($context['selected'] !== null) {
            $components[] = $this->editor($context);
        }

        return $components;
    }

    /** @param array<string, mixed> $context */
    private function editor(array $context): Box
    {
        $assignment = $context['selected'];
        $report = $context['report'];
        $definition = config('data_entry.forms.'.$assignment->form_key);
        $divisionOptions = Division::query()->orderBy('name')->pluck('name', 'id')->all();
        $fields = [Hidden::make('assignment_id'), Hidden::make('report_date'), Hidden::make('version')];

        if ($definition['fields'] !== []) {
            $fields[] = Grid::make(collect($definition['fields'])->map(
                fn (array $field, string $key): Column => Column::make([
                    $this->field($field, 'values.'.$key, $divisionOptions),
                ], 6),
            )->all());
        }

        foreach ($definition['tables'] as $key => $table) {
            $fields[] = Box::make(e($table['title']), [
                Switcher::make('Нет данных / событий за выбранную дату', 'no_events.'.$key)
                    ->hint('Если строк нет, отметьте отсутствие данных перед завершением заполнения.'),
                Json::make($table['title'], 'rows.'.$key)
                    ->fields(collect($table['fields'])->map(
                        fn (array $field, string $column): Field => $this->field($field, $column, $divisionOptions),
                    )->values()->all())
                    ->creatable(limit: 200, button: ActionButton::make('Добавить строку'))
                    ->removable()->vertical()
                    ->hint('Добавляйте отдельную строку для каждой записи. Изменения строк сохраняются вместе с формой.'),
            ]);
        }

        $fields[] = Textarea::make('Комментарий', 'note')->customAttributes(['rows' => 3, 'maxlength' => 10000]);
        $fields[] = File::make('Приложить файлы', 'attachments')->multiple()
            ->accept('.pdf,.jpg,.jpeg,.png,.docx,.xls,.xlsx,.csv,.txt')
            ->hint('До 10 файлов по 10 МБ. Файлы доступны только пользователям с доступом к подразделению.');
        $fields[] = Hidden::make('payload_complete')->setValue(1);

        $values = [
            'assignment_id' => $assignment->id,
            'report_date' => $context['date'],
            'version' => old('version', $report?->version ?? 0),
            'values' => $report?->values ?? [],
            'rows' => $report?->rows->groupBy('table_key')->map->pluck('data')->toArray() ?? [],
            'no_events' => $report?->no_events ?? [],
            'note' => $report?->note,
        ];

        if ((int) old('assignment_id') === $assignment->id && old('report_date') === $context['date']) {
            $values = array_replace($values, [
                'values' => old('values', []),
                'rows' => old('rows', []),
                'no_events' => old('no_events', []),
                'note' => old('note'),
            ]);
        }

        $components = [
            Flex::make([
                Badge::make(e($context['division']->name), 'gray'),
                Badge::make($context['date'], 'gray'),
                $this->statusBadge($report?->status),
            ])->justifyAlign('start'),
            Alert::make(icon: 'information-circle')->content(
                'Поля со звёздочкой обязательны для статуса «Заполнено». Черновик можно сохранить с незавершёнными данными. Заполненную форму можно исправить и сохранить повторно.',
            ),
            ...($report !== null ? $this->savedMetrics($report, $assignment->form_key, $definition) : []),
            FormBuilder::make(route('moonshine.data-entry.save', ['assignment' => $assignment->id]))
                ->name('default')->errorsAbove(false)->fields($fields)->fill($values)
                ->submit('Сохранить черновик', ['name' => 'intent', 'value' => 'draft', 'formnovalidate' => true])
                ->buttons([
                    ActionButton::make('Завершить заполнение')->success()->customAttributes([
                        'type' => 'submit', 'name' => 'intent', 'value' => 'completed',
                    ]),
                ]),
        ];

        if ($report !== null) {
            $components[] = $this->attachments($report);
            $components[] = $this->history($report);
        }

        return Box::make(e($definition['title']), $components)->customAttributes(['id' => 'entry-editor']);
    }

    /**
     * @param  array{label: string, type: string, required?: bool, options?: list<string>}  $definition
     * @param  array<int, string>  $divisions
     */
    private function field(array $definition, string $column, array $divisions): Field
    {
        $label = $definition['label'].(($definition['required'] ?? false) ? ' *' : '');
        $field = match ($definition['type']) {
            'number' => Number::make($label, $column)->min(0)->step(1),
            'decimal' => Number::make($label, $column)->min(0)->step(0.01),
            'percent' => Number::make($label, $column)->min(0)->max(100)->step(1),
            'date' => Date::make($label, $column),
            'textarea' => Textarea::make($label, $column)->customAttributes(['rows' => 2, 'maxlength' => 5000]),
            'select' => Select::make($label, $column)
                ->options(array_combine($definition['options'], $definition['options']))->nullable(),
            'division' => Select::make($label, $column)->options($divisions)->searchable()->nullable(),
            default => Text::make($label, $column)->customAttributes(['maxlength' => 255]),
        };

        return $field->nullable();
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return list<ComponentContract>
     */
    private function savedMetrics(DataEntryReport $report, string $formKey, array $definition): array
    {
        $metrics = [];
        if ($formKey === 'attendance' && isset($report->values['plan'], $report->values['actual'])) {
            $plan = (int) $report->values['plan'];
            $actual = (int) $report->values['actual'];
            $metrics[] = Grid::make([
                ValueMetric::make('Отсутствуют, чел.')->value($plan - $actual)->columnSpan(6),
                ValueMetric::make('Явка, %')->value($plan > 0 ? round($actual / $plan * 100, 1) : '—')->columnSpan(6),
            ]);
        }

        foreach ($definition['tables'] as $key => $table) {
            if (! isset($table['fields']['plan'], $table['fields']['fact'])) {
                continue;
            }

            $rows = $report->rows->where('table_key', $key)->pluck('data');
            if ($rows->isEmpty() || $rows->contains(static fn (array $row): bool => ! is_numeric($row['plan'] ?? null) || ! is_numeric($row['fact'] ?? null))) {
                continue;
            }

            if (isset($table['fields']['unit']) && ($rows->pluck('unit')->unique()->count() !== 1 || blank($rows->first()['unit'] ?? null))) {
                $metrics[] = Alert::make(icon: 'information-circle')->content(
                    e($table['title']).': общие суммы не рассчитываются для разных или неуказанных единиц измерения.',
                );

                continue;
            }

            $percentages = $table['fields']['plan']['type'] === 'percent' && $table['fields']['fact']['type'] === 'percent';
            $unit = isset($table['fields']['unit']) ? ', '.$rows->first()['unit'] : '';
            $plan = $percentages ? round($rows->avg('plan'), 1) : $rows->sum('plan');
            $fact = $percentages ? round($rows->avg('fact'), 1) : $rows->sum('fact');
            $span = $percentages ? 4 : 3;
            $metrics[] = Box::make(e($table['title']), [
                Grid::make([
                    ValueMetric::make($percentages ? 'Средний план, %' : 'План'.$unit)->value($plan)->columnSpan($span, 6),
                    ValueMetric::make($percentages ? 'Средний факт, %' : 'Факт'.$unit)->value($fact)->columnSpan($span, 6),
                    ValueMetric::make($percentages ? 'Отклонение, п.п.' : 'Отклонение'.$unit)->value(round($fact - $plan, 2))->columnSpan($span, 6),
                    ...($percentages ? [] : [ValueMetric::make('Выполнение, %')->value($plan > 0 ? round($fact / $plan * 100, 1) : '—')->columnSpan(3, 6)]),
                ]),
            ]);
        }

        return $metrics === [] ? [] : [Box::make('Показатели последней сохранённой версии', $metrics)];
    }

    /** @param array<string, mixed> $context */
    private function journal(array $context): Box
    {
        $items = $context['journal']->map(fn (DataEntryReport $report): array => [
            'date' => $report->report_date->format('d.m.Y'),
            'title' => config('data_entry.forms.'.$report->assignment->form_key.'.title', $report->assignment->form_key)
                .($report->assignment->is_active ? '' : ' (назначение снято)'),
            'division' => $report->assignment->division->name,
            'status' => $this->statusLabel($report->status),
            'updated_at' => $report->updated_at->format('d.m.Y H:i'),
            'user' => $report->updater?->name ?? '—',
            'is_active' => $report->assignment->is_active,
            'url' => $this->entryUrl([
                'date' => $report->report_date->format('Y-m-d'),
                'division_id' => $report->assignment->division_id,
                'form' => $report->assignment_id,
            ]),
        ])->all();

        return Box::make('Последние 100 записей подразделения', [
            TableBuilder::make([
                Text::make('Дата', 'date'), Text::make('Форма', 'title'),
                Text::make('Подразделение', 'division'), Text::make('Статус', 'status')->badge(),
                Text::make('Сохранено', 'updated_at'), Text::make('Пользователь', 'user'),
            ], $items)->buttons([
                ActionButton::make('Открыть', static fn (array $item): string => $item['url'])
                    ->canSee(static fn (array $item): bool => $item['is_active']),
            ])->searchable(),
        ]);
    }

    /** @param array<string, mixed> $context */
    private function control(array $context): Box
    {
        return Box::make('Заполнение по подразделениям · '.$context['date'], [
            TableBuilder::make([
                Text::make('Подразделение', 'division'), Number::make('Всего форм', 'total'),
                Number::make('Не заполнено', 'empty'), Number::make('Черновик', 'draft'),
                Number::make('Заполнено', 'completed'),
            ], $context['control'])->searchable(),
        ]);
    }

    /** @param array<string, mixed> $context */
    private function assignments(array $context): Box
    {
        $options = collect(config('data_entry.forms'))->mapWithKeys(
            static fn (array $form, string $key): array => [$key => $form['number'].' · '.$form['title']],
        )->all();

        return Box::make('Формы подразделения «'.e($context['division']->name).'»', [
            Alert::make(icon: 'information-circle')->content(
                'Выберите формы, которые заполняет это подразделение. Снятие назначения сохраняет прежние записи в журнале. Для другого подразделения измените фильтр вверху страницы.',
            ),
            FormBuilder::make(route('moonshine.data-entry.assignments'))->name('data-entry-assignments')
                ->fields([
                    Hidden::make('_method')->setValue('PUT'), Hidden::make('division_id'), Hidden::make('report_date'),
                    Select::make('Назначенные формы', 'forms')->options($options)->multiple()->searchable()->nullable(),
                ])
                ->fill([
                    'division_id' => $context['division']->id, 'report_date' => $context['date'],
                    'forms' => $context['assignments']->pluck('form_key')->all(),
                ])->submit('Сохранить назначения'),
        ]);
    }

    private function attachments(DataEntryReport $report): Box
    {
        return Box::make('Прикреплённые файлы', [
            TableBuilder::make([
                Text::make('Файл', 'original_name'),
                Text::make('Размер', 'size', static fn (array $item): string => number_format($item['size'] / 1024, 1, ',', ' ').' КБ'),
            ], $report->attachments->toArray())->buttons([
                ActionButton::make('Скачать', static fn (array $item): string => route('moonshine.data-entry.attachment', ['attachment' => $item['id']]))
                    ->icon('arrow-down-tray'),
            ]),
        ]);
    }

    private function history(DataEntryReport $report): Box
    {
        return Box::make('История сохранений', [
            TableBuilder::make([
                Number::make('Версия', 'version'), Text::make('Дата', 'date'),
                Text::make('Статус', 'status')->badge(), Text::make('Пользователь', 'user'),
            ], $report->revisions->map(fn (DataEntryRevision $revision): array => [
                'version' => $revision->version, 'date' => $revision->created_at->format('d.m.Y H:i'),
                'status' => $this->statusLabel($revision->status), 'user' => $revision->user?->name ?? '—',
            ])->all()),
        ]);
    }

    private function statusLabel(?string $status): string
    {
        return match ($status) {
            'draft' => 'Черновик', 'completed' => 'Заполнено', default => 'Не заполнено',
        };
    }

    private function statusBadge(?string $status): Badge
    {
        return Badge::make($this->statusLabel($status), match ($status) {
            'draft' => 'yellow', 'completed' => 'green', default => 'gray',
        });
    }
}
