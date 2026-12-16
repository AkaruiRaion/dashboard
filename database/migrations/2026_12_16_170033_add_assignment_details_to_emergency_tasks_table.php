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
        Schema::table('emergency_tasks', function (Blueprint $table): void {
            $table->string('approved_by')->nullable();
            $table->bigInteger('monthly_plan')->nullable();
            $table->bigInteger('quarterly_plan')->nullable();
            $table->string('product')->nullable();
            $table->string('part')->nullable();
            $table->string('lead_name')->nullable();
            $table->string('executor_name')->nullable();
            $table->string('executor_phone')->nullable();
            $table->string('shop_head')->nullable();
            $table->text('alternative_review')->nullable();
            $table->text('completion_report')->nullable();
            $table->foreignId('author_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('emergency_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('author_id');
            $table->dropColumn(['approved_by', 'monthly_plan', 'quarterly_plan', 'product', 'part', 'lead_name',
                'executor_name', 'executor_phone', 'shop_head', 'alternative_review', 'completion_report']);
        });
    }
};
