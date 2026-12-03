<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\CashFlowImportPage;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\Services\Dashboard\CashFlowImport;
use App\Services\Dashboard\CashFlowWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CashFlowImportController extends Controller
{
    public function download(Request $request, CashFlowImport $import, CashFlowWorkbook $workbook): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless($user->canViewSection('cash_flow') || $user->canImportCashFlow(), 403);
        $year = (int) $request->validate(['year' => ['required', 'integer', 'between:1900,9998']])['year'];
        $rows = $import->sheet($year);
        $path = tempnam(storage_path('framework/cache'), 'cash-flow-');
        try {
            $workbook->write($path, $rows);

            return response()->download($path, "Данные ДДС $year.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        }
    }

    public function store(Request $request, CashFlowImport $import, CashFlowWorkbook $workbook): RedirectResponse
    {
        abort_unless($request->user()->canImportCashFlow(), 403);
        $data = $request->validate(['year' => ['required', 'integer', 'between:1900,9998'], 'mode' => ['sometimes', 'required', 'in:skip,replace'], 'workbook' => ['required', 'file', 'extensions:xlsx', 'max:8192']]);
        $year = (int) $data['year'];
        $import->apply($year, $workbook->read($data['workbook']->getRealPath()), ($data['mode'] ?? 'replace') === 'skip');

        return redirect(app(CashFlowImportPage::class)->getUrl().'?year='.$year)->with('cash_flow_status', "Данные за $year год опубликованы.");
    }

    public function assign(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'], 'enabled' => ['required', 'boolean']]);
        Division::query()->whereKey($data['division_id'])->update(['cash_flow_import' => $request->boolean('enabled')]);

        return redirect(app(DivisionFormAssignmentsPage::class)->divisionUrl((int) $data['division_id']))->with('data_entry_success', 'Назначение импорта ДДС сохранено.');
    }
}
