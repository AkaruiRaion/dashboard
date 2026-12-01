<?php

namespace Database\Factories;

use App\Models\MoonshineUser;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use MoonShine\Laravel\Models\MoonshineUserRole;

/**
 * @extends Factory<MoonshineUser>
 */
class MoonshineUserFactory extends Factory
{
    protected $model = MoonshineUser::class;

    protected static ?string $password = null;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'moonshine_user_role_id' => MoonshineUserRole::DEFAULT_ROLE_ID,
            'login' => fake()->unique()->safeEmail(),
            'auth_source' => 'local',
            'name' => fake()->name(),
            'email' => fn (array $attributes): string => $attributes['login'],
            'password' => static::$password ??= Hash::make('password'),
        ];
    }

    public function ldap(): static
    {
        return $this->state(fn (array $attributes): array => [
            'auth_source' => 'ldap',
            'ldap_guid' => (string) Str::uuid(),
            'ldap_domain' => 'default',
        ]);
    }

    public function moderator(): static
    {
        return $this->state(fn (): array => ['moonshine_user_role_id' => MoonshineUser::ROLE_MODERATOR]);
    }

    public function viewer(): static
    {
        return $this->state(fn (): array => ['moonshine_user_role_id' => MoonshineUser::ROLE_VIEWER]);
    }
}
