<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engine_register_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('operator_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('operator_name')->nullable();
            $table->string('source_file');
            $table->date('snapshot_date')->nullable();
            $table->boolean('full');
            $table->unsignedBigInteger('register_revision');
            $table->json('counts');
            $table->timestamp('published_at')->index();
        });
        Schema::table('engine_register_versions', function (Blueprint $table): void {
            $table->foreignUuid('import_id')->nullable()->constrained('engine_register_imports');
        });
    }

    public function down(): void
    {
        Schema::table('engine_register_versions', fn (Blueprint $table) => $table->dropConstrainedForeignId('import_id'));
        Schema::dropIfExists('engine_register_imports');
    }
};
