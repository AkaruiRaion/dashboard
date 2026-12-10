<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\MoonshineUser;
use App\Services\DataEntry\FormJournalHistory;
use App\Services\DataEntry\FormJournalRecords;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FanScheduleWriter
{
    public function baseline(string $date, string $model): object
    {
        return $this->baselineQuery($date, $model)->firstOrFail();
    }

    public function baselineKey(string $date, string $model): string
    {
        return 'baseline:'.hash('sha256', $date.' | '.$model);
    }

    public function correctBaseline(string $date, string $model, string $version, MoonshineUser $user, ?array $input): void
    {
        abort_unless($user->isSuperUser(), 403);
        DB::transaction(function () use ($date, $model, $version, $user, $input): void {
            $month = substr($date, 0, 7);
            $this->lockMonth($month);
            $query = $this->baselineQuery($date, $model);
            $row = (clone $query)->lockForUpdate()->firstOrFail();
            if (! hash_equals(app(FormJournalRecords::class)->token($row), $version)) {
                throw ValidationException::withMessages(['version' => 'Строка графика уже изменилась. Откройте её заново.']);
            }
            $before = Arr::only((array) $row, ['fact', 'actual_date']) + ['release_key' => $date.' | '.$row->model];
            $query->increment('journal_revision', 1, $input === null
                ? ['baseline_excluded_at' => now(), 'fact' => null]
                : [...$input, 'baseline_excluded_at' => null]);
            app(FormJournalHistory::class)->record('fan_daily_fact', $this->baselineKey($date, $row->model), $user, $before,
                $input === null ? null : $input + ['release_key' => $before['release_key']]);
            $this->publish($month);
        }, attempts: 3);
    }

    private function baselineQuery(string $date, string $model): Builder
    {
        return DB::table('fan_schedule_rows')->where('planned_date', $date)->where('model', $model);
    }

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
