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
        Schema::create('service_kpi_month_versions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->unsignedInteger('version');
            $table->uuid('revision');
            $table->foreignId('run_id')->nullable()->constrained('register_import_runs');
            $table->string('mode', 12)->nullable();
            $table->dateTime('published_at')->nullable();
            $table->json('snapshot');
            $table->primary(['year', 'month', 'version']);
            $table->unique(['revision', 'year', 'month']);
        });
        DB::table('register_input_revisions')->insert(['dataset' => 'kpi']);
    }

    public function down(): void
    {
        if (DB::table('service_kpi_month_versions')->exists()) {
            throw new LogicException('История KPI содержит публикации. Для возврата схемы используйте проверенную резервную копию.');
        }
        Schema::drop('service_kpi_month_versions');
        DB::table('register_input_revisions')->where('dataset', 'kpi')->delete();
    }
};
