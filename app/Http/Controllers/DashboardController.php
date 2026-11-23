<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DataEntryAssignment;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\Services\Dashboard\QualityQuery;
use App\Services\Dashboard\SafetyQuery;
use App\Services\Dashboard\SszQuery;
use App\Services\DataEntry\DataEntryService;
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
    public function overview(Request $request, ReportingCalendar $calendar, PublishedAttendance $attendance, SafetyQuery $safety, SszQuery $ssz, QualityQuery $quality): Response
    {
        $user = $request->user();

        $allowed = $user->canViewAttendance();
        $safetyAllowed = $user->canViewSection('safety');
        $token = $this->refreshToken($user, $allowed, $safetyAllowed);
        $date = $allowed ? $calendar->latestReportingDate() : null;
        $sszAllowed = $user->canViewSection('ssz');
        $qualityAllowed = $user->canViewSection('quality');
        $workingDate = $safetyAllowed || $sszAllowed || $qualityAllowed ? $calendar->latestWorkingDate() : null;
        $summary = $allowed ? $attendance->period($date, $date) : null;

        return Inertia::render('Overview', [
            'refreshToken' => $token, 'reportDate' => $date, 'totals' => $summary['totals'] ?? null,
            'reportStatuses' => $summary['reportStatuses'] ?? [], 'expected' => $summary['expected'] ?? 0,
            'represented' => isset($summary['rows']) ? $summary['rows']->count() : 0,
            ...$this->navigation($user),
            'safetyDate' => $safetyAllowed ? $workingDate : null, 'safety' => $safetyAllowed ? $safety->period($workingDate, $workingDate, withJournal: false) : null,
            'sszDate' => $sszAllowed ? $workingDate : null, 'ssz' => $sszAllowed ? $ssz->overview($workingDate, now(ReportingCalendar::ZONE)->toDateString()) : null,
            'qualityDate' => $qualityAllowed ? $workingDate : null, 'qualityCount' => $qualityAllowed ? $quality->count($workingDate, $workingDate) : null,
        ]);
    }

    public function attendance(Request $request, ReportingCalendar $calendar, PublishedAttendance $attendance): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewAttendance()) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }

        $filters = $this->filters($request, $calendar);

        return Inertia::render('Attendance', [
            ...$this->navigation($user), ...$filters,
            'refreshToken' => $this->refreshToken($user, true, $user->canViewSection('safety')),
            ...$attendance->period($filters['from'], $filters['to'], isset($filters['division']) ? (int) $filters['division'] : null),
            'archiveUrl' => route('dashboard.attendance.archive'),
            'archiveCount' => DB::table('selector_facts')->where('topic', 'Явочная численность')->count(),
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

    public function ssz(Request $request, ReportingCalendar $calendar, SszQuery $ssz, QualityQuery $quality): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user->canViewSection('ssz')) {
            Inertia::clearHistory();

            return redirect()->route('dashboard.overview');
        }
        $metadata = $ssz->metadata();
        $selection = $request->validate([
            'unit' => ['nullable', 'string', Rule::in(array_keys($metadata['units']))],
            'category' => ['nullable', 'string', Rule::in($metadata['categories'])],
        ]);
        $filters = $this->filters($request, $calendar, includeHistory: true);
        $unit = $selection['unit'] ?? null;
        $category = $selection['category'] ?? null;

        return Inertia::render('Ssz', [
            ...$this->navigation($user), ...$filters,
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
            'unit' => $unit, 'category' => $category, 'unitNames' => (object) $metadata['units'], 'categories' => $metadata['categories'],
            'ssz' => $ssz->period($filters['from'], $filters['to'], $unit, $category),
            'qualityCount' => $user->canViewSection('quality') ? $quality->count($filters['from'], $filters['to'], $unit) : null,
            'fans' => $unit === null || $unit === 'Цех 18' ? $metadata['fans'] : null,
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
        $selection = $request->validate(['unit' => ['nullable', 'string', 'max:255'], 'search' => ['nullable', 'string', 'max:255']]);
        $unit = $selection['unit'] ?? null;
        $search = $selection['search'] ?? null;
        $units = $quality->unitLabels()->values()->unique()->values();
        if ($unit !== null && ! $units->containsStrict($unit)) {
            $units->push($unit);
        }

        return Inertia::render('Quality', [
            ...$this->navigation($user), ...$filters,
            'refreshToken' => $this->refreshToken($user, $user->canViewAttendance(), $user->canViewSection('safety')),
            'units' => $units, 'unit' => $unit, 'search' => $search,
            'quality' => $quality->period($filters['from'], $filters['to'], $unit, $search),
            'recordUrl' => route('dashboard.quality.record', ['id' => '__id__']),
        ]);
    }

    public function qualityRecord(Request $request, int $id, QualityQuery $quality): JsonResponse
    {
        abort_unless($request->user()->canViewSection('quality'), 403);

        return response()->json($quality->record($id));
    }

    private function filters(Request $request, ReportingCalendar $calendar, bool $includeHistory = false): array
    {
        $filters = $request->validate([
            'period' => ['nullable', 'in:today,week,month,quarter,year,custom'],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'division' => ['nullable', 'integer', 'exists:divisions,id'],
        ]);
        $period = $filters['period'] ?? (isset($filters['from']) ? 'custom' : 'today');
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

    public function changes(Request $request): JsonResponse
    {
        $user = $request->user();
        $allowed = $user->canViewAttendance();

        $safetyAllowed = $user->canViewSection('safety');

        return response()->json(['attendance' => $allowed, 'safety' => $safetyAllowed, 'ssz' => $user->canViewSection('ssz'),
            'quality' => $user->canViewSection('quality'), 'token' => $this->refreshToken($user, $allowed, $safetyAllowed)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function refreshToken(MoonshineUser $user, bool $allowed, bool $safetyAllowed): string
    {
        $sszAllowed = $user->canViewSection('ssz');
        $qualityAllowed = $user->canViewSection('quality');
        $state = [$allowed, $safetyAllowed, $sszAllowed, $qualityAllowed, $user->division_id, $user->isSuperUser(),
            app(DataEntryService::class)->scopeAssignments($user)->exists()];
        if ($allowed) {
            $state[] = DB::table('published_report_forms as published')->join('form_versions as form', 'form.id', '=', 'published.form_version_id')
                ->where('form.form_key', 'attendance_daily')->count();
            $state[] = DB::table('daily_reports')->where('attendance_required', true)->whereNotNull('closed_at')->count();
            $state[] = DataEntryAssignment::query()->where('form_key', 'attendance_daily')->where('is_active', true)->orderBy('id')->pluck('id');
        }
        if ($safetyAllowed) {
            $state[] = DB::table('published_report_forms as p')->join('form_versions as f', 'f.id', '=', 'p.form_version_id')
                ->where('f.form_key', 'safety_events')->max('p.daily_report_version_id');
        }
        if ($sszAllowed) {
            $state[] = DB::table('ssz_rows')->count();
            $state[] = DB::table('published_report_forms as p')->join('form_versions as f', 'f.id', '=', 'p.form_version_id')
                ->whereIn('f.form_key', ['ssz_plan', 'ssz_fact'])->max('p.daily_report_version_id');
        }
        if ($qualityAllowed) {
            $state[] = DB::table('quality_act_records')->max('id');
            $state[] = DB::table('published_report_forms as p')->join('form_versions as f', 'f.id', '=', 'p.form_version_id')
                ->where('f.form_key', 'quality_act_link')->max('p.daily_report_version_id');
        }
        if ($allowed || $safetyAllowed || $sszAllowed || $qualityAllowed) {
            $state[] = DB::table('enterprise_calendar_days')->count();
            $state[] = now(ReportingCalendar::ZONE)->toDateString();
            $state[] = Division::query()->orderBy('id')->pluck('name', 'id');
        }

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    /** @return array{qualityUrl:?string,sszUrl:?string,safetyUrl:?string,attendanceUrl:?string,checkUrl:string,overviewUrl:string,entryUrl:?string,logoutUrl:string} */
    private function navigation(MoonshineUser $user): array
    {
        $canEnter = $user->isSuperUser() || app(DataEntryService::class)->scopeAssignments($user)->exists();

        return ['attendanceUrl' => $user->canViewAttendance() ? route('dashboard.attendance') : null,
            'safetyUrl' => $user->canViewSection('safety') ? route('dashboard.safety') : null,
            'sszUrl' => $user->canViewSection('ssz') ? route('dashboard.ssz') : null,
            'qualityUrl' => $user->canViewSection('quality') ? route('dashboard.quality') : null,
            'checkUrl' => route('dashboard.changes'), 'overviewUrl' => route('dashboard.overview'), 'entryUrl' => $canEnter ? app(DataEntryPage::class)->entryUrl() : null,
            'logoutUrl' => route('moonshine.logout')];
    }
}
