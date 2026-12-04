<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\FanScheduleQuery;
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
        $entry = $user?->canEnterFanSchedule();
        $import = $user?->canImportFanSchedule();
        abort_unless($entry || $import, 403);
        $filter = request()->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $month = $filter['month'] ?? now('Europe/Moscow')->format('Y-m');
        $revision = DB::table('fan_schedule_months')->where('month', $month)->value('revision') ?? 0;
        $rows = app(FanScheduleQuery::class)->months(selectedMonth: $month)->first()['rows'] ?? collect();

        return [Box::make([FlexibleRender::make(view('moonshine.fan-schedule', [
            ...compact('entry', 'import', 'month', 'rows', 'revision'), 'pageUrl' => $this->getUrl(),
        ]))])];
    }
}
