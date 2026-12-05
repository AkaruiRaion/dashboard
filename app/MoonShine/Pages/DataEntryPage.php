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
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Select;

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

        $query = request()->query();
        if (! $user->isSuperUser() && config('data_entry.launch_date')) {
            unset($query['date']);
        }
        $context = app(DataEntryService::class)->context($user, $query);

        if ($context['division'] === null) {
            return [Alert::make(type: 'warning')->content(
                $user->isSuperUser()
                    ? 'Сначала создайте подразделение в справочнике «Подразделения».'
                    : 'Для вашей учётной записи не назначено подразделение. Обратитесь к администратору.',
            )];
        }

        $messages = [];
        abort_if(request()->has('archive'), 403);
        if ($message = session('data_entry_success')) {
            $messages[] = Alert::make(type: 'success')->content(e($message));
        }
        if (($errors = session('errors')) && $errors->any()) {
            $messages[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }

        return [
            ...$messages,
            ...($user->isSuperUser() ? [$this->filters($context, $user)] : []),
            ...$this->formComponents($context, $user),
        ];
    }

    protected function filters(array $context, MoonshineUser $user): Box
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
    private function formComponents(array $context, MoonshineUser $user): array
    {
        if ($context['assignments']->isEmpty()) {
            return [Alert::make(type: 'warning')->content(
                'Для подразделения пока не назначены формы. Администратор может назначить их на вкладке «Назначение форм».',
            )];
        }

        $renderer = app(DataEntryFormRenderer::class);
        $window = [];
        $eventKeys = DataEntryAssignment::eventKeys();
        $daily = $context['assignments']->whereNotIn('form_key', $eventKeys);
        $eventForms = [];
        foreach ($context['assignments']->whereIn('form_key', $eventKeys) as $assignment) {
            $date = ! $user->isSuperUser() && (config('data_entry.launch_date') || $assignment->form_key === 'quality_positions')
                ? now(ReportingCalendar::ZONE)->toDateString() : $context['date'];
            $report = $date === $context['date'] ? $context['reports']->get($assignment->id)
                : DataEntryReport::query()->where('assignment_id', $assignment->id)->whereDate('report_date', $date)->first();
            $eventForms[] = $renderer->render($assignment, $report, $date);
        }
        if ($daily->isEmpty()) {
            return $eventForms;
        }
        if (! $user->isSuperUser() && config('data_entry.launch_date')) {
            $cutoff = app(ReportingCalendar::class)->cutoff($context['date']);
            $now = CarbonImmutable::now(ReportingCalendar::ZONE);
            if (! $cutoff || $now->gte($cutoff) || $context['date'] > $now->toDateString()) {
                return [Alert::make(type: 'info')->content('Ввод за выбранные отчётные сутки закрыт.'), ...$eventForms];
            }
            $window['report_window'] = app(ReportWindowLock::class)->prepare($context['division']->id, $context['date'], $cutoff);
        }
        $forms = $daily->map(
            fn (DataEntryAssignment $assignment): Box => $renderer->render($assignment, $context['reports']->get($assignment->id), $context['date'], $window),
        )->all();

        return [...$forms, ...$eventForms];
    }
}
