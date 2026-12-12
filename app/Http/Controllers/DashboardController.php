<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DataEntryAssignment;
use App\Models\Division;
use App\Models\EmergencyTask;
use App\Models\EquipmentDivision;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\Services\Dashboard\AttendanceHistoryQuery;
use App\Services\Dashboard\AttentionQuery;
use App\Services\Dashboard\CashFlowQuery;
use App\Services\Dashboard\EmergencyQuery;
use App\Services\Dashboard\EquipmentQuery;
use App\Services\Dashboard\FanScheduleQuery;
use App\Services\Dashboard\MeetingReportPublications;
use App\Services\Dashboard\MeetingReportsQuery;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\QualityQuery;
use App\Services\Dashboard\SafetyQuery;
use App\Services\Dashboard\ServiceKpiQuery;
use App\Services\Dashboard\SszQuery;
use App\Services\DataEntry\DataEntryService;
use App\Services\DataEntry\FormJournalHistory;
use App\Services\DataEntry\PublishedAttendance;
use App\Services\DataEntry\ReportingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function overview(Request $request, ReportingCalendar $calendar, PublishedAttendance $attendance, SafetyQuery $safety, SszQuery $ssz, QualityQuery $quality, EmergencyQuery $emergency, EquipmentQuery $equipment, AttentionQuery $attention, MeetingReportPublications $publications): Response
    {
        $user = $request->user();
        $filters = $this->filters($request, $calendar, includeHistory: true);
        if ($filters['to'] > $filters['today']) {
            throw ValidationException::withMessages(['to' => 'Конец периода не может быть позже текущей даты.']);
        }
        unset($filters['division'], $filters['divisions']);
        $allowed = $user->canViewAttendance();
        $sources = $attention->sources($user, $filters['to']);
        $safetyAllowed = $user->canViewSection('safety');
        $token = $this->refreshToken($user, $allowed, $safetyAllowed);
        $date = $allowed ? ($filters['period'] === 'today' ? $calendar->latestReportingDate() : $filters['to']) : null;
        $sszAllowed = $user->canViewSection('ssz');
        $qualityAllowed = $user->canViewSection('quality');
        $emergencyAllowed = $user->canViewSection('emergency');
        $summary = $allowed ? $attendance->period($filters['period'] === 'today' ? $date : $filters['from'], $date) : null;
        $attendancePeriod = $request->only(['period', 'from', 'to']);
        if ($attendancePeriod === [] && isset($summary['totals'])) {
            $attendancePeriod = ['period' => $filters['period']];
        }
        $safetyDate = $safetyAllowed ? $calendar->latestWorkingDate() : null;
        $safetySummary = $safetyAllowed ? $safety->overview($filters['from'], $filters['to'], $safetyDate) : null;
        $qualitySummary = $qualityAllowed ? $quality->overview($filters['from'], $filters['to']) : null;
        $meetingDate = $filters['period'] === 'today' ? $filters['today'] : $filters['to'];

        $sszPeriod = $sszAllowed ? $ssz->period($filters['from'], $filters['to']) : null;
        if ($safetyAllowed) {
            $safetySummary['events'] = [];
        }

        return Inertia::render('Overview', [
            'attention' => $sources ? [
                'rows' => $attention->rows($filters['from'], $filters['to'], preview: true, sszRecords: $sszPeriod['records']),
                'sources' => $sources,
                'journalUrl' => route('dashboard.deviations', $request->only(['period', 'from', 'to']))] : null,
            ...$filters,
            'refreshToken' => $token, 'reportDate' => $date, 'totals' => $summary['totals'] ?? null,
            'reportStatuses' => $summary['reportStatuses'] ?? [], 'expected' => $summary['expected'] ?? 0,
            'represented' => isset($summary['rows']) ? $summary['rows']->count() : 0,
            'attendanceDetailUrl' => $allowed ? route('dashboard.attendance', $attendancePeriod) : null,
            'reportsOverview' => $user->canViewReports() ? [
                ...$publications->coverageSummary($meetingDate),
                'date' => $meetingDate, 'url' => route('dashboard.reports', ['date' => $meetingDate]),
            ] : null,
            ...$this->navigation($user),
            'equipment' => $user->canViewSection('equipment') ? $equipment->period(overview: true) : null,
            'opim' => $user->canViewSection('opim') ? app(OpimRegister::class)->overview() : null,
            'kpi' => $user->canViewSection('kpi') ? app(ServiceKpiQuery::class)->report(overview: true) : null,
            'fanMonth' => $user->canViewSection('fans') ? app(FanScheduleQuery::class)->months(latestOnly: true)->first() : null,
            'cashFlow' => $user->canViewSection('cash_flow') ? app(CashFlowQuery::class)->statement() : null,
            'safetyDate' => $safetyDate, 'safety' => $safetySummary,
            'sszWorkshopUrl' => $sszAllowed ? route('dashboard.ssz.workshop') : null,
            'sszDate' => $sszAllowed ? $filters['to'] : null, 'ssz' => $sszAllowed ? $ssz->overview($filters['from'], $filters['to'], $filters['today'], $sszPeriod['totals']) : null,
            'qualityDate' => $qualityAllowed ? $filters['to'] : null, 'qualityCount' => $qualitySummary['count'] ?? null,
            'qualityDays' => $qualitySummary['days'] ?? [],
            'emergencyDate' => $emergencyAllowed ? $filters['to'] : null,
            'emergency' => $emergencyAllowed ? $emergency->period($filters['from'], $filters['to']) : null,
        ]);
    }

    public function deviations(Request $request, ReportingCalendar $calendar, AttentionQuery $attention): Response|RedirectResponse
    {
        $user = $request->user();
        $filters = $this->filters($request, $calendar, includeHistory: true);
        $sources = $attention->sources($user, $filters['to']);
        if (! $sources) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        if ($filters['to'] > $filters['today']) {
            throw ValidationException::withMessages(['to' => 'Конец периода не может быть позже текущей даты.']);
        }
        unset($filters['division'], $filters['divisions']);

        return Inertia::render('Deviations', [
            ...$this->navigation($user), ...$filters, 'sources' => $sources,
            'rows' => $attention->rows($filters['from'], $filters['to']),
            'journalUrl' => route('dashboard.deviations'),
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
        ]);
    }

    public function deviationRecord(Request $request, string $kind, string $id, EmergencyQuery $emergency, QualityQuery $quality, SszQuery $ssz): JsonResponse
    {
        abort_unless($request->user()->canViewAttention(), 403);
        abort_unless($kind === 'ssz' || ctype_digit($id), 404);

        return match ($kind) {
            'emergency' => $this->emergencyRecord($request, (int) $id, $emergency),
            'quality' => $this->qualityRecord($request, (int) $id, $quality),
            'ssz' => $this->sszRecord($request, $id, $ssz),
        };
    }

    public function attendance(Request $request, ReportingCalendar $calendar, PublishedAttendance $attendance): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewAttendance()) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }

        $filters = $this->filters($request, $calendar, includeHistory: true, defaultPeriod: 'year');

        return Inertia::render('Attendance', [
            ...$this->navigation($user), ...$filters,
            'refreshToken' => $this->refreshToken($user, true, $user->canViewSection('safety')),
            ...$attendance->period($filters['from'], $filters['to'], isset($filters['division']) ? (int) $filters['division'] : null),
            'archiveDivision' => isset($filters['division']) ? Division::dashboardName(Division::query()->findOrFail($filters['division'])->name) : null,
        ]);
    }

    public function reports(Request $request, MeetingReportsQuery $reports, AttendanceHistoryQuery $history, MeetingReportPublications $publications): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewReports()) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }

        $today = now(ReportingCalendar::ZONE)->toDateString();
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.$today],
            'division' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
        ]);
        $date = $filters['date'] ?? $today;

        return Inertia::render('Reports', [
            ...$this->navigation($user),
            ...$reports->forDate($date, $filters['division'] ?? null, $filters['role'] ?? null),
            'archiveMeetings' => $history->meetingsThrough($today),
            'publishedMeetingDates' => $publications->datesThrough($today),
            'meetingDate' => $date,
            'today' => $today,
            'filters' => ['division' => $filters['division'] ?? '', 'role' => $filters['role'] ?? ''],
            'refreshToken' => $this->refreshToken($user, true, $user->canViewSection('safety')),
        ]);
    }

    public function safety(Request $request, ReportingCalendar $calendar, SafetyQuery $safety): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('safety')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $filters = $this->filters($request, $calendar, includeHistory: true);

        return Inertia::render('Safety', [
            ...$this->navigation($user), ...$filters,
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), true),
            'safety' => $safety->period($filters['from'], $filters['to'], isset($filters['division']) ? (int) $filters['division'] : null),
        ]);
    }

    public function ssz(Request $request, ReportingCalendar $calendar, SszQuery $ssz): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('ssz')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $metadata = $ssz->metadata();
        if ($request->routeIs('dashboard.ssz.workshop')) {
            return Inertia::render('SszWorkshop', [
                ...$this->navigation($user), 'fans' => $metadata['fans'],
                'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
            ]);
        }
        $selection = $request->validate([
            'unit' => ['nullable', 'string', Rule::in(array_keys($metadata['units']))],
            'category' => ['nullable', 'string', Rule::in($metadata['categories'])],
        ]);
        $filters = $this->filters($request, $calendar, includeHistory: true, defaultPeriod: 'year');
        $unit = $selection['unit'] ?? null;
        $category = $selection['category'] ?? null;

        return Inertia::render('Ssz', [
            ...$this->navigation($user), ...$filters,
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
            'unit' => $unit, 'category' => $category, 'unitNames' => (object) $metadata['units'], 'categories' => $metadata['categories'],
            'source' => $metadata['source'] ?? null,
            'ssz' => $ssz->period($filters['from'], $filters['to'], $unit, $category),

            'recordUrl' => route('dashboard.ssz.record', ['id' => '__id__']),
        ]);
    }

    public function sszRecord(Request $request, string $id, SszQuery $ssz): JsonResponse
    {
        abort_unless($request->user()->canViewSection('ssz'), 403);

        return response()->json($ssz->record($id));
    }

    public function quality(Request $request, ReportingCalendar $calendar, QualityQuery $quality): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('quality')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }

        $filters = $this->filters($request, $calendar, includeHistory: true);
        $selection = $request->validate([
            'unit' => ['nullable', 'string', 'max:255'], 'search' => ['nullable', 'string', 'max:255'],
            'excludedCause' => ['nullable', 'string', 'max:5000'],
        ]);
        $unit = $selection['unit'] ?? null;
        $search = $selection['search'] ?? null;
        $excludedCause = $selection['excludedCause'] ?? null;
        $units = $quality->unitLabels()->values()->unique()->values();
        if ($unit !== null && ! $units->containsStrict($unit)) {
            $units->push($unit);
        }

        return Inertia::render('Quality', [
            ...$this->navigation($user), ...$filters,
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
            'units' => $units, 'unit' => $unit, 'search' => $search,
            'causes' => $quality->causes(), 'excludedCause' => $excludedCause,
            'quality' => $quality->period($filters['from'], $filters['to'], $unit, $search, $excludedCause),
            'recordUrl' => route('dashboard.quality.record', ['id' => '__id__']),
        ]);
    }

    public function qualityRecord(Request $request, int $id, QualityQuery $quality): JsonResponse
    {
        abort_unless($request->user()->canViewSection('quality'), 403);

        return response()->json($quality->record($id));
    }

    public function emergency(Request $request, ReportingCalendar $calendar, EmergencyQuery $emergency): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('emergency')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $filters = $this->filters($request, $calendar, includeHistory: true);
        $selection = $request->validate([
            'recipient' => ['nullable', 'string', 'max:255'], 'state' => ['nullable', Rule::in(EmergencyTask::STATES)],
            'search' => ['nullable', 'string', 'max:255'], 'day' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $recipient = $selection['recipient'] ?? null;
        $state = $selection['state'] ?? null;
        $search = $selection['search'] ?? null;
        $day = $selection['day'] ?? null;
        if ($day !== null && ($day < $filters['from'] || $day > $filters['to'])) {
            throw ValidationException::withMessages(['day' => 'Выберите дату внутри периода выдачи.']);
        }

        return Inertia::render('Emergency', [
            ...$this->navigation($user), ...$filters, ...compact('recipient', 'state', 'search', 'day'),
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
            'emergency' => $emergency->period($filters['from'], $filters['to'], $recipient, $state, $search, $day),
            'recipients' => $emergency->recipients(), 'states' => EmergencyTask::STATES,
            'recordUrl' => route('dashboard.emergency.record', ['id' => '__id__']),
            'registerUrl' => $user->canRegisterEmergencyTasks() ? app(DataEntryPage::class)->getUrl().'#emergency-entry' : null,
        ]);
    }

    public function emergencyRecord(Request $request, int $id, EmergencyQuery $emergency): JsonResponse
    {
        abort_unless($request->user()->canViewSection('emergency'), 403);
        $through = $request->validate(['through' => ['nullable', 'date_format:Y-m-d']])['through'] ?? null;
        $record = $emergency->record($id, $through);
        $assignment = app(DataEntryService::class)->scopeAssignments($request->user())
            ->where('form_key', 'emergency_updates')
            ->where('division_id', EmergencyTask::query()->whereKey($id)->value('division_id'))->first();

        return response()->json([...$record, 'updateUrl' => $assignment ? app(DataEntryPage::class)->entryUrl([
            'division_id' => $assignment->division_id, 'form' => $assignment->id,
        ]) : null]);
    }

    private function filters(Request $request, ReportingCalendar $calendar, bool $includeHistory = false, string $defaultPeriod = 'today'): array
    {
        $filters = $request->validate([
            'period' => ['nullable', 'in:today,week,month,quarter,year,custom'],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'division' => ['nullable', 'integer', 'exists:divisions,id'],
        ]);
        $period = $filters['period'] ?? (isset($filters['from']) ? 'custom' : $defaultPeriod);
        $today = CarbonImmutable::now(ReportingCalendar::ZONE)->startOfDay();
        $from = match ($period) {
            'week' => $today->subDays(6)->toDateString(),
            'month' => $today->startOfMonth()->toDateString(),
            'quarter' => $today->startOfQuarter()->toDateString(),
            'year' => $today->startOfYear()->toDateString(),
            'custom' => $filters['from'] ?? throw ValidationException::withMessages(['from' => 'Укажите начало и конец периода.']),
            default => $includeHistory ? $calendar->latestWorkingDate() : $calendar->latestReportingDate(),
        };
        $to = match ($period) {
            'today' => $from, 'custom' => $filters['to'], default => $today->toDateString(),
        };
        if ($from && CarbonImmutable::parse($to)->gte(CarbonImmutable::parse($from)->addYearWithOverflow())) {
            throw ValidationException::withMessages(['to' => 'Выберите период до одного календарного года.']);
        }

        return [
            'period' => $period, 'today' => $today->toDateString(),
            'from' => $from, 'to' => $to, 'division' => $filters['division'] ?? null,
            'divisions' => Division::query()->orderBy('name')->get(['id', 'name']),
        ];
    }

    public function fans(Request $request, FanScheduleQuery $schedule): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('fans')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $filters = $request->validate(['month' => ['sometimes', 'date_format:Y-m', 'exists:fan_schedule_months,month']]);

        return Inertia::render('Fans', [
            ...$this->navigation($user), 'months' => $schedule->months(), 'month' => $filters['month'] ?? null,
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
        ]);
    }

    public function equipment(Request $request, EquipmentQuery $equipment): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('equipment')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $filter = $request->validate(['year' => ['sometimes', 'integer', 'between:1000,9999']]);

        return Inertia::render('Equipment', [
            ...$this->navigation($user),
            'equipment' => $equipment->period(isset($filter['year']) ? (int) $filter['year'] : null),
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
        ]);
    }

    public function cashFlow(Request $request, CashFlowQuery $query): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('cash_flow')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $details = $request->routeIs('dashboard.cash-flow');
        $filter = $request->validate(['year' => ['sometimes', 'integer', 'exists:cash_flow_statements,year'], 'month' => ['sometimes', 'integer', 'between:0,12'],
            'view' => ['sometimes', 'in:overview,banks,detail'], 'flow' => ['sometimes', 'in:inflow,outflow'], 'path' => ['sometimes', 'string', 'max:120']]);
        $statement = $query->statement($details, isset($filter['year']) ? (int) $filter['year'] : null);

        return Inertia::render($details ? 'CashFlow' : 'Finance', [
            ...$this->navigation($user), 'cashFlow' => $statement,
            'downloadUrl' => $details && $statement['year'] ? route('dashboard.cash-flow.workbook', ['year' => $statement['year']]) : null,
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
        ]);
    }

    public function map(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('map')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }

        return DB::transaction(fn (): Response => Inertia::render('Map', [
            ...$this->navigation($user),
            'engines' => DB::table('engine_register')->where('active', true)->orderBy('id')->get(),
            'engineHistoryUrl' => route('dashboard.map.history', ['id' => 0]),
            'engineArchiveUrl' => route('dashboard.map.archive'),
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
        ]));
    }

    public function opim(Request $request, OpimRegister $register): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('opim')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }

        $sheets = $register->sheets();
        $years = $sheets->pluck('reportYear')->unique()->sortDesc()->values();
        $year = $request->integer('year');
        $selected = $years->containsStrict($year) ? $year : $years->first();

        return Inertia::render('Opim', [
            'reportYears' => $years, 'reportYear' => $selected,
            ...$this->navigation($user), 'sheets' => $sheets->where('reportYear', $selected)->values()->map(fn (array $sheet): array => [
                ...$sheet, 'rows' => array_map(static fn (array $row): array => array_diff_key($row, ['specSuffix' => true]) + ['reportYear' => $sheet['reportYear']], $sheet['rows']),
                'workbookUrl' => route('dashboard.opim.workbook', $sheet['id']),
            ]),
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
        ]);
    }

    public function serviceKpi(Request $request, ServiceKpiQuery $query): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('kpi')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $filters = $request->validate([
            'year' => ['sometimes', 'integer', 'exists:service_kpi_registers,year'],
            'month' => ['sometimes', 'integer', 'between:1,12'],
            'service' => ['sometimes', 'string', 'max:20'],
        ]);
        $month = isset($filters['month']) ? (int) $filters['month'] : null;
        $service = $filters['service'] ?? null;

        return Inertia::render('ServiceKpi', [
            ...$this->navigation($user), 'month' => $month, 'service' => $service,
            'kpi' => $query->report(isset($filters['year']) ? (int) $filters['year'] : null, $month, $service),
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
        ]);
    }

    public function changes(Request $request): JsonResponse
    {
        $user = $request->user();
        $allowed = $user->canViewAttendance();

        $safetyAllowed = $user->canViewSection('safety');

        return response()->json(['map' => $user->canViewSection('map'), 'opim' => $user->canViewSection('opim'), 'attendance' => $allowed, 'safety' => $safetyAllowed, 'ssz' => $user->canViewSection('ssz'), 'equipment' => $user->canViewSection('equipment'),
            'quality' => $user->canViewSection('quality'), 'cash_flow' => $user->canViewSection('cash_flow'), 'kpi' => $user->canViewSection('kpi'), 'fans' => $user->canViewSection('fans'), 'emergency' => $user->canViewSection('emergency'),
            'reports' => $user->canViewReports(), 'attention' => $user->canViewAttention(), 'token' => $this->refreshToken($user, $allowed, $safetyAllowed)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function refreshToken(MoonshineUser $user, bool $allowed, bool $safetyAllowed): string
    {
        $sszAllowed = $user->canViewSection('ssz');
        $qualityAllowed = $user->canViewSection('quality');
        $emergencyAllowed = $user->canViewSection('emergency');
        $reportsAllowed = $user->canViewReports();
        $state = [$allowed, $safetyAllowed, $sszAllowed, $qualityAllowed, $emergencyAllowed, $reportsAllowed, $user->canViewAttention(), $user->division_id, $user->moonshine_user_role_id,
            app(DataEntryService::class)->scopeAssignments($user)->exists()];
        if ($reportsAllowed) {
            $state[] = DB::table('meeting_report_revisions')->selectRaw('MAX(id) as latest, COUNT(*) as total')->first();
        }
        if ($allowed) {
            $state[] = app(FormJournalHistory::class)->latest('attendance_daily');
            $state[] = $this->publicationState(['attendance_daily']);
            $state[] = DB::table('daily_reports')->where('attendance_required', true)->whereNotNull('closed_at')->count();
            $state[] = DataEntryAssignment::query()->where('form_key', 'attendance_daily')->where('is_active', true)->orderBy('id')->pluck('id');
        }
        if ($safetyAllowed) {
            $state[] = $this->publicationState(['safety_events']);
            $state[] = app(FormJournalHistory::class)->latest('safety_events');
        }
        if ($sszAllowed) {
            $state[] = DB::table('ssz_rows')->count();
            $state[] = $this->publicationState(['ssz_plan', 'ssz_fact']);
        }
        $state[] = $user->canViewSection('opim') ? ['opim', DB::table('opim_registers')->orderBy('id')->pluck('revision', 'id')] : null;
        $state[] = $user->canViewSection('map') ? ['map', DB::table('register_input_revisions')->where('dataset', 'map')->value('revision')] : null;
        $equipmentAllowed = $user->canViewSection('equipment');
        $state[] = $equipmentAllowed ? ['equipment', EquipmentDivision::query()->orderBy('number')->pluck('short_name', 'number')] : null;
        $visibleRegisters = array_keys(array_filter(['equipment' => $equipmentAllowed, 'emergency' => $emergencyAllowed, 'ssz' => $sszAllowed]));
        if ($visibleRegisters) {
            $state[] = DB::table('register_input_revisions')->whereIn('dataset', $visibleRegisters)->orderBy('dataset')->pluck('revision', 'dataset');
        }
        $state[] = $user->canViewSection('kpi') ? ['kpi', DB::table('service_kpi_registers')->orderBy('year')->pluck('revision', 'year')] : null;
        $state[] = $user->canViewSection('fans') ? ['fans', $this->publicationState(['fan_daily_fact']), DB::table('fan_schedule_months')->orderBy('month')->pluck('revision', 'month'), app(FormJournalHistory::class)->latest('fan_daily_fact')] : null;
        $state[] = $user->canViewSection('cash_flow') ? ['cash_flow', DB::table('cash_flow_statements')->orderBy('year')->pluck('revision', 'year')] : null;
        if ($qualityAllowed) {
            $state[] = DB::table('quality_act_records')->max('id');
            $state[] = DB::table('quality_position_revisions')->selectRaw('MAX(id) as latest, COUNT(*) as total')->first();
            $state[] = $this->publicationState(['quality_act_link']);
        }
        if ($emergencyAllowed) {
            $state[] = app(FormJournalHistory::class)->latest('emergency_updates');
            $state[] = DB::table('emergency_tasks')->orderBy('id')->pluck('division_id', 'id');
            $state[] = $user->canRegisterEmergencyTasks();
            $state[] = DB::table('data_entry_revisions as v')->join('data_entry_reports as r', 'r.id', '=', 'v.report_id')
                ->join('data_entry_assignments as a', 'a.id', '=', 'r.assignment_id')
                ->where('a.form_key', 'emergency_updates')->where('v.status', 'completed')->max('v.id');
            $state[] = $this->publicationState(['emergency_updates']);
        }
        if ($allowed || $safetyAllowed || $sszAllowed || $qualityAllowed || $emergencyAllowed) {
            $state[] = DB::table('enterprise_calendar_days')->count();
            $state[] = now(ReportingCalendar::ZONE)->toDateString();
            $state[] = Division::query()->orderBy('id')->pluck('name', 'id');
        }

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $keys */
    private function publicationState(array $keys): object
    {
        return DB::table('published_report_forms as p')->join('form_versions as f', 'f.id', '=', 'p.form_version_id')
            ->whereIn('f.form_key', $keys)->selectRaw('MAX(p.daily_report_version_id) as latest, COUNT(*) as total')->first();
    }

    /** @return array{equipmentUrl:?string,emergencyUrl:?string,qualityUrl:?string,sszUrl:?string,reportsUrl:?string,safetyUrl:?string,attendanceUrl:?string,checkUrl:string,overviewUrl:string,entryUrl:?string,logoutUrl:string} */
    private function navigation(MoonshineUser $user): array
    {
        $canEnter = $user->canAccessAdmin();

        return ['opimUrl' => $user->canViewSection('opim') ? route('dashboard.opim') : null, 'attendanceUrl' => $user->canViewAttendance() ? route('dashboard.attendance') : null,
            'safetyUrl' => $user->canViewSection('safety') ? route('dashboard.safety') : null,
            'sszUrl' => $user->canViewSection('ssz') ? route('dashboard.ssz') : null,
            'reportsUrl' => $user->canViewReports() ? route('dashboard.reports') : null,
            'qualityUrl' => $user->canViewSection('quality') ? route('dashboard.quality') : null,
            'fansUrl' => $user->canViewSection('fans') ? route('dashboard.fans') : null,
            'equipmentUrl' => $user->canViewSection('equipment') ? route('dashboard.equipment') : null,
            'mapUrl' => $user->canViewSection('map') ? route('dashboard.map') : null,
            'kpiUrl' => $user->canViewSection('kpi') ? route('dashboard.kpi') : null,
            'financeUrl' => $user->canViewSection('cash_flow') ? route('dashboard.finance') : null,
            'cashFlowUrl' => $user->canViewSection('cash_flow') ? route('dashboard.cash-flow') : null,
            'emergencyUrl' => $user->canViewSection('emergency') ? route('dashboard.emergency') : null,
            'checkUrl' => route('dashboard.changes'), 'overviewUrl' => route('dashboard.overview'), 'entryUrl' => $canEnter ? app(DataEntryPage::class)->entryUrl() : null,
            'logoutUrl' => route('moonshine.logout')];
    }
}
