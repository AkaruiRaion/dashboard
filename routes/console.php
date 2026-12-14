<?php

use App\Console\Commands\CloseDailyReports;
use App\Console\Commands\MaintainImports;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(CloseDailyReports::class)->everyMinute()->withoutOverlapping(10);
Schedule::command(MaintainImports::class)->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
