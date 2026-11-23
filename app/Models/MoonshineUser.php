<?php

declare(strict_types=1);

namespace App\Models;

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

    protected $table = 'moonshine_users';

    protected $attributes = ['auth_source' => self::AUTH_SOURCE_LOCAL];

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
