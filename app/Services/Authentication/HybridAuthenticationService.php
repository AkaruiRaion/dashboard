<?php

declare(strict_types=1);

namespace App\Services\Authentication;

use App\Models\MoonshineUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LdapRecord\Auth\BindException;
use LdapRecord\LdapRecordException;
use LdapRecord\Models\ActiveDirectory\User as LdapUser;
use MoonShine\Laravel\Models\MoonshineUserRole;

class HybridAuthenticationService
{
    public function authenticate(string $login, #[\SensitiveParameter] string $password): MoonshineUser
    {
        $login = Str::lower(trim($login));

        if ($login === '' || $password === '') {
            $this->invalidCredentials();
        }

        $user = MoonshineUser::query()->where('login', $login)->first();

        if ($user?->auth_source === MoonshineUser::AUTH_SOURCE_LOCAL) {
            if (! Hash::check($password, $user->password)) {
                $this->invalidCredentials();
            }

            if (Hash::needsRehash($user->password)) {
                $user->password = Hash::make($password);
                $user->save();
            }

            return $user;
        }

        if (! config('ldap.enabled') || ($user !== null && (! $user->isLdap() || ! Str::isUuid($user->ldap_guid ?? '')))) {
            $this->invalidCredentials();
        }

        $domain = $user?->ldap_domain ?? (string) config('ldap.default', 'default');

        $stage = 'search';

        try {
            $query = LdapUser::on($domain);
            $attributes = ['samaccountname', 'displayname', 'cn', 'mail', 'objectguid'];
            $ldapUser = $user !== null
                ? $query->findByGuid($user->ldap_guid, $attributes)
                : $query->where('samaccountname', '=', $login)->first($attributes);

            if (! $ldapUser instanceof LdapUser) {
                $this->invalidCredentials();
            }

            if (! $this->checkLdapPassword($ldapUser, $password, $stage)) {
                $this->invalidCredentials();
            }
        } catch (LdapRecordException $exception) {
            $diagnostic = $exception->getDetailedError()?->getDiagnosticMessage() ?? '';
            preg_match('/^([0-9a-f]{8}):/i', $diagnostic, $adError);
            $connection = config('ldap.connections.'.$domain, []);

            Log::warning('Hybrid LDAP authentication unavailable', [
                'stage' => $stage,
                'ad_error' => strtoupper($adError[1] ?? '') ?: null,
                'bind_username_present' => filled($connection['username'] ?? null),
                'bind_password_present' => filled($connection['password'] ?? null),
                'exception_class' => $exception::class,
                'ldap_code' => $exception->getDetailedError()?->getErrorCode() ?? $exception->getCode(),
                'php_sapi' => PHP_SAPI,
                'php_version' => PHP_VERSION,
                'php_ini' => php_ini_loaded_file() ?: null,
                'ldap_extension' => extension_loaded('ldap'),
                'config_cached' => app()->configurationIsCached(),
            ]);

            throw ValidationException::withMessages([
                'username' => 'Служба Active Directory временно недоступна. Попробуйте позже.',
            ]);
        }

        return $this->synchronize($ldapUser, $domain, $user);
    }

    private function checkLdapPassword(LdapUser $user, #[\SensitiveParameter] string $password, string &$stage): bool
    {
        $stage = 'user_bind';
        $guard = $user->getConnection()->auth();

        try {
            $guard->bind($user->getDn(), $password);

            return true;
        } catch (BindException $exception) {
            $code = $exception->getDetailedError()?->getErrorCode() ?? $exception->getCode();

            if ($code === 49) {
                return false;
            }

            throw $exception;
        } finally {
            $stage = 'service_rebind';
            $guard->bindAsConfiguredUser();
            $stage = 'user_bind';
        }
    }

    private function synchronize(LdapUser $ldapUser, string $domain, ?MoonshineUser $knownUser): MoonshineUser
    {
        $guid = $ldapUser->getConvertedGuid();
        $login = Str::lower(trim((string) $ldapUser->getFirstAttribute('samaccountname')));
        $name = trim((string) ($ldapUser->getFirstAttribute('displayname') ?: $ldapUser->getFirstAttribute('cn')));
        $email = trim((string) $ldapUser->getFirstAttribute('mail'));

        if (! Str::isUuid($guid ?? '') || $login === '' || mb_strlen($login) > 190) {
            $this->invalidCredentials();
        }

        $email = $email !== '' && mb_strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? $email
            : null;

        try {
            return DB::transaction(function () use ($guid, $login, $name, $email, $domain, $knownUser): MoonshineUser {
                $user = MoonshineUser::query()->where('ldap_guid', $guid)->lockForUpdate()->first();

                if ($user !== null && (! $user->isLdap() || $user->ldap_domain !== $domain)) {
                    $this->invalidCredentials();
                }

                if ($knownUser !== null && ($user === null || ! $knownUser->is($user))) {
                    $this->invalidCredentials();
                }

                $conflictingLogin = MoonshineUser::query()->where('login', $login)
                    ->when($user !== null, fn ($query) => $query->whereKeyNot($user->getKey()))
                    ->exists();
                $conflictingEmail = $email !== null && MoonshineUser::query()->where('email', $email)
                    ->when($user !== null, fn ($query) => $query->whereKeyNot($user->getKey()))
                    ->exists();

                if ($conflictingLogin || $conflictingEmail) {
                    $this->invalidCredentials();
                }

                if ($user === null) {
                    $roleId = $this->defaultRoleId();
                    $user = new MoonshineUser;
                    $user->auth_source = MoonshineUser::AUTH_SOURCE_LDAP;
                    $user->moonshine_user_role_id = $roleId;
                    $user->password = Hash::make(Str::random(64));
                }

                $user->login = $login;
                $user->name = mb_substr($name !== '' ? $name : $login, 0, 255);
                $user->email = $email;
                $user->ldap_guid = $guid;
                $user->ldap_domain = $domain;
                $user->save();

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            $this->invalidCredentials();
        }
    }

    private function defaultRoleId(): int
    {
        $roleId = (string) config('ldap.default_moonshine_role_id', '');

        if (! ctype_digit($roleId) || ! in_array((int) $roleId, [MoonshineUser::ROLE_MODERATOR, MoonshineUser::ROLE_VIEWER], true)
            || ! MoonshineUserRole::query()->whereKey((int) $roleId)->exists()) {
            throw ValidationException::withMessages([
                'username' => 'Вход через Active Directory не настроен. Обратитесь к администратору.',
            ]);
        }

        return (int) $roleId;
    }

    private function invalidCredentials(): never
    {
        throw ValidationException::withMessages([
            'username' => 'Неверный логин или пароль',
        ]);
    }
}
