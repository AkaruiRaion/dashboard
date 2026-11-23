<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Division;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\Services\DataEntry\EnterpriseCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardSettingsController extends Controller
{
    public function grant(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['required', 'integer', 'exists:divisions,id'],
            'section' => ['sometimes', 'in:attendance,safety,ssz,quality'], 'attendance' => ['nullable', 'boolean'], 'safety' => ['nullable', 'boolean'], 'ssz' => ['nullable', 'boolean'], 'quality' => ['nullable', 'boolean']]);
        $key = ['division_id' => $data['division_id'], 'section' => $data['section'] ?? 'attendance'];
        DB::transaction(function () use ($key, $request): void {
            Division::query()->lockForUpdate()->findOrFail($key['division_id']);
            if ($request->boolean($key['section'])) {
                DB::table('dashboard_section_grants')->updateOrInsert($key);
            } else {
                DB::table('dashboard_section_grants')->where($key)->delete();
            }
        });

        return redirect()->to(app(DataEntryPage::class)->entryUrl(['division_id' => $data['division_id']]))->with('data_entry_success', 'Доступ к разделу сохранён.');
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
