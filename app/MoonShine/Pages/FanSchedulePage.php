<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\FanScheduleQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class FanSchedulePage extends Page
{
    public function getTitle(): string
    {
        return 'График вентиляторов';
    }

    protected function components(): iterable
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless($user?->canEnterFanSchedule(), 403);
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
}
