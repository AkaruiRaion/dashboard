<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $archive = $this->archive();
        Schema::create('attendance_history_meetings', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->date('date')->index();
            $table->unsignedInteger('position');
            $table->unsignedInteger('formal_reports');
        });
        Schema::create('attendance_history_facts', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('meeting_id');
            $table->foreign('meeting_id')->references('id')->on('attendance_history_meetings');
            $table->unsignedInteger('report_position');
            $table->unsignedInteger('fact_position');
            $table->json('report');
            $table->json('fact');
        });
        if ($archive === null) {
            return;
        }

        DB::table('attendance_history_meetings')->insert($archive['meetings']);
        foreach (array_chunk($archive['facts'], 50) as $batch) {
            $rows = array_map(fn (array $row): array => [...$row,
                'report' => json_encode($row['report'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'fact' => json_encode($row['fact'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)], $batch);
            DB::table('attendance_history_facts')->insert($rows);
        }
    }

    private function archive(): ?array
    {
        if (! config('dashboard.load_prototype_data')) {
            return null;
        }

        $archive = json_decode(file_get_contents(database_path('seeders/attendance-history-current.json')), true, flags: JSON_THROW_ON_ERROR);
        if (count($archive['meetings']) !== 15 || count($archive['facts']) !== 322 || count(array_unique(array_column($archive['facts'], 'id'))) !== 322) {
            throw new RuntimeException('Состав архива явки не соответствует утверждённому макету.');
        }

        return $archive;
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_history_facts');
        Schema::dropIfExists('attendance_history_meetings');
    }
};
