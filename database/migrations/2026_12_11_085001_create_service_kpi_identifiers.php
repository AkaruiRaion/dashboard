<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_kpi_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 80);
            $table->string('code_key', 80)->storedAs('lower(code)')->unique();
            $table->string('name');
        });

        Schema::create('service_kpi_indicators', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('service_kpi_groups');
            $table->foreignId('parent_id')->nullable()->constrained('service_kpi_indicators');
            $table->string('code', 80);
            $table->string('code_key', 80)->storedAs('lower(code)')->unique();
            $table->string('name', 512);
            $table->dateTime('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_kpi_indicators');
        Schema::dropIfExists('service_kpi_groups');
    }
};
