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
        Schema::create('fan_schedule_months', function (Blueprint $table): void {
            $table->char('month', 7)->primary();
            $table->date('as_of')->nullable();
            $table->unsignedBigInteger('revision')->default(0);
        });
        Schema::create('fan_schedule_rows', function (Blueprint $table): void {
            $table->char('month', 7);
            $table->string('model');
            $table->date('planned_date');
            $table->unsignedInteger('plan');
            $table->unsignedInteger('fact')->nullable();
            $table->date('actual_date')->nullable();
            $table->primary(['planned_date', 'model']);
            $table->foreign('month')->references('month')->on('fan_schedule_months')->cascadeOnDelete();
        });
        Schema::table('divisions', function (Blueprint $table): void {
            $table->boolean('fan_schedule_entry')->default(false);
            $table->boolean('fan_schedule_import')->default(false);
        });
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        $rows = json_decode(file_get_contents(database_path('seeders/fan-production-schedule.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::table('fan_schedule_months')->insert([
            ['month' => '2026-10', 'as_of' => null],
            ['month' => '2026-11', 'as_of' => '2026-11-20'],
        ]);
        DB::table('fan_schedule_rows')->insert(array_map(fn (array $row): array => [
            ...$row, 'month' => substr($row['planned_date'], 0, 7),
        ], $rows));
    }

    public function down(): void
    {
        Schema::table('divisions', function (Blueprint $table): void {
            $table->dropColumn(['fan_schedule_entry', 'fan_schedule_import']);
        });
        Schema::dropIfExists('fan_schedule_rows');
        Schema::dropIfExists('fan_schedule_months');
    }
};
