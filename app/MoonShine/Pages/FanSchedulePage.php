<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\MoonShine\Resources\DataEntry\FanFactResource;
use App\MoonShine\Resources\DataEntry\Pages\FormJournalRecordsView;
use App\Services\Dashboard\FanScheduleQuery;
use App\Services\Dashboard\FanScheduleWriter;
use App\Services\DataEntry\FormJournalRecords;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class FanSchedulePage extends Page
{
    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return ['#' => $this->getTitle()];
    }

    public function getTitle(): string
    {
        return 'График вентиляторов';
    }

    public function baselineUrl(string $plannedDate, string $model, string $action, array $params = []): string
    {
        return url()->query($this->getUrl(), [...$params, 'month' => substr($plannedDate, 0, 7),
            'planned_date' => $plannedDate, 'model' => $model, 'baseline_action' => $action]);
    }

    protected function components(): iterable
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless($user?->canEnterFanSchedule(), 403);
        if (request()->has('baseline_action')) {
            abort_unless($user->isSuperUser(), 403);

            return $this->baseline();
        }
        $filter = request()->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $month = $filter['month'] ?? now('Europe/Moscow')->format('Y-m');
        $revision = DB::table('fan_schedule_months')->where('month', $month)->value('revision') ?? 0;
        $releases = app(FanScheduleQuery::class)->months(selectedMonth: $month)->first()['rows'] ?? collect();
        $byRelease = $releases->keyBy(fn (object $row): string => $row->planned_date.' | '.$row->model);
        $retry = old('month') === $month && is_array(old('rows'));
        $rows = $retry
            ? collect(old('rows'))->filter(fn (mixed $row): bool => is_array($row))->values()
            : $releases->map(fn (object $row): array => (array) $row);
        $rows = $rows->map(function (array $row) use ($byRelease): array {
            $row = array_filter($row, 'is_scalar');
            $key = ($row['planned_date'] ?? '').' | '.($row['model'] ?? '');

            return ['release' => $byRelease->pull($key), ...Arr::only($row, ['model', 'plan', 'planned_date'])];
        })->all();
        $date = CarbonImmutable::parse($month.'-01');
        $models = DB::table('fan_schedule_rows')->distinct()->orderBy('model')->pluck('model');

        return [Box::make([FlexibleRender::make(view('moonshine.fan-schedule', [
            ...compact('month', 'date', 'rows', 'releases', 'models'), 'pageUrl' => $this->getUrl(),
            'revision' => $retry ? old('revision') : $revision,
        ]))])];
    }

    private function baseline(): array
    {
        $data = request()->validate([
            'planned_date' => ['required', 'date_format:Y-m-d'],
            'model' => ['required', 'string', 'max:255'],
            'baseline_action' => ['required', 'in:show,edit,delete,history'],
        ]);
        $writer = app(FanScheduleWriter::class);
        $records = app(FormJournalRecords::class);
        $filters = $records->filters(request()->query());
        $row = $writer->baseline($data['planned_date'], $data['model']);
        $action = $data['baseline_action'];
        $fromSchedule = request()->boolean('from_schedule');
        $pageUrl = $fromSchedule ? url()->query($this->getUrl(), ['month' => $row->month])
            : app(FanFactResource::class)->getIndexPageUrl(['tab' => 'records', ...$filters]);
        $back = ActionButton::make($fromSchedule ? 'К месячному графику' : 'К списку записей', $pageUrl);
        if ($action === 'history') {
            return [$back, app(FormJournalRecordsView::class)->renderHistory('fan_daily_fact', $writer->baselineKey($row->planned_date, $row->model))];
        }

        $version = $records->token($row);
        $saveUrl = route('moonshine.fans.baseline', [...$filters, 'from_schedule' => $fromSchedule ? 1 : 0]);

        $view = app(FormJournalRecordsView::class);
        $url = fn (string $target): string => $this->baselineUrl($row->planned_date, $row->model, $target, $filters + ['from_schedule' => $fromSchedule ? 1 : 0]);
        $navigation = $fromSchedule ? $back : $view->recordNavigation($pageUrl, $url, $action);

        return [$navigation, $view->recordPanel('Месячный график · исходный факт', [FlexibleRender::make(view(
            'moonshine.fan-baseline-edit', compact('row', 'action', 'version', 'saveUrl'),
        ))], $action === 'show' ? $url('edit') : null)];
    }
}
