<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry\Pages;

use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\DataEntryReportResource;
use App\MoonShine\Resources\DataEntry\QualityPositionsResource;
use App\Services\DataEntry\DataEntryFormRenderer;
use App\Services\DataEntry\DataEntryService;
use App\Services\DataEntry\ReportingCalendar;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Crud\FormPage;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Select;

/** @extends FormPage<DataEntryReportResource, DataEntryReport> */
class DataEntryReportFormPage extends FormPage
{
    public function getTitle(): string
    {
        return $this->getResource()->getTitle();
    }

    public function getBreadcrumbs(): array
    {
        /** @var DataEntryReportResource $resource */
        $resource = $this->getResource();

        return [
            app(DataEntryPage::class)->getUrl() => 'Внесение данных',
            $resource->getIndexPageUrl() => $this->getTitle(),
            '#' => 'Заполнение',
        ];
    }

    protected function fields(): iterable
    {
        return [];
    }

    protected function topLayer(): array
    {
        return [];
    }

    protected function bottomLayer(): array
    {
        return [];
    }

    protected function mainLayer(): array
    {
        $user = MoonShineAuth::getGuard()->user();
        if (! $user instanceof MoonshineUser) {
            abort(403);
        }

        /** @var DataEntryReportResource $resource */
        $resource = $this->getResource();
        $qualityForm = $resource instanceof QualityPositionsResource;
        $today = now(ReportingCalendar::ZONE)->toDateString();
        $input = request()->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'division_id' => ['nullable', 'integer', 'min:1']]);
        $report = $this->getItem();
        if ($report instanceof DataEntryReport && $report->exists) {
            $assignment = $report->assignment;
            $date = $report->report_date->toDateString();
            if ($date !== app(DataEntryService::class)->periodDate($assignment->form_key, $date)) {
                return [
                    Alert::make()->content('Архив суточного отчёта. Новые данные заполняются в месячной форме.'),
                    app(DataEntryFormRenderer::class)->archive($report),
                ];
            }
        } else {
            $assignments = app(DataEntryService::class)->scopeAssignments($user)
                ->where('form_key', $resource::FORM_KEY)->with('division')->get();
            $divisionId = $input['division_id'] ?? $user->division_id ?? $assignments->first()?->division_id;
            $assignment = $assignments->firstWhere('division_id', $divisionId);
            abort_unless($assignment !== null, 403);
            $date = $qualityForm
                ? ($user->isSuperUser() ? ($input['date'] ?? $today) : $today)
                : ($input['date'] ?? now()->toDateString());
            $report = DataEntryReport::query()->where('assignment_id', $assignment->id)
                ->whereDate('report_date', app(DataEntryService::class)->periodDate($resource::FORM_KEY, $date))->first();
            if ($report === null && config('data_entry.forms.'.$resource::FORM_KEY.'.period') === 'state') {
                $report = app(DataEntryService::class)->latestStateReports([$assignment->id], $date)->get($assignment->id);
            }
        }
        abort_unless($assignment->is_active && app(DataEntryService::class)->canAccessDivision($user, (int) $assignment->division_id), 403);
        if ($qualityForm && $report && $this->isItemExists()
            && ($report->status === DataEntryReport::STATUS_COMPLETED || (! $user->isSuperUser() && $date !== $today))) {
            return [app(DataEntryFormRenderer::class)->archive($report)];
        }
        $components = [];
        if (! $this->isItemExists() && (! $qualityForm || $user->isSuperUser())) {
            $fields = [Date::make('Отчётная дата', 'date')->required()];
            if ($user->isSuperUser()) {
                $fields[] = Select::make('Подразделение', 'division_id')->options(
                    $assignments->mapWithKeys(fn ($item): array => [$item->division_id => $item->division->name])->all(),
                );
            }
            $components[] = FormBuilder::make($resource->getFormPageUrl(), FormMethod::GET)
                ->name('report-period')->fields($fields)->fill(['date' => $date, 'division_id' => $assignment->division_id])->submit('Показать');
        }
        if (($errors = session('errors')) && $errors->any()) {
            $components[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }
        $components[] = app(DataEntryFormRenderer::class)->render($assignment, $report, $date);

        return $components;
    }
}
