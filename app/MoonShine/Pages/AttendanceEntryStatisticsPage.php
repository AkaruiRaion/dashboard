<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\Division;
use App\Models\MoonshineUser;
use App\Services\DataEntry\AttendanceStatisticsService;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\ValidationException;
use MoonShine\AssetManager\Js;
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
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;

class AttendanceEntryStatisticsPage extends Page
{
    public function getTitle(): string
    {
        return 'Статистика посещаемости';
    }

    public function getBreadcrumbs(): array
    {
        return ['#' => $this->getTitle()];
    }

    protected function assets(): array
    {
        return [Js::make(Vite::asset('resources/js/attendance-statistics.js'))->customAttributes(['type' => 'module'])];
    }

    public function statisticsUrl(array $query = []): string
    {
        return $this->getUrl().($query === [] ? '' : '?'.http_build_query($query));
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user() instanceof MoonshineUser, 403);
        $service = app(AttendanceStatisticsService::class);
        try {
            $filters = $service->filters(request()->query());
        } catch (ValidationException $exception) {
            return [$this->filterForm($service->filters([])), Alert::make(type: 'error')->content(
                implode('<br>', array_map('e', $exception->validator->errors()->all())),
            )];
        }
        $summary = $service->summary($filters);
        $dayUrl = fn (string $day): string => $this->statisticsUrl(['period' => 'day', 'date' => $day, 'division_id' => $filters['division_id']]);
        $divisionUrl = fn (int $id): string => $this->statisticsUrl([...$filters, 'division_id' => $id]);
        $chartData = [
            'totals' => $summary['totals'],
            'days' => array_map(fn (array $day): array => [...$day, 'url' => $dayUrl($day['date'])], $summary['days']),
            'divisions' => array_map(fn (array $division): array => [...$division, 'url' => $divisionUrl((int) $division['id'])],
                array_slice(array_values(array_filter($summary['divisions'], fn (array $row): bool => $row['rate'] !== null)), 0, 12)),
        ];

        return [
            $this->filterForm($filters),
            FlexibleRender::make(view('moonshine.attendance.dashboard', compact('summary', 'filters', 'chartData'))),
            Box::make('Детализация', [
                Tabs::make([
                    Tab::make('По подразделениям', [$this->divisionTable($summary['divisions'], $divisionUrl)]),
                    Tab::make('По дням', [$this->dailyTable($summary['days'], $dayUrl)]),
                ]),
            ]),
        ];
    }

    private function filterForm(array $filters): Box
    {
        $fields = [
            Select::make('Период', 'period')->options(['day' => 'Один день', 'month' => 'Месяц', 'range' => 'Произвольный период'])->native(),
            Date::make('Дата', 'date')->showWhen('period', 'day')->required(),
            Text::make('Месяц', 'month')->customAttributes(['type' => 'month'])->showWhen('period', 'month')->required(),
            Date::make('С', 'from')->showWhen('period', 'range')->required(),
            Date::make('По', 'to')->showWhen('period', 'range')->required()->hint('До 366 дней.'),
            Select::make('Подразделение', 'division_id')->options(Division::query()->orderBy('name')->pluck('name', 'id')->all())
                ->nullable()->placeholder('Все подразделения')->searchable(),
        ];
        foreach ($fields as $field) {
            $field->wrapperClass('col-span-12 xl:col-span-4');
        }

        return Box::make('Период и подразделение', [
            FormBuilder::make($this->getUrl(), FormMethod::GET)->name('attendance-filter')
                ->fields([Grid::make($fields)])->fill($filters)->submit('Показать статистику')
                ->buttons([
                    ActionButton::make('Сегодня', $this->statisticsUrl(['period' => 'day', 'date' => now()->toDateString(), 'division_id' => $filters['division_id']])),
                    ActionButton::make('Текущий месяц', $this->statisticsUrl(['division_id' => $filters['division_id']])),
                ]),
        ]);
    }

    private function columns(): array
    {
        return [
            Text::make('План', 'plan'), Text::make('Явка', 'actual'), Text::make('Неявки', 'absent'),
            Text::make('Без причины', 'unexcused'), Text::make('Явка, %', 'rate'), Text::make('Отчётов', 'reports'),
        ];
    }

    private function formatRows(array $rows): array
    {
        return array_map(static function (array $row): array {
            foreach (['plan', 'actual', 'absent', 'unexcused', 'rate'] as $key) {
                $row[$key] = $row[$key] === null ? '—' : number_format($row[$key], $key === 'rate' ? 1 : 0, ',', ' ');
            }

            return $row;
        }, $rows);
    }

    private function divisionTable(array $rows, callable $url): TableBuilder
    {
        return TableBuilder::make([Text::make('Подразделение', 'name'), ...$this->columns()], $this->formatRows($rows))
            ->buttons([ActionButton::make('Подробнее', fn (array $row): string => $url((int) $row['id']))])->searchable();
    }

    private function dailyTable(array $rows, callable $url): TableBuilder
    {
        return TableBuilder::make([Text::make('Дата', 'label'), ...$this->columns()], $this->formatRows($rows))
            ->buttons([ActionButton::make('Открыть день', fn (array $row): string => $url($row['date']))])->searchable();
    }
}
