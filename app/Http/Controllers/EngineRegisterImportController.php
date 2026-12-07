<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\EngineRegisterPage;
use App\Services\Dashboard\EngineRegister;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EngineRegisterImportController extends Controller
{
    public function download(Request $request): BinaryFileResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);

        return response()->download(storage_path('app/excel-templates/engine-register-project.xlsx'), 'Карта.xlsx', ['Cache-Control' => 'private, no-store']);
    }

    public function preview(Request $request, EngineRegister $register): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validateWithBag('engineImport', EngineRegisterPage::LIST_FILTERS + [
            'workbook' => ['required', 'file', 'extensions:xlsx', 'max:8192'],
            'mode' => ['required', 'in:incremental,full'],
            'snapshot_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
        ]);
        $file = $data['workbook'];
        $filters = Arr::only($data, array_keys(EngineRegisterPage::LIST_FILTERS));
        $page = app(EngineRegisterPage::class);
        $replace = $data['mode'] === 'full';
        $source = Str::limit($file->getClientOriginalName(), 255, '');
        $date = $data['snapshot_date'];
        try {
            $rows = (new RegisterWorkbook('map'))->read($file->getRealPath());
            $preview = $register->previewImport($rows, $replace, $source, $date);
        } catch (ValidationException $exception) {
            return redirect($page->importUrl($filters))->withInput($request->only(['mode', 'snapshot_date']))
                ->withErrors($exception->errors(), 'engineImport');
        }

        $id = (string) Str::uuid();
        $request->session()->cache()->put('engine-register-import.'.$id, [
            'operator_id' => $request->user()->getKey(),
            'rows' => $rows,
            'replace' => $replace,
            'source' => $source,
            'date' => $date,
            ...$preview,
        ], now()->addMinutes(15));

        return redirect($page->importUrl(['import_preview' => $id, ...$filters]));
    }

    public function publish(Request $request, EngineRegister $register): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validateWithBag('engineImport', EngineRegisterPage::LIST_FILTERS + ['preview_id' => ['required', 'uuid']]);
        $cache = $request->session()->cache();
        $key = 'engine-register-import.'.$data['preview_id'];
        $preview = $cache->get($key);
        $url = app(EngineRegisterPage::class)->importUrl(Arr::only($data, array_keys(EngineRegisterPage::LIST_FILTERS)));
        if (! $preview || $preview['operator_id'] !== $request->user()->getKey()) {
            return redirect($url)->withErrors(['workbook' => 'Предпросмотр недоступен. Выберите книгу и проверьте её заново.'], 'engineImport');
        }

        try {
            $result = $register->import(
                $preview['rows'], $preview['replace'], $preview['source'], $preview['date'],
                $preview['operator_id'], $preview['token'], $data['preview_id'],
            );
        } catch (ValidationException $exception) {
            $cache->forget($key);

            return redirect($url)->withErrors($exception->errors(), 'engineImport');
        }
        $cache->forget($key);

        return redirect($url)->with('engine_import_status', $result);
    }
}
