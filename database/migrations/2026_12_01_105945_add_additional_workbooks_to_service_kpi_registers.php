<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_kpi_registers', function (Blueprint $table): void {
            $table->json('additional_workbooks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_kpi_registers', function (Blueprint $table): void {
            $table->dropColumn('additional_workbooks');
        });
    }
};
