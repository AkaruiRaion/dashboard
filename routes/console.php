<?php

use App\Console\Commands\CheckImportSources;
use App\Console\Commands\CloseDailyReports;
use App\Console\Commands\MaintainImports;
use App\Console\Commands\QueueQualitySync;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(CloseDailyReports::class)->everyMinute()->withoutOverlapping(10);
Schedule::command(MaintainImports::class)->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
Schedule::command(CheckImportSources::class, ['--due'])->everyMinute()->withoutOverlapping(5)
    ->when(fn (): bool => config('import_sources.enabled'))->runInBackground();
Schedule::command(QueueQualitySync::class)->everyMinute()->withoutOverlapping(5)
    ->when(fn (): bool => config('import_sources.quality_mssql.enabled'))->runInBackground();
