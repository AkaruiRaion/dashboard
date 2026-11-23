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
        Schema::create('daily_report_requirements', function (Blueprint $table): void {
            $table->foreignId('daily_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('assignment_id')->constrained('data_entry_assignments')->restrictOnDelete();
            $table->string('form_key');
            $table->primary(['daily_report_id', 'assignment_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('daily_report_requirements')->exists()) {
            throw new RuntimeException('Откат удалит состав обязательных форм закрытых отчётов.');
        }
        Schema::dropIfExists('daily_report_requirements');
    }
};
