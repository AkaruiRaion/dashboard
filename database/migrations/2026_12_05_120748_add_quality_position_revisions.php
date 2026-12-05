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
        Schema::table('quality_act_records', function (Blueprint $table): void {
            $table->string('source_file')->nullable()->change();
            $table->string('sheet')->nullable()->change();
            $table->unsignedInteger('source_row')->nullable()->change();
            $table->date('reported_date')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->softDeletes();
        });

        Schema::create('quality_position_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('record_id')->constrained('quality_act_records')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('author_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('author_name')->nullable();
            $table->json('snapshot');
            $table->timestamp('published_at')->nullable();
            $table->unique(['record_id', 'version']);
        });
    }

    public function down(): void
    {
        if (DB::table('quality_position_revisions')->exists()) {
            throw new RuntimeException('Откат удалит историю редакций позиций брака.');
        }

        Schema::dropIfExists('quality_position_revisions');
        Schema::table('quality_act_records', function (Blueprint $table): void {
            $table->dropColumn(['reported_date', 'version', 'deleted_at']);
            $table->string('source_file')->nullable(false)->change();
            $table->string('sheet')->nullable(false)->change();
            $table->unsignedInteger('source_row')->nullable(false)->change();
        });
    }
};
