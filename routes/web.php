<?php

use App\Http\Controllers\AttendanceArchiveController;
use App\Http\Controllers\CashFlowWorkbookController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardSettingsController;
use App\Http\Controllers\DataEntryController;
use App\Http\Controllers\EmergencyTaskController;
use App\Http\Controllers\EngineRegisterController;
use App\Http\Controllers\EngineRegisterImportController;
use App\Http\Controllers\FanScheduleController;
use App\Http\Controllers\FormJournalRecordController;
use App\Http\Controllers\ImportAutomationController;
use App\Http\Controllers\MeetingReportImportController;
use App\Http\Controllers\OpimController;
use App\Http\Controllers\QualityPositionController;
use App\Http\Controllers\RegisterImportController;
use App\Http\Controllers\SszImportController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\RegisterImportPage;
use App\Services\Dashboard\QualityMssqlSync;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;
use MoonShine\Laravel\Http\Middleware\Authenticate;

Route::middleware([Authenticate::class, 'cache.headers:private;no_store', Middleware::class])->group(function (): void {
    Route::get('/', [DashboardController::class, 'overview'])->name('dashboard.overview');
    Route::get('/dashboard/deviations', [DashboardController::class, 'deviations'])->name('dashboard.deviations');
    Route::get('/dashboard/deviations/{kind}/{id}', [DashboardController::class, 'deviationRecord'])
        ->whereIn('kind', MoonshineUser::ATTENTION_SOURCES)->name('dashboard.deviations.record');
    Route::get('/dashboard/changes', [DashboardController::class, 'changes'])->name('dashboard.changes');
    Route::get('/dashboard/attendance', [DashboardController::class, 'attendance'])->name('dashboard.attendance');
    Route::get('/dashboard/reports', [DashboardController::class, 'reports'])->name('dashboard.reports');
    Route::get('/dashboard/finance/cash-flow/workbook', [CashFlowWorkbookController::class, 'download'])->name('dashboard.cash-flow.workbook');
    Route::get('/dashboard/opim/{sheet}/workbook', [OpimController::class, 'download'])->whereNumber('sheet')->name('dashboard.opim.workbook');
    Route::get('/dashboard/map', [DashboardController::class, 'map'])->name('dashboard.map');
    Route::get('/dashboard/map/archive', [EngineRegisterController::class, 'archive'])->name('dashboard.map.archive');
    Route::get('/dashboard/map/{id}/history', [EngineRegisterController::class, 'history'])->whereNumber('id')->name('dashboard.map.history');
    Route::get('/dashboard/opim', [DashboardController::class, 'opim'])->name('dashboard.opim');
    Route::get('/dashboard/kpi', [DashboardController::class, 'serviceKpi'])->name('dashboard.kpi');
    Route::get('/dashboard/fans', [DashboardController::class, 'fans'])->name('dashboard.fans');
    Route::get('/dashboard/equipment', [DashboardController::class, 'equipment'])->name('dashboard.equipment');
    Route::get('/dashboard/finance', [DashboardController::class, 'cashFlow'])->name('dashboard.finance');
    Route::get('/dashboard/finance/cash-flow', [DashboardController::class, 'cashFlow'])->name('dashboard.cash-flow');
    Route::get('/dashboard/safety', [DashboardController::class, 'safety'])->name('dashboard.safety');
    Route::get('/dashboard/ssz', [DashboardController::class, 'ssz'])->name('dashboard.ssz');
    Route::get('/dashboard/ssz/records/{id}', [DashboardController::class, 'sszRecord'])->name('dashboard.ssz.record');
    Route::get('/dashboard/quality', [DashboardController::class, 'quality'])->name('dashboard.quality');
    Route::get('/dashboard/emergency', [DashboardController::class, 'emergency'])->name('dashboard.emergency');
    Route::get('/dashboard/emergency/records/{id}', [DashboardController::class, 'emergencyRecord'])->whereNumber('id')->name('dashboard.emergency.record');
    Route::get('/dashboard/quality/records/{id}', [DashboardController::class, 'qualityRecord'])->whereNumber('id')->name('dashboard.quality.record');
    Route::get('/dashboard/attendance/archive', AttendanceArchiveController::class)->name('dashboard.attendance.archive');
});

