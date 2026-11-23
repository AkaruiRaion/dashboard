<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('selector_archives', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->longText('metadata');
        });
        Schema::create('selector_meetings', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->date('selector_date')->unique();
            $table->unsignedInteger('position');
            $table->longText('payload');
        });
        Schema::create('selector_reports', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('selector_id', 64);
            $table->foreign('selector_id')->references('id')->on('selector_meetings')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->boolean('formal');
            $table->longText('payload');
        });
        Schema::create('selector_facts', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('report_id', 64);
            $table->foreign('report_id')->references('id')->on('selector_reports')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->string('topic')->index();
            $table->longText('payload');
        });
    }

    public function down(): void
    {
        foreach (['selector_facts', 'selector_reports', 'selector_meetings', 'selector_archives'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
