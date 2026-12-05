<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\FanSchedulePage;
use App\Services\Dashboard\FanScheduleWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class FanScheduleController extends Controller
{
    public function save(Request $request, FanScheduleWriter $writer): RedirectResponse
    {
        abort_unless($request->user()->canEnterFanSchedule(), 403);
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'], 'revision' => ['required', 'integer', 'min:0'],
            'rows' => ['required', 'array', 'list', 'min:1', 'max:200'], 'rows.*' => ['array:model,planned_date,plan'],
            'rows.*.model' => ['required', 'string', 'max:255', 'not_regex:/^=/'],
            'rows.*.planned_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'rows.*.plan' => ['required', 'integer', 'between:0,4294967295'],
            'complete' => ['required', 'accepted'],
        ], [], [
            'rows.*.model' => 'Изделие (строка :position)',
            'rows.*.planned_date' => 'Дата выпуска (строка :position)',
            'rows.*.plan' => 'План, шт. (строка :position)',
        ]);
        $month = $data['month'];
        $writer->savePlan($month, $data['rows'], (int) $data['revision']);

        return redirect(app(FanSchedulePage::class)->getUrl().'?month='.$month)
            ->with('fans_status', 'Месячный план сохранён.');
    }

    public function assign(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'],
            'fan_schedule_entry' => ['required', 'boolean']]);
        Division::query()->whereKey($data['division_id'])->update([
            'fan_schedule_entry' => $request->boolean('fan_schedule_entry'),
        ]);

        return redirect(app(DivisionFormAssignmentsPage::class)->divisionUrl((int) $data['division_id']))
            ->with('data_entry_success', 'Назначения для графика вентиляторов сохранены.');
    }
}
