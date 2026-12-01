<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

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
        $filter = request()->validate(['month' => ['sometimes', 'date_format:Y-m'],
            'planned_date' => ['sometimes', 'required_with:model', 'date_format:Y-m-d'], 'model' => ['required_with:planned_date', 'string', 'max:255']]);
        $months = DB::table('fan_schedule_months')->orderByDesc('month')->pluck('month');
        $month = $filter['month'] ?? $months->first();
        $revision = DB::table('fan_schedule_months')->where('month', $month)->value('revision');
        $rows = DB::table('fan_schedule_rows')->where('month', $month)->orderBy('planned_date')->orderBy('model')->get();
        $edit = isset($filter['planned_date'], $filter['model'])
            ? $rows->first(fn (object $row): bool => $row->planned_date === $filter['planned_date'] && $row->model === $filter['model'])
            : null;

        return [Box::make([FlexibleRender::make(view('moonshine.fan-schedule', [
            ...compact('entry', 'import', 'month', 'months', 'rows', 'edit', 'revision'), 'pageUrl' => $this->getUrl(),
        ]))])];
    }
}
