<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\OpimRegistersPage;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\OpimWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OpimController extends Controller
{
    public function save(Request $request, int $sheet, OpimRegister $register): RedirectResponse
    {
        abort_unless($request->user()->canEnterOpim(), 403);
        $data = $request->validate(['as_of' => ['required', 'date_format:Y-m-d'], 'revision' => ['required', 'integer', 'min:1'],
            'position' => ['nullable', 'string', 'max:100'], 'values' => ['required', 'array']]);
        $register->save($sheet, (int) $data['revision'], $data['as_of'], $data['position'] ?? null, $data['values']);

        return redirect(app(OpimRegistersPage::class)->getUrl().'?sheet='.$sheet)->with('opim_status', 'Позиция сохранена.');
    }

    public function import(Request $request, int $sheet, OpimRegister $register): RedirectResponse
    {
        abort_unless($request->user()->canImportOpim(), 403);
        $data = $request->validate(['as_of' => ['required', 'date_format:Y-m-d'], 'mode' => ['sometimes', 'required', 'in:skip,replace'], 'workbook' => ['required', 'file', 'extensions:xlsx', 'max:8192']]);
        $book = new OpimWorkbook($register->sheet($sheet));
        $result = $register->append($sheet, $data['as_of'], $book->positions($data['workbook']->getRealPath()), ($data['mode'] ?? 'skip') === 'replace');

        return redirect(app(OpimRegistersPage::class)->getUrl().'?sheet='.$sheet)
            ->with('opim_status', "Добавлено позиций: {$result['added']}. Пропущено дублей: {$result['skipped']}.".($result['replaced'] ? " Заменено: {$result['replaced']}." : ''));
    }

    public function download(Request $request, int $sheet, OpimRegister $register): BinaryFileResponse
    {
        abort_unless($request->user()->canViewSection('opim') || $request->user()->canImportOpim(), 403);
        $record = $register->sheet($sheet);
        $path = tempnam(storage_path('framework/cache'), 'opim-');
        try {
            (new OpimWorkbook($record))->downloadTo($path);

            return response()->download($path, $record['name'].'.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        }
    }

    public function assign(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'],
            'opim_entry' => ['required', 'boolean'], 'opim_import' => ['required', 'boolean']]);
        Division::query()->whereKey($data['division_id'])->update(['opim_entry' => $request->boolean('opim_entry'), 'opim_import' => $request->boolean('opim_import')]);

        return redirect(app(DivisionFormAssignmentsPage::class)->divisionUrl((int) $data['division_id']))->with('data_entry_success', 'Назначения ОПиМ сохранены.');
    }
}
