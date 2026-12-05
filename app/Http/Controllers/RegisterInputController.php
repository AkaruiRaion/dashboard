<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\RegisterInputPage;
use App\Services\Dashboard\MonthlyRegisterEntry;
use App\Services\Dashboard\RegisterInput;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RegisterInputController extends Controller
{
    public function assign(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'],
            'datasets' => ['nullable', 'array'], 'datasets.*' => ['required', 'distinct', Rule::in(array_keys(RegisterWorkbook::OPTIONS))]]);
        DB::transaction(function () use ($data): void {
            DB::table('divisions')->where('id', $data['division_id'])->lockForUpdate()->firstOrFail();
            DB::table('register_input_grants')->where('division_id', $data['division_id'])
                ->whereIn('dataset', array_keys(RegisterWorkbook::OPTIONS))->delete();
            foreach ($data['datasets'] ?? [] as $dataset) {
                DB::table('register_input_grants')->insert(['division_id' => $data['division_id'], 'dataset' => $dataset]);
            }
        });

        return redirect(app(DivisionFormAssignmentsPage::class)->divisionUrl($data['division_id']))->with('data_entry_success', 'Назначения сохранены.');
    }

    public function store(Request $request, string $dataset, RegisterInput $input, MonthlyRegisterEntry $monthly): RedirectResponse
    {
        abort_unless(in_array($dataset, $request->user()->registerInputs(), true), 403);
        $params = ['dataset' => $dataset];
        if (in_array($dataset, ['cash_entry', 'kpi_entry'], true)) {
            $data = $request->validate(['year' => ['required', 'integer', 'between:1900,9998'], 'month' => ['required', 'integer', $dataset === 'cash_entry' ? 'between:0,12' : 'between:1,12'],
                'values' => ['required', 'array'], 'values.*' => ['nullable', 'string', 'max:64'], 'version' => ['required', 'string', 'size:64']]);
            $monthly->save($dataset, (int) $data['year'], (int) $data['month'], $data['version'], $data['values']);
            $params += ['year' => $data['year'], 'month' => $data['month']];
            $message = 'Данные месяца опубликованы.';
        } else {
            $mode = $request->validate(['mode' => ['required', Rule::in(['skip', 'replace'])]])['mode'];
            $fields = RegisterWorkbook::fields('equipment');
            $row = $request->validate(['row' => ['required', 'array'], 'row.*' => ['nullable', 'string', 'max:255']])['row'];
            $rows = [1 => array_values($fields), 2 => array_map(fn ($key) => $row[$key] ?? null, array_keys($fields))];
            $result = $input->import('equipment', $rows, $mode === 'replace', 'Ручной ввод');
            $message = "Добавлено: {$result['added']}. Заменено: {$result['replaced']}. Пропущено: {$result['skipped']}.";
        }

        return redirect(app(RegisterInputPage::class)->getUrl().'?'.http_build_query($params))->with('register_status', $message);
    }
}
