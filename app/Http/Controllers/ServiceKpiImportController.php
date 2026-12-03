<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\ServiceKpiImportPage;
use App\Services\Dashboard\ServiceKpiWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ServiceKpiImportController extends Controller
{
    public function store(Request $request, ServiceKpiWorkbook $workbook): RedirectResponse
    {
        abort_unless($request->user()->canImportServiceKpi(), 403);
        $data = $request->validate(['year' => ['required', 'integer', 'between:1900,9998'], 'mode' => ['sometimes', 'required', 'in:skip,replace'], 'workbook' => ['required', 'file', 'extensions:xlsx', 'max:8192']]);
        $file = $data['workbook'];
        $result = $workbook->publish((int) $data['year'], $file->getClientOriginalName(), $file->getRealPath(), ($data['mode'] ?? 'skip') === 'replace');

        return redirect(app(ServiceKpiImportPage::class)->getUrl().'?year='.$data['year'])->with('kpi_status', (($data['mode'] ?? 'skip') === 'replace' ? 'Опубликованы: ' : 'Добавлены: ').(implode(', ', $result['added']) ?: '—').'. Уже были в регистре: '.(implode(', ', $result['skipped']) ?: '—').'. Без значений: '.(implode(', ', $result['empty']) ?: '—').'.');
    }

    public function download(Request $request, ServiceKpiWorkbook $workbook): BinaryFileResponse
    {
        abort_unless($request->user()->canImportServiceKpi(), 403);
        $year = (int) $request->validate(['year' => ['required', 'integer', 'between:1900,9998']])['year'];
        $path = tempnam(storage_path('framework/cache'), 'kpi-template-');
        try {
            $workbook->write($path, $workbook->template($year, $request->input('mode') === 'replace'));

            return response()->download($path, "KPI служб $year.xlsx", ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        }
    }

    public function assign(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'], 'enabled' => ['required', 'boolean']]);
        Division::query()->whereKey($data['division_id'])->update(['service_kpi_import' => $request->boolean('enabled')]);

        return redirect(app(DivisionFormAssignmentsPage::class)->divisionUrl((int) $data['division_id']))->with('data_entry_success', 'Назначение импорта KPI сохранено.');
    }
}
