<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\RegisterImportPage;
use App\Services\Dashboard\CashFlowImport;
use App\Services\Dashboard\CashFlowWorkbook;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\OpimWorkbook;
use App\Services\Dashboard\RegisterInput;
use App\Services\Dashboard\RegisterWorkbook;
use App\Services\Dashboard\ServiceKpiWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class RegisterImportController extends Controller
{
    public function store(Request $request, string $dataset): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $context = $request->validate($this->contextRules($dataset));
        $data = $request->validate([
            'mode' => [$dataset === 'equipment' ? 'sometimes' : 'required', 'in:skip,replace'],
            'workbook' => ['required', 'file', 'extensions:xlsx', 'max:8192'],
            ...($dataset === 'opim' ? ['as_of' => ['required', 'date_format:Y-m-d']] : []),
        ]);
        $file = $data['workbook'];
        $path = $file->getRealPath();
        $filename = $file->getClientOriginalName();
        $replace = ($data['mode'] ?? 'skip') === 'replace';

        if ($dataset === 'cash-flow') {
            $year = (int) $context['year'];
            app(CashFlowImport::class)->apply($year, (new CashFlowWorkbook)->read($path), ! $replace);
            $message = "Книга ДДС за $year год обработана.";
        } elseif ($dataset === 'kpi') {
            $result = app(ServiceKpiWorkbook::class)->publish((int) $context['year'], $filename, $path, $replace);
            $message = 'Опубликованы месяцы: '.(implode(', ', $result['added']) ?: '—')
                .'. Уже были в реестре: '.(implode(', ', $result['skipped']) ?: '—')
                .'. Без значений: '.(implode(', ', $result['empty']) ?: '—').'.';
        } else {
            if ($dataset === 'opim') {
                $register = app(OpimRegister::class);
                $sheet = $register->sheet((int) $context['sheet']);
                $rows = (new OpimWorkbook($sheet))->positions($path);
                $result = $register->append($sheet['id'], $data['as_of'], $rows, $replace);
            } else {
                $year = isset($context['year']) ? (int) $context['year'] : null;
                $equipment = (new RegisterWorkbook('equipment'))->readEquipment($path, $year);
                $result = app(RegisterInput::class)->import('equipment', $equipment['rows'], $replace, $filename, $equipment['sheet']);
            }

            $changedLabel = $dataset === 'equipment' ? 'Изменено' : 'Заменено';
            $message = "Добавлено: {$result['added']}. $changedLabel: {$result['replaced']}. Пропущено: {$result['skipped']}.";
        }

        return redirect(url()->query(app(RegisterImportPage::SOURCES[$dataset])->getUrl(), $context))
            ->with('register_import_status', $message);
    }

    public function download(Request $request, string $dataset): BinaryFileResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $context = $request->validate($this->contextRules($dataset));

        switch ($dataset) {
            case 'opim':
                $sheet = app(OpimRegister::class)->sheet((int) $context['sheet']);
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
                $workbook = app(ServiceKpiWorkbook::class);
                $rows = $workbook->template((int) $context['year'], allMonths: true);
                $filename = 'KPI '.$context['year'].'.xlsx';
                break;
            default:
                $workbook = new RegisterWorkbook('equipment');
                $rows = [RegisterWorkbook::EQUIPMENT_MONTHLY_HEADER];
                $filename = 'Оборудование.xlsx';
        }

        $path = tempnam(storage_path('framework/cache'), 'register-import-');
        abort_if($path === false, 500);
        try {
            $workbook->write($path, $rows);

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
