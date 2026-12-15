<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\SszImportPage;
use App\Services\Dashboard\ImportFiles;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\SszRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SszImportController extends Controller
{
    public function download(Request $request): BinaryFileResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);

        return response()->download(storage_path('app/excel-templates/ssz-project.xlsx'), 'ССЗ.xlsx', ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, RegisterImportJournal $journal): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperUser(), 403);
        $data = $request->validate([
            'workbook' => ['required', 'file', 'extensions:xlsx', 'max:'.intdiv(ImportFiles::SSZ_MAX_BYTES, 1024)],
            'mode' => ['prohibited'], 'replace' => ['prohibited'],
        ], [
            'workbook.extensions' => 'Сохраните книгу в формате XLSX и загрузите её повторно.',
            'workbook.max' => ImportFiles::sizeError('ssz'),
        ]);
        $file = $data['workbook'];
        $result = $journal->ssz($file->getRealPath(), $file->getClientOriginalName(), 'manual', $user->id, $user->name);

        $url = url()->query(app(SszImportPage::class)->getUrl(), ['run' => $result['ssz_run']]);

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : redirect($url);
    }

    public function update(Request $request, string $row, SszRegister $register): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperUser(), 403);
        $field = $request->input('field');
        $run = filter_var($request->input('run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $url = url()->query(app(SszImportPage::class)->getUrl(), array_filter([
            'row' => $row, 'field' => is_string($field) && isset(SszRegister::fields()[$field]) ? $field : null, 'run' => $run,
        ]));
        try {
            $data = $request->validate([
                'revision' => ['required', 'integer', 'min:1'], 'field' => ['required', 'string'], 'value' => ['present', 'nullable', 'string'],
            ]);
            $register->correct($row, (int) $data['revision'], $data['field'], $data['value'], $user);
        } catch (ValidationException $error) {
            throw $error->redirectTo($url);
        }

        return redirect($url)->with('ssz_correction_status', 'Значение сохранено.');
    }
}
