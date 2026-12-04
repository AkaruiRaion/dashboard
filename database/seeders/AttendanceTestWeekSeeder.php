<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\Services\DataEntry\DataEntryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AttendanceTestWeekSeeder extends Seeder
{
    public function run(DataEntryService $entry): void
    {
        abort_unless(app()->environment('local', 'testing'), 403);
        $admin = MoonshineUser::all()->first(fn ($user) => $user->isSuperUser()) ?? throw new \RuntimeException('Требуется администратор.');
        $assignments = DataEntryAssignment::query()->where('is_active', true)->where('form_key', 'attendance_daily')
            ->whereNotIn('division_id', DataEntryAssignment::query()->forDailyReport()->where('is_active', true)->where('form_key', '!=', 'attendance_daily')->select('division_id'))
            ->orderBy('id')->get();
        $days = DB::table('enterprise_calendar_days')->where('working', true)->whereBetween('date', ['2026-11-26', '2026-12-02'])->orderBy('date')->pluck('date');
        $server = request()->server;
        $receivedAt = $server->get('DASHBOARD_RECEIVED_AT');
        try {
            DB::transaction(function () use ($admin, $days, $assignments, $server, $entry): void {
                foreach ($days as $index => $day) {
                    $server->set('DASHBOARD_RECEIVED_AT', CarbonImmutable::parse($day.' 18:00', 'Europe/Moscow')->timestamp);
                    foreach ($assignments as $assignment) {
                        if ($assignment->created_at->toDateString() > $day || $assignment->reports()->whereDate('report_date', $day)->exists()
                            || DB::table('daily_reports')->where('division_id', $assignment->division_id)->where('report_date', $day)->exists()) {
                            continue;
                        }
                        $plan = 35 + ($assignment->division_id * 17) % 120;
                        $absent = ($assignment->division_id + $index * 3) % 11;
                        $entry->save($admin, $assignment, ['report_date' => $day, 'intent' => 'completed', 'version' => 0,
                            'payload_complete' => 1, 'values' => ['plan' => $plan, 'actual' => $plan - $absent,
                                'unexcused' => min($absent, $index % 3), 'comment' => 'Тестовые данные явки.']]);
                    }
                }
            });
        } finally {
            if ($receivedAt === null) {
                $server->remove('DASHBOARD_RECEIVED_AT');
            } else {
                $server->set('DASHBOARD_RECEIVED_AT', $receivedAt);
            }
        }
    }
}
