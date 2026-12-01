<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DashboardAccessPage;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\Services\DataEntry\EnterpriseCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DashboardSettingsController extends Controller
{
    public function grant(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->isSuperUser(), 403);
        $request->validate(['mode' => ['sometimes', 'in:all']]);
        if ($request->input('mode') === 'all') {
            $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id']]
                + array_fill_keys(array_keys(MoonshineUser::DASHBOARD_SECTIONS), ['required', 'boolean']));
            DB::transaction(function () use ($data, $request): void {
                Division::query()->lockForUpdate()->findOrFail($data['division_id']);
                DB::table('dashboard_section_grants')->where('division_id', $data['division_id'])
                    ->whereIn('section', array_keys(MoonshineUser::DASHBOARD_SECTIONS))->delete();
                foreach (array_keys(MoonshineUser::DASHBOARD_SECTIONS) as $section) {
                    if ($request->boolean($section)) {
                        DB::table('dashboard_section_grants')->insert(['division_id' => $data['division_id'], 'section' => $section]);
                    }
                }
            });

            return redirect()->to(app(DashboardAccessPage::class)->divisionUrl((int) $data['division_id']))
                ->with('data_entry_success', 'Доступ подразделения сохранён.');
        }
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'],
            'section' => ['sometimes', Rule::in(array_keys(MoonshineUser::DASHBOARD_SECTIONS))]]
            + array_fill_keys(array_keys(MoonshineUser::DASHBOARD_SECTIONS), ['nullable', 'boolean']));
        $key = ['division_id' => $data['division_id'], 'section' => $data['section'] ?? 'attendance'];
        DB::transaction(function () use ($key, $request): void {
            Division::query()->lockForUpdate()->findOrFail($key['division_id']);
            if ($request->boolean($key['section'])) {
                DB::table('dashboard_section_grants')->updateOrInsert($key);
            } else {
                DB::table('dashboard_section_grants')->where($key)->delete();
            }
        });

        return redirect()->to(app(DashboardAccessPage::class)->divisionUrl((int) $data['division_id']))->with('data_entry_success', 'Доступ к разделу сохранён.');
    }

    public function calendar(Request $request, EnterpriseCalendar $calendar): RedirectResponse
    {
        abort_unless($request->user()?->isSuperUser(), 403);
        $dates = $request->input('working_dates');
        if (is_string($dates)) {
            $request->validate(['working_dates' => ['max:5000']]);
            $request->merge(['working_dates' => preg_split('/[\s,;]+/u', trim($dates), flags: PREG_SPLIT_NO_EMPTY)]);
        }
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:'.EnterpriseCalendar::MIN_YEAR.','.EnterpriseCalendar::MAX_YEAR],
            'working_dates' => ['required', 'array', 'list', 'max:366'],
            'working_dates.*' => ['required', 'string', 'size:10'],
        ], ['working_dates.required' => 'Отметьте хотя бы один рабочий день.']);
        $year = (int) $data['year'];
        $calendar->save($year, $data['working_dates']);

        return redirect()->to(app(EnterpriseCalendarPage::class)->yearUrl($year))
            ->with('calendar_success', "Календарь предприятия за $year год сохранён.");
    }
}
