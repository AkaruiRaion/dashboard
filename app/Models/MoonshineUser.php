<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Dashboard\RegisterWorkbook;
use Database\Factories\MoonshineUserFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MoonShine\Laravel\Models\MoonshineUser as BaseMoonshineUser;

class MoonshineUser extends BaseMoonshineUser
{
    public const AUTH_SOURCE_LOCAL = 'local';

    public const AUTH_SOURCE_LDAP = 'ldap';

    public const ROLE_ADMIN = 1;

    public const ROLE_MODERATOR = 2;

    public const ROLE_VIEWER = 3;

    public const ROLES = [self::ROLE_ADMIN => 'Администратор', self::ROLE_MODERATOR => 'Модератор', self::ROLE_VIEWER => 'Базовая'];

    public const DASHBOARD_SECTIONS = ['safety' => 'Безопасность', 'attendance' => 'Явка', 'ssz' => 'ССЗ', 'emergency' => 'Аварийные задания', 'quality' => 'Качество', 'equipment' => 'Оборудование', 'fans' => 'Вентиляторы', 'cash_flow' => 'Движение денежных средств', 'kpi' => 'KPI служб', 'opim' => 'ОПиМ', 'map' => 'Карта'];

    protected $table = 'moonshine_users';

    protected $attributes = ['auth_source' => self::AUTH_SOURCE_LOCAL, 'moonshine_user_role_id' => self::ROLE_VIEWER];

    protected $fillable = [
        'login',
        'email',
        'moonshine_user_role_id',
        'division_id',
        'password',
        'name',
        'avatar',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'moonshine_user_role_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $user): void {
            if (blank($user->login) && $user->auth_source === self::AUTH_SOURCE_LOCAL) {
                $user->login = $user->email;
            }

            $user->login = Str::lower(trim((string) $user->login));
        });
    }

    protected static function newFactory(): Factory
    {
        return MoonshineUserFactory::new();
    }

    public function canViewAttendance(): bool
    {
        return $this->canViewSection('attendance');
    }

    /** @return list<string> */
    public function registerInputs(): array
    {
        if ($this->isSuperUser()) {
            return array_keys(RegisterWorkbook::OPTIONS);
        }
        if (! $this->canAccessAdmin()) {
            return [];
        }

        return DB::table('register_input_grants')->where('division_id', $this->division_id)->pluck('dataset')->all();
    }

    public function canEnterEngineRegister(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && $this->division()->where('engine_register_entry', true)->exists());
    }

    public function canEnterFanSchedule(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && $this->division()->where('fan_schedule_entry', true)->exists());
    }

    public function canImportFanSchedule(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && $this->division()->where('fan_schedule_import', true)->exists());
    }

    public function canEnterOpim(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && $this->division()->where('opim_entry', true)->exists());
    }

    public function canImportOpim(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && $this->division()->where('opim_import', true)->exists());
    }

    public function canImportServiceKpi(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && $this->division()->where('service_kpi_import', true)->exists());
    }

    public function canImportCashFlow(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && $this->division()->where('cash_flow_import', true)->exists());
    }

    public function canRegisterEmergencyTasks(): bool
    {
        return $this->isSuperUser() || ($this->canAccessAdmin() && DataEntryAssignment::query()->where('division_id', $this->division_id)
            ->where('is_active', true)->where('form_key', 'emergency_updates')->exists());
    }

    public function canAccessAdmin(): bool
    {
        return $this->isSuperUser() || $this->moonshine_user_role_id === self::ROLE_MODERATOR;
    }

    public function canViewSection(string $section): bool
    {
        return $this->isSuperUser() || DB::table('dashboard_section_grants')
            ->where(['division_id' => $this->division_id, 'section' => $section])->exists();
    }

    public function isLdap(): bool
    {
        return $this->auth_source === self::AUTH_SOURCE_LDAP;
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }
}
