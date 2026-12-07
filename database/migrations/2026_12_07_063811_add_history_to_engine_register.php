<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engine_register', function (Blueprint $table): void {
            $table->boolean('active')->default(true);
        });

        Schema::create('engine_register_versions', function (Blueprint $table): void {
            $table->foreignId('engine_id')->constrained('engine_register');
            $table->unsignedInteger('revision');
            $table->json('snapshot');
            $table->string('channel');
            $table->foreignId('operator_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('source_file')->nullable();
            $table->unsignedInteger('source_row')->nullable();
            $table->date('snapshot_date')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->primary(['engine_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engine_register_versions');
        Schema::table('engine_register', fn (Blueprint $table) => $table->dropColumn('active'));
    }
};
