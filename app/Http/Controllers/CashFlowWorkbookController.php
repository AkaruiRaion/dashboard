<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Dashboard\CashFlowImport;
use App\Services\Dashboard\CashFlowWorkbook;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CashFlowWorkbookController extends Controller
{
    public function download(Request $request, CashFlowImport $import, CashFlowWorkbook $workbook): BinaryFileResponse
    {
        abort_unless($request->user()->canDownloadCashFlowWorkbook(), 403);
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
}
