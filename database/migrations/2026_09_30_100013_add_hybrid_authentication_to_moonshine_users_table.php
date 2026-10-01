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
        Schema::table('moonshine_users', function (Blueprint $table): void {
            $table->string('login', 190)->nullable();
            $table->string('auth_source', 16)->default('local');
            $table->uuid('ldap_guid')->nullable()->unique();
            $table->string('ldap_domain', 190)->nullable();
            $table->string('email', 190)->nullable()->change();
        });

        DB::table('moonshine_users')->select(['id', 'email'])->orderBy('id')
            ->chunkById(500, function ($users): void {
                foreach ($users as $user) {
                    DB::table('moonshine_users')->where('id', $user->id)->update([
                        'login' => mb_strtolower(trim($user->email)),
                        'auth_source' => 'local',
                    ]);
                }
            });

        Schema::table('moonshine_users', function (Blueprint $table): void {
            $table->string('login', 190)->nullable(false)->change();
            $table->unique('login');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('moonshine_users')->whereNull('email')->exists()) {
            throw new LogicException('Restore missing moonshine_users email addresses before rolling back hybrid authentication.');
        }

        Schema::table('moonshine_users', function (Blueprint $table): void {
            $table->dropUnique(['login']);
            $table->dropUnique(['ldap_guid']);
            $table->dropColumn(['login', 'auth_source', 'ldap_guid', 'ldap_domain']);
            $table->string('email', 190)->nullable(false)->change();
        });
    }
};
