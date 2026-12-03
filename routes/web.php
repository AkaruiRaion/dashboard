<?php

use App\Http\Controllers\AttendanceArchiveController;
use App\Http\Controllers\CashFlowImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardSettingsController;
use App\Http\Controllers\DataEntryController;
use App\Http\Controllers\EmergencyTaskController;
use App\Http\Controllers\EngineRegisterController;
use App\Http\Controllers\FanScheduleController;
use App\Http\Controllers\OpimController;
use App\Http\Controllers\RegisterInputController;
use App\Http\Controllers\ServiceKpiImportController;
use App\Http\Middleware\EnsureAdminAccess;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;
use MoonShine\Laravel\Http\Middleware\Authenticate;

Route::middleware([Authenticate::class, 'cache.headers:private;no_store', Middleware::class])->group(function (): void {
    Route::get('/', [DashboardController::class, 'overview'])->name('dashboard.overview');
    Route::get('/dashboard/deviations', [DashboardController::class, 'deviations'])->name('dashboard.deviations');
    Route::get('/dashboard/changes', [DashboardController::class, 'changes'])->name('dashboard.changes');
    Route::get('/dashboard/attendance', [DashboardController::class, 'attendance'])->name('dashboard.attendance');
    Route::get('/dashboard/finance/cash-flow/workbook', [CashFlowImportController::class, 'download'])->name('dashboard.cash-flow.workbook');
    Route::get('/dashboard/opim/{sheet}/workbook', [OpimController::class, 'download'])->whereNumber('sheet')->name('dashboard.opim.workbook');
    Route::get('/dashboard/map', [DashboardController::class, 'map'])->name('dashboard.map');
    Route::get('/dashboard/opim', [DashboardController::class, 'opim'])->name('dashboard.opim');
    Route::get('/dashboard/kpi', [DashboardController::class, 'serviceKpi'])->name('dashboard.kpi');
    Route::get('/dashboard/fans', [DashboardController::class, 'fans'])->name('dashboard.fans');
    Route::get('/dashboard/equipment', [DashboardController::class, 'equipment'])->name('dashboard.equipment');
    Route::get('/dashboard/finance', [DashboardController::class, 'cashFlow'])->name('dashboard.finance');
    Route::get('/dashboard/finance/cash-flow', [DashboardController::class, 'cashFlow'])->name('dashboard.cash-flow');
    Route::get('/dashboard/safety', [DashboardController::class, 'safety'])->name('dashboard.safety');
    Route::get('/dashboard/ssz', [DashboardController::class, 'ssz'])->name('dashboard.ssz');
    Route::get('/dashboard/ssz/workshop-18', [DashboardController::class, 'ssz'])->name('dashboard.ssz.workshop');
    Route::get('/dashboard/ssz/records/{id}', [DashboardController::class, 'sszRecord'])->name('dashboard.ssz.record');
    Route::get('/dashboard/quality', [DashboardController::class, 'quality'])->name('dashboard.quality');
    Route::get('/dashboard/emergency', [DashboardController::class, 'emergency'])->name('dashboard.emergency');
    Route::get('/dashboard/emergency/records/{id}', [DashboardController::class, 'emergencyRecord'])->whereNumber('id')->name('dashboard.emergency.record');
    Route::get('/dashboard/quality/records/{id}', [DashboardController::class, 'qualityRecord'])->whereNumber('id')->name('dashboard.quality.record');
    Route::get('/dashboard/attendance/archive', AttendanceArchiveController::class)->name('dashboard.attendance.archive');
});

Route::moonshine(static function (Router $router): void {
    $router->middleware([Authenticate::class, EnsureAdminAccess::class])->group(function (Router $router): void {
        $router->put('register-input/assignments', [RegisterInputController::class, 'assign'])->name('register.assign');
        $router->get('register-input/{dataset}/template', [RegisterInputController::class, 'template'])->name('register.template');
        $router->post('register-input/{dataset}', [RegisterInputController::class, 'store'])->name('register.store');
        $router->post('engine-register', [EngineRegisterController::class, 'save'])->name('map.create');
        $router->put('engine-register/{id}', [EngineRegisterController::class, 'save'])->whereNumber('id')->name('map.update');
        $router->put('engine-register/assignment', [EngineRegisterController::class, 'assign'])->name('map.assign');
        $router->post('opim/{sheet}/position', [OpimController::class, 'save'])->whereNumber('sheet')->name('opim.save');
        $router->post('opim/{sheet}/import', [OpimController::class, 'import'])->whereNumber('sheet')->name('opim.import');
        $router->put('opim/assignment', [OpimController::class, 'assign'])->name('opim.assign');
        $router->post('kpi/import', [ServiceKpiImportController::class, 'store'])->name('kpi.import');
        $router->get('kpi/template', [ServiceKpiImportController::class, 'download'])->name('kpi.template');
        $router->put('kpi/assignment', [ServiceKpiImportController::class, 'assign'])->name('kpi.assign');
        $router->post('fans/rows', [FanScheduleController::class, 'save'])->name('fans.save');
        $router->post('fans/import', [FanScheduleController::class, 'import'])->name('fans.import');
        $router->get('fans/template', [FanScheduleController::class, 'download'])->name('fans.template');
        $router->put('fans/assignment', [FanScheduleController::class, 'assign'])->name('fans.assign');
    });
    $router->post('cash-flow/import', [CashFlowImportController::class, 'store'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('cash-flow.import');
    $router->put('cash-flow/assignment', [CashFlowImportController::class, 'assign'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('cash-flow.assign');
    $router->post('emergency-tasks', [EmergencyTaskController::class, 'store'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('emergency.store');
    $router->put('emergency-tasks/{id}/division', [EmergencyTaskController::class, 'map'])->whereNumber('id')->middleware([Authenticate::class, EnsureAdminAccess::class])->name('emergency.map');
    $router->post('daily-reports/publish', [DataEntryController::class, 'publish'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('data-entry.publish');
    $router->put('dashboard/grants', [DashboardSettingsController::class, 'grant'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('dashboard.grants');
    $router->post('dashboard/calendar', [DashboardSettingsController::class, 'calendar'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('dashboard.calendar');
    $router->put('data-entry/assignments', [DataEntryController::class, 'assignments'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('data-entry.assignments');
    $router->post('data-entry/{assignment}', [DataEntryController::class, 'store'])->middleware([Authenticate::class, EnsureAdminAccess::class])->name('data-entry.save');
}, withAuthenticate: true);
