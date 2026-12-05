<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FanScheduleWriter
{
    public function savePlan(string $month, array $rows, int $revision): void
    {
        DB::transaction(function () use ($month, $rows, $revision): void {
            if ($this->lockMonth($month) !== $revision) {
                throw ValidationException::withMessages(['revision' => 'План изменился. Откройте месяц заново.']);
            }
            $seen = [];
            foreach ($rows as $index => $row) {
                $key = mb_strtolower($row['model']).'|'.$row['planned_date'];
                if (substr($row['planned_date'], 0, 7) !== $month) {
                    throw ValidationException::withMessages(["rows.$index.planned_date" => 'Строка '.($index + 1).'. Выберите дату в пределах месяца плана.']);
                }
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(["rows.$index.model" => 'Строка '.($index + 1).'. Это изделие уже запланировано на эту дату в строке '.$seen[$key].'.']);
                }
                $seen[$key] = $index + 1;
                DB::table('fan_schedule_rows')->updateOrInsert(['month' => $month, 'model' => $row['model'], 'planned_date' => $row['planned_date']], ['plan' => $row['plan']]);
            }
            $this->publish($month);
        }, 3);
    }

    private function lockMonth(string $month): int
    {
        $months = DB::table('fan_schedule_months');
        $months->insertOrIgnore(['month' => $month]);

        return (int) $months->where('month', $month)->lockForUpdate()->value('revision');
    }

    private function publish(string $month): void
    {
        DB::table('fan_schedule_months')->where('month', $month)->increment('revision', 1, ['as_of' => now('Europe/Moscow')->toDateString()]);
    }
}
