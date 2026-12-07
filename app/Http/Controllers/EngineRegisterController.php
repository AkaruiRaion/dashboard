<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\EngineRegisterPage;
use App\Services\Dashboard\EngineRegister;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EngineRegisterController extends Controller
{
    public function __construct(private EngineRegister $register) {}

    public function history(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->canViewSection('map'), 403);
        $engine = DB::table('engine_register')->where('id', $id)->firstOrFail();

        return response()->json(['versions' => $this->register->history($engine)]);
    }

    public function archive(Request $request): JsonResponse
    {
        abort_unless($request->user()->canViewSection('map'), 403);

        return response()->json(['engines' => DB::table('engine_register')->where('active', false)
            ->orderBy('engine')->get(['id', 'engine', 'place'])]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        abort_unless($request->user()->canEnterEngineRegister(), 403);
        $data = $request->validate(EngineRegisterPage::LIST_FILTERS + [
            'revision' => [$id === null ? 'prohibited' : 'required', 'integer', 'min:1'],
        ]);
        $revision = isset($data['revision']) ? (int) $data['revision'] : null;
        $input = $request->only(array_keys(RegisterWorkbook::fields('map')));
        $savedId = $this->register->save($id, $revision, $input, $request->user()->getKey());
        $listFilters = Arr::only($data, array_keys(EngineRegisterPage::LIST_FILTERS));
        $url = url()->query(app(EngineRegisterPage::class)->getUrl(), $listFilters + ['edit' => $savedId ?? $id]);
        if ($savedId === null) {
            return redirect($url)->withErrors(['revision' => 'Запись уже изменена. Ниже показана актуальная версия. Проверьте значения перед сохранением.']);
        }

        return redirect($url)->with('engine_status', 'Запись сохранена.');
    }

    public function assign(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'], 'enabled' => ['required', 'boolean']]);
        Division::query()->whereKey($data['division_id'])->update(['engine_register_entry' => $request->boolean('enabled')]);

        return redirect(app(DivisionFormAssignmentsPage::class)->divisionUrl((int) $data['division_id']))
            ->with('data_entry_success', 'Назначение для реестра двигателей сохранено.');
    }
}
