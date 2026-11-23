<?php

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\MoonShine\Resources\MoonShineUser\MoonShineUserResource;
use App\MoonShine\Resources\MoonShineUserRole\MoonShineUserRoleResource;
use Database\Factories\MoonshineUserFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use LdapRecord\Connection;
use LdapRecord\Container;
use LdapRecord\Laravel\Testing\DirectoryEmulator;
use LdapRecord\LdapRecordException;
use LdapRecord\Models\ActiveDirectory\User as LdapUser;
use LdapRecord\Testing\DirectoryFake;
use LdapRecord\Testing\LdapFake;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use MoonShine\Laravel\Models\MoonshineUserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HybridAuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ldap.default', 'default');
        config()->set('ldap.connections.default', [
            'hosts' => ['ldap.example.test'],
            'base_dn' => 'dc=example,dc=test',
            'username' => 'cn=reader,dc=example,dc=test',
            'password' => 'test-bind-password',
        ]);
        Container::addConnection(new Connection(config('ldap.connections.default')), 'default');
        Container::setDefaultConnection('default');
    }

    protected function tearDown(): void
    {
        try {
            DirectoryEmulator::tearDown();
        } finally {
            parent::tearDown();
        }
    }

    public function test_local_user_logs_in_without_ldap_and_regenerates_the_session(): void
    {
        $user = MoonshineUserFactory::new()->create();
        DirectoryFake::setup('default');
        RateLimiter::increment($user->login.'|127.0.0.1', amount: 4);
        $this->withSession(['previous' => 'session', 'url.intended' => route('moonshine.index')]);
        $previousSessionId = session()->getId();

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => $user->login,
            'password' => 'password',
            'remember' => '1',
        ]);

        $response->assertRedirect(route('dashboard.overview'));
        $response->assertSessionHasNoErrors();
        $response->assertCookie(Auth::guard('moonshine')->getRecallerName());
        $this->assertAuthenticatedAs($user, 'moonshine');
        $this->assertNotSame($previousSessionId, session()->getId());
        $this->assertSame(0, RateLimiter::attempts($user->login.'|127.0.0.1'));
        $this->assertDatabaseHas('moonshine_users', [
            'id' => $user->id,
            'auth_source' => 'local',
            'ldap_guid' => null,
        ]);
    }

    public function test_local_password_failure_does_not_fall_back_to_the_matching_ad_account(): void
    {
        $user = MoonshineUserFactory::new()->create(['login' => 'ivanov']);
        DirectoryEmulator::setup('default');
        $this->createDirectoryUser();

        $response = $this->from(route('moonshine.login'))->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
        ]);

        $response->assertRedirect(route('moonshine.login'));
        $response->assertSessionHasErrors(['username' => 'Неверный логин или пароль']);
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 1);
        $this->assertDatabaseHas('moonshine_users', [
            'id' => $user->id,
            'auth_source' => 'local',
            'ldap_guid' => null,
        ]);
    }

    public function test_successful_ad_bind_creates_a_non_admin_user_without_a_remember_cookie(): void
    {
        $role = $this->configureDefaultRole();
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser();
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'ad-password')->once()->andReturnResponse()
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
            'remember' => '1',
        ]);

        $response->assertRedirect(route('dashboard.overview'));
        $response->assertSessionHasNoErrors();
        $response->assertCookieMissing(Auth::guard('moonshine')->getRecallerName());
        $this->assertDatabaseCount('moonshine_users', 1);
        $this->assertDatabaseHas('moonshine_users', [
            'login' => 'ivanov',
            'auth_source' => 'ldap',
            'ldap_guid' => $ldapUser->getConvertedGuid(),
            'ldap_domain' => 'default',
            'name' => 'Иван Иванов',
            'email' => 'ivanov@example.test',
            'moonshine_user_role_id' => $role->id,
            'remember_token' => null,
        ]);
        $user = MoonshineUser::query()->sole();
        $this->assertAuthenticatedAs($user, 'moonshine');
        $this->assertFalse($user->isSuperUser());
        $this->assertFalse(Hash::check('ad-password', $user->password));
    }

    public function test_incorrect_ad_password_does_not_create_a_database_user(): void
    {
        $this->configureDefaultRole();
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser();
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'wrong-password')->once()->andReturnResponse(49)->andReturnError(49)
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors(['username' => 'Неверный логин или пароль']);
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 0);
        $this->assertSame(1, RateLimiter::attempts('ivanov|127.0.0.1'));
    }

    public function test_missing_ad_user_has_the_same_credentials_error(): void
    {
        DirectoryEmulator::setup('default');

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'missing-user',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['username' => 'Неверный логин или пароль']);
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 0);
    }

    #[DataProvider('rejectedLdapPasswords')]
    public function test_ldap_user_cannot_log_in_with_an_old_ad_or_stored_local_password(string $password): void
    {
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser();
        $user = MoonshineUserFactory::new()->ldap()->create([
            'login' => 'ivanov',
            'ldap_guid' => $ldapUser->getConvertedGuid(),
        ]);
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), $password)->once()->andReturnResponse(49)->andReturnError(49)
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => $password,
        ]);

        $response->assertSessionHasErrors(['username' => 'Неверный логин или пароль']);
        $this->assertGuest('moonshine');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertDatabaseCount('moonshine_users', 1);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rejectedLdapPasswords(): array
    {
        return [
            'matches stored local hash' => ['password'],
            'previous AD password' => ['old-ad-password'],
        ];
    }

    public function test_changed_ad_password_and_profile_are_used_for_an_existing_guid(): void
    {
        $role = $this->configureDefaultRole();
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser([
            'samaccountname' => 'ivanov-renamed',
            'displayname' => 'Иван Петров',
            'mail' => 'new-mail@example.test',
        ]);
        $user = MoonshineUserFactory::new()->ldap()->create([
            'login' => 'ivanov',
            'ldap_guid' => $ldapUser->getConvertedGuid(),
            'moonshine_user_role_id' => $role->id,
        ]);
        $originalHash = $user->password;
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'new-ad-password')->once()->andReturnResponse()
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'new-ad-password',
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user, 'moonshine');
        $this->assertDatabaseCount('moonshine_users', 1);
        $this->assertDatabaseHas('moonshine_users', [
            'id' => $user->id,
            'login' => 'ivanov-renamed',
            'name' => 'Иван Петров',
            'email' => 'new-mail@example.test',
            'ldap_guid' => $ldapUser->getConvertedGuid(),
            'moonshine_user_role_id' => $role->id,
        ]);
        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_signing_in_with_a_renamed_ad_login_reuses_the_user_by_guid(): void
    {
        $role = $this->configureDefaultRole();
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser(['samaccountname' => 'new-login']);
        $user = MoonshineUserFactory::new()->ldap()->create([
            'login' => 'old-login',
            'ldap_guid' => $ldapUser->getConvertedGuid(),
            'moonshine_user_role_id' => $role->id,
        ]);
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'ad-password')->once()->andReturnResponse()
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'new-login',
            'password' => 'ad-password',
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user, 'moonshine');
        $this->assertDatabaseCount('moonshine_users', 1);
        $this->assertDatabaseHas('moonshine_users', ['id' => $user->id, 'login' => 'new-login']);
    }

    public function test_ad_user_without_email_or_display_name_can_log_in_using_cn(): void
    {
        $this->configureDefaultRole();
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser(['displayname' => null, 'mail' => null]);
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'ad-password')->once()->andReturnResponse()
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertAuthenticated('moonshine');
        $this->assertDatabaseHas('moonshine_users', [
            'login' => 'ivanov',
            'name' => 'Ivan Ivanov',
            'email' => null,
        ]);
    }

    public function test_ldap_search_outage_returns_a_safe_error_without_creating_a_user(): void
    {
        Log::spy();
        $directory = DirectoryFake::setup('default');
        $directory->getLdapConnection()->expect(
            LdapFake::operation('search')->once()->andThrow(new LdapRecordException('Internal LDAP host and bind details'))
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
        ]);

        $response->assertSessionHasErrors([
            'username' => 'Служба Active Directory временно недоступна. Попробуйте позже.',
        ]);
        Log::shouldHaveReceived('warning')->once()->with('Hybrid LDAP authentication unavailable', [
            'stage' => 'search',
            'ad_error' => null,
            'bind_username_present' => true,
            'bind_password_present' => true,
            'exception_class' => LdapRecordException::class,
            'ldap_code' => 0,
            'php_sapi' => PHP_SAPI,
            'php_version' => PHP_VERSION,
            'php_ini' => php_ini_loaded_file() ?: null,
            'ldap_extension' => extension_loaded('ldap'),
            'config_cached' => app()->configurationIsCached(),
        ]);
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 0);
    }

    public function test_ad_email_collision_does_not_convert_or_overwrite_a_local_user(): void
    {
        $this->configureDefaultRole();
        $user = MoonshineUserFactory::new()->create([
            'login' => 'local-account',
            'email' => 'ivanov@example.test',
        ]);
        $original = $user->fresh()->getAttributes();
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser();
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'ad-password')->once()->andReturnResponse()
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
        ]);

        $response->assertSessionHasErrors(['username' => 'Неверный логин или пароль']);
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 1);
        $this->assertSame($original, $user->fresh()->getAttributes());
    }

    public function test_ldap_bind_outage_is_distinguished_from_an_incorrect_password(): void
    {
        Log::spy();
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser();
        MoonshineUserFactory::new()->ldap()->create([
            'login' => 'ivanov',
            'ldap_guid' => $ldapUser->getConvertedGuid(),
        ]);
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'ad-password')->once()->andReturnResponse(81)->andReturnError(81)
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
        ]);

        $response->assertSessionHasErrors([
            'username' => 'Служба Active Directory временно недоступна. Попробуйте позже.',
        ]);
        Log::shouldHaveReceived('warning')->once()->with('Hybrid LDAP authentication unavailable', \Mockery::on(
            fn (array $context): bool => $context['stage'] === 'user_bind' && $context['ldap_code'] === 81,
        ));
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 1);
    }

    #[DataProvider('unsafeDefaultRoles')]
    public function test_ad_registration_is_rejected_without_a_valid_non_admin_role(?int $roleId): void
    {
        config()->set('ldap.default_moonshine_role_id', $roleId);
        $directory = DirectoryEmulator::setup('default');
        $ldapUser = $this->createDirectoryUser();
        $directory->getLdapConnection()->expect(
            LdapFake::operation('bind')->with($ldapUser->getDn(), 'ad-password')->once()->andReturnResponse()
        );

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
        ]);

        $response->assertSessionHasErrors('username');
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 0);
    }

    /**
     * @return array<string, array{0: ?int}>
     */
    public static function unsafeDefaultRoles(): array
    {
        return [
            'unset' => [null],
            'super administrator' => [1],
            'missing role' => [999],
        ];
    }

    public function test_empty_credentials_are_rejected_before_contacting_ldap(): void
    {
        DirectoryFake::setup('default');

        $response = $this->post(route('moonshine.authenticate'), []);

        $response->assertSessionHasErrors(['username', 'password']);
        $this->assertGuest('moonshine');
    }

    #[DataProvider('malformedCredentials')]
    public function test_malformed_credentials_return_422_without_contacting_ldap(array $credentials, string $field): void
    {
        DirectoryFake::setup('default');

        $response = $this->postJson(route('moonshine.authenticate'), $credentials);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors($field);
        $this->assertGuest('moonshine');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function malformedCredentials(): array
    {
        return [
            'username array' => [['username' => ['ivanov'], 'password' => 'password'], 'username'],
            'password array' => [['username' => 'ivanov', 'password' => ['password']], 'password'],
            'username too long' => [['username' => str_repeat('a', 191), 'password' => 'password'], 'username'],
            'password too long' => [['username' => 'ivanov', 'password' => str_repeat('a', 4097)], 'password'],
        ];
    }

    public function test_login_is_rate_limited_before_contacting_ldap(): void
    {
        DirectoryFake::setup('default');
        RateLimiter::increment('ivanov|127.0.0.1', amount: 5);

        $response = $this->post(route('moonshine.authenticate'), [
            'username' => 'ivanov',
            'password' => 'ad-password',
        ]);

        $response->assertSessionHasErrors('username');
        $this->assertGuest('moonshine');
        $this->assertDatabaseCount('moonshine_users', 0);
    }

    #[DataProvider('administrationResources')]
    public function test_non_admin_users_cannot_open_user_or_role_management(string $resourceClass): void
    {
        $role = $this->configureDefaultRole();
        $user = MoonshineUserFactory::new()->ldap()->create(['moonshine_user_role_id' => $role->id]);
        $resource = app($resourceClass);

        $response = $this->actingAs($user, 'moonshine')->get($resource->getIndexPageUrl());

        $response->assertForbidden();
    }

    #[DataProvider('administrationResources')]
    public function test_existing_super_admin_can_open_user_and_role_management(string $resourceClass): void
    {
        $user = MoonshineUserFactory::new()->create();
        $resource = app($resourceClass);

        $response = $this->actingAs($user, 'moonshine')->get($resource->getIndexPageUrl());

        $response->assertOk();
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function administrationResources(): array
    {
        return [
            'users' => [MoonShineUserResource::class],
            'roles' => [MoonShineUserRoleResource::class],
        ];
    }

    private function configureDefaultRole(): MoonshineUserRole
    {
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'AD users']);
        config()->set('ldap.default_moonshine_role_id', $role->id);

        return $role;
    }

    /**
     * @param  array<string, string|null>  $attributes
     */
    private function createDirectoryUser(array $attributes = []): LdapUser
    {
        return LdapUser::create(array_merge([
            'cn' => 'Ivan Ivanov',
            'samaccountname' => 'ivanov',
            'displayname' => 'Иван Иванов',
            'mail' => 'ivanov@example.test',
        ], $attributes))->fresh();
    }
}
