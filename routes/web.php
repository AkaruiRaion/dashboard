<?php

use App\Http\Controllers\AttendanceArchiveController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardSettingsController;
use App\Http\Controllers\DataEntryController;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;
use MoonShine\Laravel\Http\Middleware\Authenticate;

Route::middleware([Authenticate::class, 'cache.headers:private;no_store', Middleware::class])->group(function (): void {
    Route::get('/', [DashboardController::class, 'overview'])->name('dashboard.overview');
    Route::get('/dashboard/changes', [DashboardController::class, 'changes'])->name('dashboard.changes');
    Route::get('/dashboard/attendance', [DashboardController::class, 'attendance'])->name('dashboard.attendance');
    Route::get('/dashboard/safety', [DashboardController::class, 'safety'])->name('dashboard.safety');
    Route::get('/dashboard/ssz', [DashboardController::class, 'ssz'])->name('dashboard.ssz');
    Route::get('/dashboard/ssz/records/{id}', [DashboardController::class, 'sszRecord'])->name('dashboard.ssz.record');
    Route::get('/dashboard/quality', [DashboardController::class, 'quality'])->name('dashboard.quality');
    Route::get('/dashboard/quality/records/{id}', [DashboardController::class, 'qualityRecord'])->whereNumber('id')->name('dashboard.quality.record');
    Route::get('/dashboard/attendance/archive', AttendanceArchiveController::class)->name('dashboard.attendance.archive');
});

Route::moonshine(static function (Router $router): void {
    $router->post('daily-reports/publish', [DataEntryController::class, 'publish'])->middleware(Authenticate::class)->name('data-entry.publish');
    $router->put('dashboard/grants', [DashboardSettingsController::class, 'grant'])->middleware(Authenticate::class)->name('dashboard.grants');
    $router->post('dashboard/calendar', [DashboardSettingsController::class, 'calendar'])->middleware(Authenticate::class)->name('dashboard.calendar');
    $router->put('data-entry/assignments', [DataEntryController::class, 'assignments'])->middleware(Authenticate::class)->name('data-entry.assignments');
    $router->post('data-entry/{assignment}', [DataEntryController::class, 'store'])->middleware(Authenticate::class)->name('data-entry.save');
}, withAuthenticate: true);
