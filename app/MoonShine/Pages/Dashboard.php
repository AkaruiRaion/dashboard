<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\SafetyQuery;
use App\Services\DataEntry\DashboardStatisticsService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Dashboard as BaseDashboard;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Collapse;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;

class Dashboard extends BaseDashboard
{
    public function getTitle(): string
    {
        return 'Главная';
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);

        $service = app(DashboardStatisticsService::class);
        try {
            $filters = $service->filters(request()->query());
        } catch (ValidationException $exception) {
            return [
                $this->filterPanel($service->filters(['preset' => 'custom'])),
                Alert::make(type: 'error')->content(implode('<br>', array_map('e', $exception->validator->errors()->all()))),
            ];
        }
        $statistics = $service->summary($filters);

        return [
            $this->filterPanel($filters),
            FlexibleRender::make(view('moonshine.dashboard', [
                'statistics' => $statistics,
                'injury' => app(SafetyQuery::class)->period($filters['to'], $filters['to'], withJournal: false),
                'filters' => $filters,
                'attendanceUrl' => app(AttendanceEntryStatisticsPage::class)->statisticsUrl($this->detailQuery($filters)),
                'qualityUrl' => app(QualityStatisticsPage::class)->statisticsUrl($this->detailQuery($filters) + ['status' => 'completed']),
            ])),
        ];
    }

    private function filterPanel(array $filters): Box
    {
        $buttons = [];
        foreach (['today' => 'Сегодня', 'month' => 'Текущий месяц', 'quarter' => 'Квартал', 'year' => 'Год'] as $key => $label) {
            $button = ActionButton::make($label, route('moonshine.index', ['preset' => $key]));
            if ($filters['preset'] === $key) {
                $button->primary()->customAttributes(['aria-current' => 'true']);
            }
            $buttons[] = $button;
        }
        $fields = [
            Select::make('Период', 'period')->options(['day' => 'Конкретная дата', 'month' => 'Конкретный месяц', 'range' => 'Произвольный период'])->native(),
            Date::make('Дата', 'date')->showWhen('period', 'day')->required(),
            Text::make('Месяц', 'month')->customAttributes(['type' => 'month'])->showWhen('period', 'month')->required(),
            Date::make('С', 'from')->showWhen('period', 'range')->required(),
            Date::make('По', 'to')->showWhen('period', 'range')->required()->hint('Не более 366 дней.'),
        ];
        $form = FormBuilder::make(route('moonshine.index'), FormMethod::GET)->name('dashboard-period')
            ->fields([
                Hidden::make('preset')->setValue('custom'),
                Grid::make(array_map(fn ($field): Column => Column::make([$field], 6, 12), $fields)),
            ])->fill($filters)->submit('Применить период');
        $range = CarbonImmutable::parse($filters['from'])->format('d.m.Y').' — '.CarbonImmutable::parse($filters['to'])->format('d.m.Y');

        return Box::make('Показатели предприятия · '.$range, [
            Flex::make($buttons)->justifyAlign('start')->wrap(),
            Collapse::make('Подробный фильтр', [$form])->open($filters['preset'] === 'custom')->persist(false),
        ]);
    }

    private function detailQuery(array $filters): array
    {
        return ['period' => 'range', 'from' => $filters['from'], 'to' => $filters['to']];
    }
}
