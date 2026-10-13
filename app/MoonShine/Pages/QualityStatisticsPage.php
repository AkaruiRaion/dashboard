<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\MoonshineUser;
use App\MoonShine\StatisticsFilters;
use App\Services\DataEntry\QualityStatisticsService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use MoonShine\Contracts\UI\FieldContract;
use MoonShine\Crud\TypeCasts\PaginatorCaster;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;

class QualityStatisticsPage extends Page
{
    public function getTitle(): string
    {
        return 'Статистика качества';
    }

    public function getBreadcrumbs(): array
    {
        return ['#' => $this->getTitle()];
    }

    public function statisticsUrl(array $query = []): string
    {
        return $this->getUrl().($query === [] ? '' : '?'.http_build_query($query));
    }

    protected function components(): iterable
    {
        if (! MoonShineAuth::getGuard()->user() instanceof MoonshineUser) {
            abort(403);
        }
        $service = app(QualityStatisticsService::class);
        try {
            $filters = $service->filters(request()->query());
        } catch (ValidationException $exception) {
            return [
                $this->filterForm($service->filters([])),
                Alert::make(type: 'error')->content(implode('<br>', array_map('e', $exception->validator->errors()->all()))),
            ];
        }
        $summary = $service->summary($filters);
        $components = [
            $this->filterForm($filters),
        ];
        if ($filters['display'] === 'calendar') {
            $query = $service->queryParameters($filters);
            unset($query['day']);
            $components[] = Box::make('Календарь качества · '.$this->periodLabel($filters), [
                FlexibleRender::make(view('moonshine.quality.calendar', [
                    'months' => $service->calendarMonths($summary['days']),
                    'selectedDay' => $filters['day'] ?? null,
                    'dayUrl' => fn (string $date): string => $this->statisticsUrl([...$query, 'day' => $date]).'#quality-details',
                ])),
            ]);
            if (! empty($filters['day'])) {
                $dayFilters = array_replace($filters, ['from' => $filters['day'], 'to' => $filters['day']]);
                $components[] = $this->details($service, $dayFilters, $service->summary($dayFilters), $filters);
            }
        } else {
            $components[] = $this->details($service, $filters, $summary);
        }

        return $components;
    }

    private function filterForm(array $filters): Box
    {
        $fields = [
            Select::make('Период', 'period')->options(['day' => 'Один день', 'month' => 'Месяц', 'range' => 'Произвольный период'])->native(),
            Date::make('Дата', 'date')->showWhen('period', 'day')->required(),
            // Date::make('Месяц', 'month')->inputFormat('Y-m')->customAttributes(['type' => 'month'])->showWhen('period', 'month')->required(),
            Text::make('Месяц', 'month')
                ->customAttributes([
                    'type' => 'month',
                ])
                ->showWhen('period', 'month')
                ->required(),
            Date::make('С', 'from')->showWhen('period', 'range')->required(),
            Date::make('По', 'to')->showWhen('period', 'range')->required()->hint('Не более 366 дней.'),
            Select::make('Статус', 'status')->options(['all' => 'Все отчёты', 'completed' => 'Заполнено', 'draft' => 'Черновик'])->native(),
            Select::make('Отображение', 'view')->options(['auto' => 'Автоматически', 'tables' => 'Таблицы', 'calendar' => 'Календарь'])->native(),
        ];

        return StatisticsFilters::make($this->getUrl(), $filters,
            FormBuilder::make($this->getUrl(), FormMethod::GET)->name('quality-statistics-filter')
                ->fields([Grid::make(array_map(static fn (FieldContract $field): FieldContract => $field->wrapperClass('col-span-12 xl:col-span-4'), $fields))])
                ->fill($filters)->submit('Применить'),
            array_filter(['view' => $filters['view'] === 'auto' ? null : $filters['view'], 'status' => $filters['status'] === 'all' ? null : $filters['status']]),
        );
    }

    private function details(QualityStatisticsService $service, array $filters, array $summary, ?array $calendarFilters = null): Box
    {
        $components = [];
        if ($calendarFilters !== null) {
            $query = $service->queryParameters($calendarFilters);
            unset($query['day']);
            $components[] = ActionButton::make('Вернуться к календарю', $this->statisticsUrl($query));
        }
        if ($summary['total'] === 0) {
            $components[] = Alert::make(type: 'info')->content('За выбранные даты записей по качеству нет.');
        }
        foreach ($service->tables() as $key => $definition) {
            if ($summary['categories'][$key] === 0) {
                continue;
            }
            $rows = $service->rows($key, $filters);
            if ($calendarFilters !== null) {
                $rows->appends($service->queryParameters($calendarFilters));
            }
            $paginator = (new PaginatorCaster($rows->toArray(), $rows->items(), $rows->getPageName()))->cast();
            $fields = [
                Date::make('Отчётная дата', 'report_date')->format('d.m.Y'),
            ];
            foreach ($definition['fields'] as $column => $field) {
                if ($field['type'] === 'nomen_division') {
                    $fields[] = Text::make($field['label'], 'nomen_division_name');

                    continue;
                }
                $fields[] = $field['type'] === 'date'
                    ? Date::make($field['label'], $column)->format('d.m.Y')
                    : Text::make($field['label'], $column)->withoutTextWrap();
            }
            $components[] = Box::make($definition['title'].' · '.$summary['categories'][$key], [
                TableBuilder::make($fields, $paginator)->name('quality-'.$key)->skeleton(false),
            ])->customAttributes(['data-quality-table' => $key]);
        }

        return Box::make('Записи · '.$this->periodLabel($filters), $components)
            ->customAttributes(['id' => 'quality-details']);
    }

    private function periodLabel(array $filters): string
    {
        $from = CarbonImmutable::parse($filters['from'])->format('d.m.Y');

        return $filters['from'] === $filters['to'] ? $from : $from.' — '.CarbonImmutable::parse($filters['to'])->format('d.m.Y');
    }
}
