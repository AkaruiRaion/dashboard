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
        Schema::create('report_meetings', function (Blueprint $table): void {
            $table->date('date')->primary();
        });

        Schema::create('meeting_report_revisions', function (Blueprint $table): void {
            $table->id();
            $table->date('meeting_date');
            $table->foreign('meeting_date')->references('date')->on('report_meetings')->restrictOnDelete();
            $table->string('participant_key', 100);
            $table->longText('theses')->nullable();
            $table->longText('full_text')->nullable();
            $table->string('source_file');
            $table->foreignId('published_by')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('publisher_name');
            $table->timestamp('published_at');
            $table->index(['meeting_date', 'participant_key']);
        });
    }

    public function down(): void
    {
        if (DB::table('meeting_report_revisions')->exists()) {
            throw new RuntimeException('Откат удалит опубликованные тексты докладов. Используйте корректирующую миграцию.');
        }

        Schema::dropIfExists('meeting_report_revisions');
        Schema::dropIfExists('report_meetings');
    }
};
