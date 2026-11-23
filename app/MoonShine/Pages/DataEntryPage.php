<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\StatisticsFilters;
use App\Services\DataEntry\DataEntryFormRenderer;
use App\Services\DataEntry\DataEntryService;
use App\Services\DataEntry\ReportingCalendar;
use App\Services\DataEntry\ReportWindowLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Metrics\Wrapped\ValueMetric;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Switcher;
use MoonShine\UI\Fields\Text;

class DataEntryPage extends Page
{
    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return ['#' => $this->getTitle()];
    }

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
        if (! $user instanceof MoonshineUser) {
            abort(403);
        }

        $context = app(DataEntryService::class)->context($user, request()->query());

        if ($context['division'] === null) {
            return [Alert::make(type: 'warning')->content(
                $user->isSuperUser()
                    ? 'Сначала создайте подразделение в справочнике «Подразделения».'
                    : 'Для вашей учётной записи не назначено подразделение. Обратитесь к администратору.',
            )];
        }

        $tabs = [
            Tab::make('Формы заполнения', $this->formComponents($context))->setId('forms')->active(),
            Tab::make('Журнал записей', [$this->journal($context)])->setId('journal'),

        ];

        if ($user->isSuperUser()) {
            $tabs[] = Tab::make('Контроль заполнения', [$this->control($context)])->setId('control');
            $tabs[] = Tab::make('Назначение форм', [$this->assignments($context)])->setId('assignments');
            $tabs[] = Tab::make('Дашборд', [
                ...collect(['safety' => 'Безопасность', 'attendance' => 'Явка', 'ssz' => 'ССЗ', 'quality' => 'Качество'])->map(fn (string $label, string $section) => FormBuilder::make(route('moonshine.dashboard.grants'))->name('grants-'.$section)
                    ->fields([
                        Hidden::make('_method')->setValue('PUT'),
                        Hidden::make('division_id')->setValue($context['division']->id),
                        Hidden::make('section')->setValue($section),
                        Switcher::make('Просмотр раздела «'.$label.'»', $section),
                    ])->fill([$section => DB::table('dashboard_section_grants')->where([
                        'division_id' => $context['division']->id, 'section' => $section,
                    ])->exists()])->submit('Сохранить доступ')
                )->values()->all(),
                ActionButton::make('Календарь предприятия', app(EnterpriseCalendarPage::class)->getUrl()),
            ])->setId('dashboard-settings');
        }

        $messages = [];
        if (request()->filled('archive')) {
            $validated = request()->validate(['archive' => ['required', 'integer', 'min:1']]);
            $archived = DataEntryReport::query()->with(['assignment.division'])->whereHas('assignment', fn ($query) => $query->whereIn('form_key', array_keys(config('data_entry.forms'))))->findOrFail($validated['archive']);
            abort_unless(app(DataEntryService::class)->canAccessDivision($user, (int) $archived->assignment->division_id), 403);
            $messages[] = app(DataEntryFormRenderer::class)->archive($archived);
        }
        if ($message = session('data_entry_success')) {
            $messages[] = Alert::make(type: 'success')->content(e($message));
        }
        if (($errors = session('errors')) && $errors->any()) {
            $messages[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }

        return [
            ...$messages,
            Grid::make([
                Column::make([
                    $this->filters($context, $user),
                ], 6, 12),
                Column::make([
                    ValueMetric::make('Всего форм')->value($context['stats']['total']),
                    ValueMetric::make('Заполнено')->value($context['stats']['completed']),
                ], 6, 12),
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

        return StatisticsFilters::make($this->getUrl(), ['date' => $context['date']],
            FormBuilder::make($this->getUrl(), FormMethod::GET)->name('data-entry-filter')
                ->fields([Grid::make($fields)])
                ->fill(['date' => $context['date'], 'division_id' => $context['division']->id])
                ->submit('Показать', ['class' => 'btn-primary']),
            $user->isSuperUser() ? ['division_id' => $context['division']->id] : [],
            daily: true,
        )->setLabel(e($context['division']->name).' · '.$context['date']);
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

        $renderer = app(DataEntryFormRenderer::class);
        $window = [];
        if (config('data_entry.launch_date')) {
            $cutoff = app(ReportingCalendar::class)->cutoff($context['date']);
            $now = CarbonImmutable::now(ReportingCalendar::ZONE);
            if (! $cutoff || $now->gte($cutoff) || $context['date'] > $now->toDateString()) {
                return [Alert::make(type: 'info')->content('Ввод за выбранные отчётные сутки закрыт. Сохранённые формы доступны в журнале.')];
            }
            $window['report_window'] = app(ReportWindowLock::class)->prepare($context['division']->id, $context['date'], $cutoff);
        }
        $forms = $context['assignments']->map(
            fn (DataEntryAssignment $assignment): Box => $renderer->render($assignment, $context['reports']->get($assignment->id), $context['date'], $window),
        )->all();
        if (config('data_entry.launch_date')) {
            $fields = [
                Hidden::make('division_id')->setValue($context['division']->id),
                Hidden::make('report_date')->setValue($context['date']),
            ];
            foreach ($context['reports'] as $id => $report) {
                $fields[] = Hidden::make('forms.'.$id)->setValue($report->id.':'.$report->version);
            }
            $forms[] = Box::make('Дневной отчёт', [
                FormBuilder::make(route('moonshine.data-entry.publish', $window))->name('publish-daily-report')
                    ->fields($fields)->submit('Подтвердить все формы и завершить отчёт'),
            ]);
        }

        return $forms;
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
                'archive' => $report->id,
            ]),
        ])->all();

        return Box::make('Последние 100 записей подразделения', [
            TableBuilder::make([
                Text::make('Дата', 'date'),
                Text::make('Форма', 'title'),
                Text::make('Подразделение', 'division'),
                Text::make('Статус', 'status')->badge(),
                Text::make('Сохранено', 'updated_at'),
                Text::make('Пользователь', 'user'),
            ], $items)->buttons([
                ActionButton::make('Просмотр', static fn (array $item): string => $item['url']),
            ])->searchable(),
        ]);
    }

    /** @param array<string, mixed> $context */
    private function control(array $context): Box
    {
        return Box::make('Заполнение по подразделениям · '.$context['date'], [
            TableBuilder::make([
                Text::make('Подразделение', 'division'),
                Number::make('Всего форм', 'total'),
                Number::make('Не заполнено', 'empty'),
                Number::make('Черновик', 'draft'),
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
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('division_id'),
                    Hidden::make('report_date'),
                    Select::make('Назначенные формы', 'forms')->options($options)->multiple()->searchable()->nullable(),
                ])
                ->fill([
                    'division_id' => $context['division']->id,
                    'report_date' => $context['date'],
                    'forms' => $context['assignments']->pluck('form_key')->all(),
                ])->submit('Сохранить назначения'),
        ]);
    }

    private function statusLabel(?string $status): string
    {
        return match ($status) {
            'draft' => 'Черновик',
            'completed' => 'Заполнено',
            default => 'Не заполнено',
        };
    }
}
