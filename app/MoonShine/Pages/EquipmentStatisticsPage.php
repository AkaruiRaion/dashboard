<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\MoonshineUser;
use App\Models\NomenDivision;
use App\MoonShine\StatisticsFilters;
use App\Services\DataEntry\EquipmentStatisticsService;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\ValidationException;
use MoonShine\AssetManager\Js;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Metrics\Wrapped\ValueMetric;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;

class EquipmentStatisticsPage extends Page
{
    public function getTitle(): string
    {
        return 'Сверка оборудования';
    }

    public function getBreadcrumbs(): array
    {
        return ['#' => $this->getTitle()];
    }

    protected function assets(): array
    {
        return [Js::make(Vite::asset('resources/js/equipment-statistics.js'))->customAttributes(['type' => 'module'])];
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user() instanceof MoonshineUser, 403);
        $service = app(EquipmentStatisticsService::class);
        try {
            $filters = $service->filters(request()->query());
        } catch (ValidationException $exception) {
            return [$this->filterForm($service, $service->filters([])), Alert::make(type: 'error')->content(
                implode('<br>', array_map('e', $exception->validator->errors()->all())),
            )];
        }
        $components = [$this->filterForm($service, $filters)];
        if ($filters['source_id'] === null) {
            $components[] = Alert::make()->content('Выберите ответственного — источник формы 10.1. Данные разных ответственных не объединяются.');

            return $components;
        }
        $summary = $service->summary($filters);
        $components[] = Alert::make()->content(
            ($summary['reference_date'] === null ? 'Заполненного отчёта 10.1 на выбранную дату нет.' : 'Состояние ответственного действует с '.$summary['reference_date'].'.')
            .' Данные подразделений — строго за выбранный день. Плановый ремонт ↔ ремонт; внеплановый ремонт ↔ простой. Разница = подразделение − ответственный. Прочерк означает, что сравнение невозможно.',
        );
        if ($summary['unmapped'] > 0) {
            $components[] = Alert::make(type: 'warning')->content('В отчётах оборудования есть строки без номенклатурного подразделения: '.$summary['unmapped'].'. Укажите их в формах 10.1 / 10.2; эти строки исключены из сверки.');
        }
        $components[] = Grid::make([
            ValueMetric::make('Подразделений сопоставлено')->value($summary['compared'])->columnSpan(4, 12),
            ValueMetric::make('Есть расхождения')->value($summary['different'])->columnSpan(4, 12),
            ValueMetric::make('Недостаточно данных')->value($summary['missing'])->columnSpan(4, 12),
        ]);
        $components[] = Box::make('Данные и расхождения', [Tabs::make([
            Tab::make('Сверка', [$this->comparisonTable($summary['rows'])]),
            Tab::make('Ответственный · 10.1', [$this->sourceTable($summary['rows'], 'reference')]),
            Tab::make('Подразделения · 10.2', [$this->sourceTable($summary['rows'], 'local')]),
        ])]);
        if ($summary['compared'] > 0) {
            $components[] = Box::make('Сопоставление показателей, ед.', [
                FlexibleRender::make(view('moonshine.equipment.chart', ['charts' => $summary['charts']])),
            ]);
        } else {
            $components[] = Alert::make()->content('Нет подразделений с заполненными данными с обеих сторон. Отсутствие данных не считается нулём или совпадением.');
        }

        return $components;
    }

    private function filterForm(EquipmentStatisticsService $service, array $filters): Box
    {
        $fields = [
            Date::make('Дата сверки', 'date')->required(),
            Select::make('Ответственный — источник 10.1', 'source_id')->options($service->sources()->all())->nullable()->searchable(),
            Select::make('Номенклатурное подразделение', 'nomen_division_id')->options(NomenDivision::query()->orderBy('name')->pluck('name', 'id')->all())
                ->nullable()->placeholder('Все подразделения')->searchable(),
        ];
        foreach ($fields as $field) {
            $field->wrapperClass('col-span-12 xl:col-span-4');
        }

        return StatisticsFilters::make($this->getUrl(), $filters,
            FormBuilder::make($this->getUrl(), FormMethod::GET)->name('equipment-statistics-filter')
                ->fields([Grid::make($fields)])->fill($filters)->submit('Сравнить'),
            array_filter(['source_id' => $filters['source_id'], 'nomen_division_id' => $filters['nomen_division_id']]),
            daily: true,
        );
    }

    private function comparisonTable(array $rows): TableBuilder
    {
        $items = array_map(function (array $row): array {
            return [
                'name' => $row['name'], 'status' => $row['status'],
                ...collect($row['delta'])->map(fn ($value): string => $value === null ? '—' : ($value > 0 ? '+' : '').number_format($value, 0, ',', ' '))->all(),
            ];
        }, $rows);

        return TableBuilder::make([
            Text::make('Подразделение', 'name'), Text::make('Результат', 'status')->badge(),
            Text::make('Δ Всего', 'total'), Text::make('Δ Ремонт', 'repair'),
            Text::make('Δ Простой / внеплановый ремонт', 'idle'), Text::make('Δ Работает', 'working'),
        ], $items)->searchable();
    }

    private function sourceTable(array $rows, string $source): TableBuilder
    {
        $items = array_map(function (array $row) use ($source): array {
            return [
                'name' => $row['name'], 'status' => $row[$source.'_status'],
                ...collect($row[$source])->except('valid')->map(fn ($value): string => $value === null ? '—' : number_format($value, 0, ',', ' '))->all(),
            ];
        }, $rows);

        return TableBuilder::make([
            Text::make('Подразделение', 'name'), Text::make('Статус', 'status'), Text::make('Всего', 'total'),
            Text::make($source === 'reference' ? 'Плановый ремонт' : 'Ремонт', 'repair'),
            Text::make($source === 'reference' ? 'Внеплановый ремонт' : 'Простой', 'idle'), Text::make('Работает', 'working'),
        ], $items)->searchable();
    }
}
