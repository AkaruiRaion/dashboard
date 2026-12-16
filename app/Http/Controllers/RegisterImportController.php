<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\RegisterImportJournalPage;
use App\MoonShine\Pages\RegisterImportPage;
use App\Services\Dashboard\CashFlowImport;
use App\Services\Dashboard\CashFlowPublication;
use App\Services\Dashboard\CashFlowWorkbook;
use App\Services\Dashboard\ImportQueue;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\OpimWorkbook;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\ServiceKpiWorkbook;
use App\Services\Dashboard\SszRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class RegisterImportController extends Controller
{
    public function status(Request $request, int $run): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);

        $attempt = DB::table('register_import_runs')->where('id', $run)->firstOrFail();
        $progress = $attempt->dataset === 'ssz' ? [
            'total' => $attempt->row_count, 'processed' => app(SszRegister::class)->sheets($run)->count(),
        ] : [];

        return response()->json(['status' => $attempt->status, 'stage' => $attempt->stage, 'attempts' => $attempt->attempts ?? 0, ...$progress],
            headers: ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, string $dataset): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        if (in_array($dataset, ['equipment', 'kpi'], true)) {
            return $this->storeJournaled($request, $dataset);
        }

        if ($dataset === 'opim') {
            return $this->storeOpim($request);
        }

        $context = $request->validate($this->contextRules($dataset));
        $data = $request->validate([
            'mode' => ['required', 'in:skip,replace'],
            'format' => ['sometimes', 'required', 'in:flows,balances,project'],
            'month' => ['nullable', 'integer', 'between:1,12', 'prohibited_if:format,project'],
        ]);
        $file = $request->file('workbook');
        $file = $file instanceof UploadedFile ? $file : null;
        $result = app(CashFlowPublication::class)->import(
            $file?->isValid() ? ($file->getRealPath() ?: null) : null, $file?->getClientOriginalName(),
            (int) $context['year'], $data['format'] ?? 'project', isset($data['month']) ? (int) $data['month'] : null,
            $data['mode'], $request->user()->getKey(), $request->user()->name,
        );
        $url = url()->query(app(RegisterImportPage::SOURCES[$dataset])->getUrl(), $context);
        $request->session()->flash('cash_result', $result);
        $request->session()->flashInput($data);
        $redirect = redirect($url);
        if ($result['errors']) {
            $redirect->withErrors(['workbook' => $result['errors']]);
        }

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : $redirect;
    }

    private function storeOpim(Request $request): RedirectResponse|JsonResponse
    {
        $legacy = $request->has('sheet') && ! $request->has('format');
        if ($legacy) {
            $context = $request->validate($this->contextRules('opim'));
            $sheet = app(OpimRegister::class)->sheet((int) $context['sheet']);
            $year = $sheet['reportYear'];
            $kind = $sheet['kind'];
            $format = 'project';
        } else {
            $kind = $request->validate(['kind' => ['required', 'in:both,gazprom,operators']])['kind'];
            $year = $request->input('year');
            $format = $request->input('format');
            $context = [];
        }
        $file = $request->file('workbook');
        $file = $file instanceof UploadedFile ? $file : null;
        $results = app(RegisterImportJournal::class)->opim(
            $file?->isValid() ? ($file->getRealPath() ?: null) : null, $file?->getClientOriginalName(),
            $year, $format, $kind === 'both' ? array_keys(OpimRegister::SOURCES) : [$kind], $request->input('mode'),
            operatorId: $request->user()->getKey(), operatorName: $request->user()->name, asOf: $request->input('as_of'),
            sheetId: $legacy ? $sheet['id'] : null,
        );
        if (! $legacy || app(ImportQueue::class)->enabled('opim')) {
            $context['run'] = reset($results)['id'];
        } else {
            $request->session()->flash('opim_results', $results);
        }
        $url = url()->query(app(RegisterImportPage::SOURCES['opim'])->getUrl(), $context);
        $request->session()->flashInput(array_filter(['kind' => $kind, 'format' => $format, 'year' => $year] + $request->only('as_of', 'mode'), 'is_scalar'));
        $errors = collect($results)->pluck('errors')->flatten()->unique()->values()->all();
        $redirect = redirect($url);
        if ($errors) {
            $redirect->withErrors(['workbook' => $errors]);
        }

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : $redirect;
    }

    private function storeJournaled(Request $request, string $dataset): RedirectResponse|JsonResponse
    {
        $file = $request->file('workbook');
        $file = $file instanceof UploadedFile ? $file : null;
        $path = $file?->isValid() ? $file->getRealPath() : null;
        $arguments = [
            $path ?: null,
            $file?->getClientOriginalName(),
            $request->input('year'),
            $request->input('mode', $dataset === 'equipment' ? 'skip' : null),
            'operatorId' => $request->user()->getKey(),
            'operatorName' => $request->user()->name,
        ];
        $journal = app(RegisterImportJournal::class);
        $result = $dataset === 'kpi' ? $journal->kpi(...$arguments) : $journal->equipment(...$arguments);
        $url = url()->query(app(RegisterImportJournalPage::class)->getUrl(), ['run' => $result['id']]);
        if ($request->expectsJson()) {
            return response()->json(['redirect' => $url]);
        }
        if ($result['errors']) {
            return redirect($url)->withErrors($result['errors']);
        }
        if ($dataset === 'kpi' || $result['counts'] === null) {
            return redirect($url);
        }
        $counts = $result['counts'];

        return redirect($url)->with('register_import_status', "Добавлено: {$counts['added']}. Изменено: {$counts['replaced']}. Пропущено: {$counts['skipped']}.");
    }

    public function download(Request $request, string $dataset): BinaryFileResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        if ($dataset === 'opim' && $request->input('format') === 'original') {
            $path = storage_path('app/excel-templates/ОПиМ.xlsx');
            abort_unless(is_file($path), 404);

            return response()->download($path, 'ОПиМ.xlsx', ['Cache-Control' => 'private, no-store']);
        }
        $context = $dataset === 'opim' && $request->has('kind')
            ? $request->validate(['kind' => ['required', 'in:gazprom,operators'], 'year' => ['required', 'integer', 'between:1900,9998']])
            : $request->validate($this->contextRules($dataset));

        switch ($dataset) {
            case 'equipment':
                return response()->download(storage_path('app/excel-templates/equipment-project.xlsx'), 'Оборудование.xlsx', [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'Cache-Control' => 'private, no-store',
                ]);
            case 'opim':
                $register = app(OpimRegister::class);
                $sheet = isset($context['kind']) ? $register->annual($context['kind'], (int) $context['year']) : $register->sheet((int) $context['sheet']);
                $workbook = new OpimWorkbook($sheet);
                $rows = [array_column($sheet['fields'], 1)];
                $filename = $sheet['name'].'.xlsx';
                break;
            case 'cash-flow':
                $workbook = new CashFlowWorkbook;
                $rows = app(CashFlowImport::class)->sheet((int) $context['year']);
                $filename = 'Данные ДДС '.$context['year'].'.xlsx';
                break;
            case 'kpi':
                $filename = 'KPI '.$context['year'].'.xlsx';
                break;
        }

        $path = tempnam(storage_path('framework/cache'), 'register-import-');
        abort_if($path === false, 500);
        try {
            if ($dataset === 'kpi') {
                app(ServiceKpiWorkbook::class)->writeTemplate($path, (int) $context['year']);
            } else {
                $workbook->write($path, $rows);
            }

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend();
        } catch (Throwable $exception) {
            unlink($path);
            throw $exception;
        }
    }

    private function contextRules(string $dataset): array
    {
        return match ($dataset) {
            'opim' => ['sheet' => ['required', 'integer', 'min:1']],
            'cash-flow', 'kpi' => ['year' => ['required', 'integer', 'between:1900,9998']],
            'equipment' => ['year' => ['nullable', 'integer', 'between:1900,9998']],
        };
    }
}