Route::moonshine(static function (Router $router): void {
    $router->middleware([Authenticate::class, EnsureAdminAccess::class])->group(function (Router $router): void {
        $router->post('import-automation/{source}/{action}', ImportAutomationController::class)
            ->whereIn('source', [...array_keys(config('import_sources.sources')), QualityMssqlSync::SOURCE])
            ->whereIn('action', ['settings', 'check', 'import', 'retry'])->name('import-automation');
        $router->get('register-import/{dataset}/template', [RegisterImportController::class, 'download'])
            ->whereIn('dataset', array_keys(RegisterImportPage::SOURCES))->name('register-import.template');
        $router->post('register-import/{dataset}', [RegisterImportController::class, 'store'])
            ->whereIn('dataset', array_keys(RegisterImportPage::SOURCES))->name('register-import.store');
        $router->get('register-import/runs/{run}', [RegisterImportController::class, 'status'])
            ->whereNumber('run')->name('register-import.status');
        $router->get('meeting-reports/template', [MeetingReportImportController::class, 'download'])->name('meeting-reports.template');
        $router->post('meeting-reports', [MeetingReportImportController::class, 'store'])->name('meeting-reports.store');
        $router->get('ssz-import/template', [SszImportController::class, 'download'])->name('ssz-import.template');
        $router->post('ssz-import', [SszImportController::class, 'store'])->name('ssz-import.store');
        $router->put('ssz-import/rows/{row}', [SszImportController::class, 'update'])->where('row', 'xlsx:[a-f0-9]{64}')->name('ssz-import.update');
        $router->put('quality-positions/{position}', [QualityPositionController::class, 'update'])->whereNumber('position')->name('quality-positions.update');
        $router->delete('quality-positions/{position}', [QualityPositionController::class, 'destroy'])->whereNumber('position')->name('quality-positions.destroy');
        $router->put('form-journal/{form}/{kind}/{record}', [FormJournalRecordController::class, 'update'])->name('form-journal.update');
        $router->delete('form-journal/{form}/{kind}/{record}', [FormJournalRecordController::class, 'destroy'])->name('form-journal.destroy');
        $router->post('engine-register', [EngineRegisterController::class, 'save'])->name('map.create');
        $router->put('engine-register/{id}', [EngineRegisterController::class, 'save'])->whereNumber('id')->name('map.update');
        $router->put('engine-register/assignment', [EngineRegisterController::class, 'assign'])->name('map.assign');
        $router->get('engine-register/template', [EngineRegisterImportController::class, 'download'])->name('map.template');
        $router->post('engine-register/import/preview', [EngineRegisterImportController::class, 'preview'])->name('map.import.preview');
        $router->post('engine-register/import/publish', [EngineRegisterImportController::class, 'publish'])->name('map.import.publish');
        $router->post('fans/rows', [FanScheduleController::class, 'save'])->name('fans.save');
        $router->match(['PUT', 'DELETE'], 'fans/baseline', [FanScheduleController::class, 'baseline'])->name('fans.baseline');
        $router->put('fans/assignment', [FanScheduleController::class, 'assign'])->name('fans.assign');
    });
    $router->post('emergency-tasks', [EmergencyTaskController::class, 'store'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('emergency.store');
    $router->put('emergency-tasks/{id}/division', [EmergencyTaskController::class, 'map'])->whereNumber('id')->middleware([Authenticate::class, EnsureAdminAccess::class])->name('emergency.map');
    $router->put('dashboard/grants', [DashboardSettingsController::class, 'grant'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('dashboard.grants');
    $router->post('dashboard/calendar', [DashboardSettingsController::class, 'calendar'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('dashboard.calendar');
    $router->put('data-entry/assignments', [DataEntryController::class, 'assignments'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('data-entry.assignments');
    $router->post('data-entry/{assignment}', [DataEntryController::class, 'store'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('data-entry.save');
    $router->delete('data-entry/reports/{report}', [DataEntryController::class, 'destroy'])->whereNumber('report')->middleware([Authenticate::class, EnsureAdminAccess::class])->name('data-entry.destroy');
}, withAuthenticate: true);
