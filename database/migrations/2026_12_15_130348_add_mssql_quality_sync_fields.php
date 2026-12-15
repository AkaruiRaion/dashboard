<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('import_source_states', function (Blueprint $table): void {
            $table->string('daily_time', 5)->nullable();
            $table->date('last_scheduled_date')->nullable();
        });
        Schema::table('register_import_runs', function (Blueprint $table): void {
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
        });
        Schema::table('quality_act_records', function (Blueprint $table): void {
            $table->json('mssql_identity')->nullable();
            $table->char('mssql_content_hash', 64)->nullable();
            $table->date('mssql_act_date')->nullable()->index();
        });
        DB::table('import_source_states')->insert(['source' => 'quality-mssql']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('register_import_runs')->where('source', 'quality-mssql')->exists()) {
            throw new RuntimeException('Откат удалит периоды выгрузок и исходные состояния MSSQL.');
        }
        DB::table('import_source_states')->where('source', 'quality-mssql')->delete();
        Schema::table('quality_act_records', function (Blueprint $table): void {
            $table->dropIndex(['mssql_act_date']);
            $table->dropColumn(['mssql_identity', 'mssql_content_hash', 'mssql_act_date']);
        });
        Schema::table('register_import_runs', function (Blueprint $table): void {
            $table->dropColumn(['period_from', 'period_to']);
        });
        Schema::table('import_source_states', function (Blueprint $table): void {
            $table->dropColumn(['daily_time', 'last_scheduled_date']);
        });
    }
};
