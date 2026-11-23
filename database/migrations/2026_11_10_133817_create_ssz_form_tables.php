<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['plan', 'fact'] as $side) {
            Schema::create('entry_ssz_'.$side.'s', function (Blueprint $table) use ($side): void {
                $table->id();
                $table->foreignId('report_id')->nullable()->constrained('data_entry_reports')->cascadeOnDelete();
                $table->foreignId('form_version_id')->nullable()->constrained()->restrictOnDelete();
                if ($side === 'plan') {
                    $table->unsignedInteger('position');
                    $table->foreignId('target_division_id')->nullable()->constrained('divisions')->restrictOnDelete();
                    $table->unique(['form_version_id', 'target_division_id']);
                } else {
                    $table->unique('report_id');
                    $table->unique('form_version_id');
                }
                foreach ([$side, 'manufacture', 'new_parts', 'repair', 'nk38', 'fan', 'nk86', 'otp_make', 'otp_delivery', 'correction'] as $field) {
                    $table->decimal($field, 16, 4)->nullable();
                }
                $table->text('correction_reason')->nullable();
                $table->text('deviation')->nullable();
                $table->text('oun')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_ssz_facts');
        Schema::dropIfExists('entry_ssz_plans');
    }
};
