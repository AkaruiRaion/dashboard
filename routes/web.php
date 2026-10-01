<?php

use App\Http\Controllers\DataEntryController;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use MoonShine\Laravel\Http\Middleware\Authenticate;

Route::get('/', function () {
    return redirect('/admin');
});

Route::moonshine(static function (Router $router): void {
    $router->put('data-entry/assignments', [DataEntryController::class, 'assignments'])->middleware(Authenticate::class)->name('data-entry.assignments');
    $router->post('data-entry/{assignment}', [DataEntryController::class, 'store'])->middleware(Authenticate::class)->name('data-entry.save');
    $router->get('data-entry/attachments/{attachment}', [DataEntryController::class, 'attachment'])->middleware(Authenticate::class)->name('data-entry.attachment');
}, withAuthenticate: true);
