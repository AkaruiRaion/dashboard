<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\MoonshineUser;
use App\MoonShine\Resources\MoonShineUser\MoonShineUserResource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MoonshineUserDivisionTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith([MoonshineUser::ROLE_ADMIN])]
    #[TestWith([MoonshineUser::ROLE_MODERATOR])]
    #[TestWith([MoonshineUser::ROLE_VIEWER])]
    public function test_admin_can_create_a_local_user_with_a_division(int $role): void
    {
        $admin = MoonshineUser::factory()->create();
        $division = Division::query()->create(['name' => 'Производственный отдел']);
        $resource = app(MoonShineUserResource::class);

        $this->actingAs($admin, 'moonshine')->post($resource->getRoute('crud.store'), [
            'login' => 'new-user',
            'name' => 'Новый пользователь',
            'email' => 'new-user@example.test',
            'moonshine_user_role_id' => $role,
            'division_id' => $division->id,
            'password' => 'Strong-local-password-42!',
            'password_confirmation' => 'Strong-local-password-42!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $user = MoonshineUser::query()->where('login', 'new-user')->firstOrFail();
        $this->assertTrue($user->division->is($division));
        $this->assertDatabaseHas('moonshine_users', ['id' => $user->id, 'division_id' => $division->id, 'moonshine_user_role_id' => $role]);
    }

    public function test_admin_can_assign_a_division_to_an_ldap_user(): void
    {
        $admin = MoonshineUser::factory()->create();
        $user = MoonshineUser::factory()->ldap()->create();
        $division = Division::query()->create(['name' => 'Технический отдел']);
        $resource = app(MoonShineUserResource::class);

        $this->actingAs($admin, 'moonshine')->put($resource->getRoute('crud.update', $user->id), [
            'login' => $user->login,
            'name' => $user->name,
            'email' => $user->email,
            'moonshine_user_role_id' => $user->moonshine_user_role_id,
            'division_id' => $division->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('moonshine_users', [
            'id' => $user->id,
            'division_id' => $division->id,
            'auth_source' => 'ldap',
            'ldap_guid' => $user->ldap_guid,
        ]);
    }

    public function test_admin_cannot_clear_the_required_division(): void
    {
        $division = Division::query()->create(['name' => 'Отдел планирования']);
        $admin = MoonshineUser::factory()->create(['division_id' => $division->id]);
        $resource = app(MoonShineUserResource::class);

        $this->actingAs($admin, 'moonshine')->putJson($resource->getRoute('crud.update', $admin->id), [
            'login' => $admin->login,
            'name' => $admin->name,
            'email' => $admin->email,
            'moonshine_user_role_id' => $admin->moonshine_user_role_id,
            'division_id' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors('division_id');

        $this->assertDatabaseHas('moonshine_users', ['id' => $admin->id, 'division_id' => $division->id]);
    }

    public function test_unknown_division_is_rejected_without_changing_the_user(): void
    {
        $admin = MoonshineUser::factory()->create();
        $resource = app(MoonShineUserResource::class);

        $this->actingAs($admin, 'moonshine')->putJson($resource->getRoute('crud.update', $admin->id), [
            'login' => $admin->login,
            'name' => $admin->name,
            'email' => $admin->email,
            'moonshine_user_role_id' => $admin->moonshine_user_role_id,
            'division_id' => 999,
        ])->assertUnprocessable()->assertJsonValidationErrors('division_id');

        $this->assertDatabaseHas('moonshine_users', ['id' => $admin->id, 'division_id' => null]);
    }

    public function test_user_list_displays_the_division_name(): void
    {
        $division = Division::query()->create(['name' => 'Отдел снабжения']);
        $admin = MoonshineUser::factory()->create(['division_id' => $division->id]);

        $this->actingAs($admin, 'moonshine')
            ->get(app(MoonShineUserResource::class)->getIndexPageUrl())
            ->assertOk()
            ->assertSee('Подразделение')
            ->assertSee('Отдел снабжения');
    }
}
