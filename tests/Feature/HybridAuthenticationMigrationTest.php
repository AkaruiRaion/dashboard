<?php

namespace Tests\Feature;

use App\Models\MoonshineUser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LdapRecord\Container;
use Tests\TestCase;

class HybridAuthenticationMigrationTest extends TestCase
{
    public function test_existing_users_keep_their_password_and_can_log_in_after_migration_without_ldap(): void
    {
        $migration = $this->prepareDatabase();
        $migration->down();
        $passwordHash = Hash::make('existing-local-password');
        $id = DB::table('moonshine_users')->insertGetId([
            'name' => 'Existing administrator',
            'email' => 'Existing@example.test',
            'password' => $passwordHash,
            'moonshine_user_role_id' => 1,
            'created_at' => '2026-01-01 12:00:00',
            'updated_at' => '2026-01-01 12:00:00',
        ]);

        $migration->up();
        Container::removeConnection('default');

        $this->assertDatabaseHas('moonshine_users', [
            'id' => $id,
            'login' => 'existing@example.test',
            'auth_source' => 'local',
            'ldap_guid' => null,
            'ldap_domain' => null,
            'password' => $passwordHash,
            'moonshine_user_role_id' => 1,
            'created_at' => '2026-01-01 12:00:00',
            'updated_at' => '2026-01-01 12:00:00',
        ]);

        $this->post(route('moonshine.authenticate'), [
            'username' => 'Existing@example.test',
            'password' => 'existing-local-password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs(MoonshineUser::findOrFail($id), 'moonshine');
    }

    public function test_rollback_requires_email_addresses_before_restoring_the_required_column(): void
    {
        $migration = $this->prepareDatabase();
        MoonshineUser::factory()->create(['email' => null, 'login' => 'no-mail']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Restore missing moonshine_users email addresses');

        $migration->down();
    }

    private function prepareDatabase(): Migration
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        return require database_path('migrations/2026_09_30_100013_add_hybrid_authentication_to_moonshine_users_table.php');
    }
}
