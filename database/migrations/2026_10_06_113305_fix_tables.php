<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('entry_labor_daily', function (Blueprint $table) {
            $table->dropColumn('elapsed_working_days');
        });

        Schema::table('entry_labor_monthly_plans', function (Blueprint $table) {
            $table->dropColumn('working_days');
        });

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('entry_labor_daily', function (Blueprint $table) {
            $table->unsignedInteger('elapsed_working_days')->nullable();
        });
        Schema::table('entry_labor_monthly_plans', function (Blueprint $table) {
            $table->unsignedInteger('working_days')->nullable();
        });
    }
};
