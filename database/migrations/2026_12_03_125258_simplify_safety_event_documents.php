<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('entry_safety_events')->where(function ($query) {
            $query->whereNull('source_label')->orWhere('source_label', '');
        })->orderBy('id')->eachById(function ($event): void {
            $parts = array_filter([$event->document_form, $event->document_number ? '№ '.$event->document_number : null, $event->document_date]);
            if ($parts) {
                DB::table('entry_safety_events')->where('id', $event->id)->update(['source_label' => mb_substr(implode(' ', $parts), 0, 255)]);
            }
        });
        Schema::table('entry_safety_events', fn (Blueprint $table) => $table->dropColumn(['document_number', 'document_date', 'document_form']));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('entry_safety_events', function (Blueprint $table): void {
            $table->string('document_number')->nullable();
            $table->date('document_date')->nullable();
            $table->string('document_form')->nullable();
        });
    }
};
