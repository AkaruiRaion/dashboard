<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\EngineRegisterPage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EngineRegisterController extends Controller
{
    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        abort_unless($request->user()->canEnterEngineRegister(), 403);
        $data = $request->validate([
            'engine' => ['required', 'string', 'max:255'],
            'runtime' => ['nullable', 'integer', 'between:0,4294967295'],
            'place' => ['required', 'string', 'max:255'],
            'area' => ['nullable', 'required_with:region', 'in:russia,foreign'],
            'region' => ['nullable', 'required_with:area', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'operator' => ['nullable', 'string', 'max:255'],
            'revision' => [$id === null ? 'prohibited' : 'required', 'integer', 'min:1'],
        ]);
        $revision = $data['revision'] ?? null;
        unset($data['revision']);
        try {
            if ($id === null) {
                $id = DB::table('engine_register')->insertGetId($data);
            } else {
                $changed = DB::table('engine_register')->where('id', $id)->where('revision', $revision)
                    ->update([...$data, 'revision' => DB::raw('revision + 1')]);
                if (! $changed) {
                    throw ValidationException::withMessages(['revision' => 'Запись была изменена. Откройте её заново и проверьте значения.']);
                }
            }
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['engine' => 'Двигатель с таким номером уже есть в реестре.']);
        }

        return redirect(app(EngineRegisterPage::class)->getUrl().'?edit='.$id)->with('engine_status', 'Запись сохранена.');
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
