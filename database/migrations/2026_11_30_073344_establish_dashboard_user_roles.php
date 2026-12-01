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
        foreach ([1 => 'Администратор', 2 => 'Модератор', 3 => 'Базовая'] as $id => $name) {
            DB::table('moonshine_user_roles')->updateOrInsert(['id' => $id], [
                'name' => $name, 'updated_at' => now(),
            ]);
        }

        Schema::table('moonshine_users', function (Blueprint $table): void {
            $table->unsignedBigInteger('moonshine_user_role_id')->default(3)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('moonshine_users', function (Blueprint $table): void {
            $table->unsignedBigInteger('moonshine_user_role_id')->default(1)->change();
        });

        // Keep role records referenced by existing users.
    }
};
