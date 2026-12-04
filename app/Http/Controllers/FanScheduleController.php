<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\FanSchedulePage;
use App\Services\Dashboard\FanScheduleWorkbook;
use App\Services\Dashboard\FanScheduleWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class FanScheduleController extends Controller
{
    public function save(Request $request, FanScheduleWriter $writer): RedirectResponse
    {
        abort_unless($request->user()->canEnterFanSchedule(), 403);
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'], 'revision' => ['required', 'integer', 'min:0'],
            'rows' => ['required', 'array', 'min:1', 'max:200'], 'rows.*' => ['array:model,planned_date,plan'],
            'complete' => ['required', 'accepted'],
        ]);
        $month = $data['month'];
        $writer->savePlan($month, $data['rows'], (int) $data['revision']);

        return redirect(app(FanSchedulePage::class)->getUrl().'?month='.$month)
            ->with('fans_status', 'Месячный план сохранён.');
    }

    public function download(Request $request, FanScheduleWorkbook $workbook): BinaryFileResponse
    {
        abort_unless($request->user()->canImportFanSchedule(), 403);
        $path = tempnam(storage_path('framework/cache'), 'fan-template-');
        try {
            $workbook->write($path, [FanScheduleWorkbook::HEADERS]);

            return response()->download($path, 'График вентиляторов.xlsx')->deleteFileAfterSend();
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        }
    }

    public function import(Request $request, FanScheduleWorkbook $workbook, FanScheduleWriter $writer): RedirectResponse
    {
        abort_unless($request->user()->canImportFanSchedule(), 403);
        $data = $request->validate(['mode' => ['sometimes', 'required', 'in:skip,replace'], 'workbook' => ['required', 'file', 'extensions:xlsx', 'max:8192']]);
        $result = $writer->import($workbook->read($data['workbook']->getRealPath()), ($data['mode'] ?? 'skip') === 'replace');

        return redirect(app(FanSchedulePage::class)->getUrl())
            ->with('fans_status', "Добавлено записей: {$result['added']}. Пропущено дублей: {$result['duplicates']}.".($result['replaced'] ? " Заменено: {$result['replaced']}." : ''));
    }

    public function assign(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'],
            'fan_schedule_entry' => ['required', 'boolean'], 'fan_schedule_import' => ['required', 'boolean']]);
        Division::query()->whereKey($data['division_id'])->update([
            'fan_schedule_entry' => $request->boolean('fan_schedule_entry'), 'fan_schedule_import' => $request->boolean('fan_schedule_import'),
        ]);

        return redirect(app(DivisionFormAssignmentsPage::class)->divisionUrl((int) $data['division_id']))
            ->with('data_entry_success', 'Назначения для графика вентиляторов сохранены.');
    }
}
