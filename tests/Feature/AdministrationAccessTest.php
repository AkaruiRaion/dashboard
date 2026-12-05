<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DashboardAccessPage;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\MoonShine\Pages\MeetingReportImportPage;
use App\MoonShine\Pages\OpimRegistersPage;
use App\MoonShine\Pages\RegisterInputPage;
use App\MoonShine\Resources\Division\DivisionResource;
use App\MoonShine\Resources\MoonShineUser\MoonShineUserResource;
use App\MoonShine\Resources\MoonShineUserRole\MoonShineUserRoleResource;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdministrationAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_viewer_can_use_department_grants_but_cannot_enter_admin_even_with_assigned_forms(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create();
        $user = MoonshineUser::factory()->viewer()->create(['division_id' => $assignment->division_id]);
        DB::table('dashboard_section_grants')->insert(['division_id' => $assignment->division_id, 'section' => 'attendance']);

        $this->actingAs($user, 'moonshine')->get('/')->assertInertia(fn (Page $page) => $page
            ->where('entryUrl', null)->where('attendanceUrl', route('dashboard.attendance'))->where('qualityUrl', null));
        $this->get(route('dashboard.attendance'))->assertOk();
        $this->get(app(DataEntryPage::class)->entryUrl())->assertForbidden();
        $this->get(app(MoonShineUserResource::class)->getIndexPageUrl())->assertForbidden();
        $this->postJson(route('moonshine.data-entry.save', $assignment), [])->assertForbidden();
        $this->assertFalse(app(DataEntryService::class)->canAccessDivision($user, $assignment->division_id));
        $this->assertFalse(app(DataEntryService::class)->scopeAssignments($user)->exists());
        $this->delete(route('moonshine.logout'))->assertRedirect();
        $this->assertGuest('moonshine');
    }

    public function test_moderator_has_only_own_assigned_forms_and_no_implicit_view_grants(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create();
        $other = DataEntryAssignment::factory()->create();
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);

        $this->actingAs($user, 'moonshine')->get('/')->assertInertia(fn (Page $page) => $page
            ->where('entryUrl', app(DataEntryPage::class)->entryUrl())->where('attendanceUrl', null));
        $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-11-30']))->assertOk()
            ->assertDontSee('Доступ подразделений')->assertDontSee('Сохранить назначения')->assertDontSeeText('Импорт данных');
        $this->get(app(DataEntryPage::class)->entryUrl(['division_id' => $other->division_id]))->assertForbidden();
        $this->postJson(route('moonshine.data-entry.save', $other), [])->assertForbidden();
        foreach ([MoonShineUserResource::class, DivisionResource::class, MoonShineUserRoleResource::class] as $resourceClass) {
            $resource = app($resourceClass);
            $this->get($resource->getIndexPageUrl())->assertForbidden();
            $this->postJson($resource->getRoute('crud.store'), ['name' => 'Forbidden'])->assertForbidden();
        }
        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_report_upload_is_the_only_excel_import_in_the_admin_menu(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $register = app(RegisterInputPage::class)->getUrl();
        $opim = app(OpimRegistersPage::class)->getUrl();

        $response = $this->actingAs($admin, 'moonshine')->get(app(DataEntryPage::class)->entryUrl());

        $response->assertSeeInOrder([
            'Отчётность', $register, $opim, 'Импорт данных', app(MeetingReportImportPage::class)->getUrl(), 'Пользователи и подразделения',
        ])->assertDontSee($register.'?mode=import')->assertDontSee($opim.'?mode=import')
            ->assertDontSee('service-kpi-import-page')->assertDontSee('cash-flow-import-page');
        $this->get($register)->assertSeeText('Опубликовать месяц')->assertDontSeeText('Скачать шаблон XLSX');
        $this->get($opim)->assertSeeText('Добавить позицию')->assertDontSeeText('Импортировать позиции');
        $this->get(app(MeetingReportImportPage::class)->getUrl())->assertSeeText('Скачать шаблон XLSX');
    }

    public function test_old_excel_upload_and_assignment_urls_are_unavailable_even_to_admins(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $prefix = '/'.trim(config('moonshine.prefix'), '/');

        $retired = [
            'POST' => ['/cash-flow/import', '/kpi/import', '/opim/1/import', '/register-input/ssz', '/register-input/map', '/register-input/emergency', '/register-input/equipment'],
            'PUT' => ['/cash-flow/assignment', '/kpi/assignment'],
            'GET' => ['/page/cash-flow-import-page', '/page/service-kpi-import-page', '/kpi/template', '/register-input/ssz/template'],
        ];
        foreach ($retired as $method => $paths) {
            foreach ($paths as $path) {
                $this->assertContains($this->call($method, $prefix.$path)->status(), [404, 405], "$method $path должен быть закрыт.");
            }
        }
    }

    #[TestWith([MoonshineUser::ROLE_MODERATOR])]
    #[TestWith([MoonshineUser::ROLE_VIEWER])]
    public function test_settings_pages_and_mutations_are_admin_only(int $role): void
    {
        $user = MoonshineUser::factory()->create(['moonshine_user_role_id' => $role]);
        $this->actingAs($user, 'moonshine');
        foreach ([DashboardAccessPage::class, DivisionFormAssignmentsPage::class, EnterpriseCalendarPage::class] as $pageClass) {
            $this->get(app($pageClass)->getUrl())->assertForbidden();
        }
        $this->putJson(route('moonshine.dashboard.grants'), [])->assertForbidden();
        $this->putJson(route('moonshine.data-entry.assignments'), [])->assertForbidden();
        $this->postJson(route('moonshine.dashboard.calendar'), [])->assertForbidden();
    }

    public function test_admin_manages_department_access_separately_from_assignments(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create();
        $other = DataEntryAssignment::factory()->create();
        $admin = MoonshineUser::factory()->create();
        $viewer = MoonshineUser::factory()->viewer()->create(['division_id' => $assignment->division_id]);
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        DB::table('dashboard_section_grants')->insert(['division_id' => $other->division_id, 'section' => 'quality']);
        $accessUrl = app(DashboardAccessPage::class)->divisionUrl($assignment->division_id);
        $formsUrl = app(DivisionFormAssignmentsPage::class)->divisionUrl($assignment->division_id);
        $this->actingAs($admin, 'moonshine')->get($accessUrl)->assertOk()->assertSee('Сохранить доступ');
        $this->get($formsUrl)->assertOk()->assertSee('Сохранить назначения');
        $payload = ['division_id' => (string) $assignment->division_id, 'mode' => 'all', 'attendance' => '1', 'safety' => '0', 'ssz' => '0', 'reports' => '0', 'quality' => '0', 'emergency' => '0', 'attention' => '0', 'equipment' => '0', 'fans' => '0', 'kpi' => '0', 'opim' => '0', 'map' => '0', 'cash_flow' => '0'];
        $this->put(route('moonshine.dashboard.grants'), $payload)->assertRedirect($accessUrl)->assertSessionHasNoErrors();
        foreach ([$viewer, $moderator] as $user) {
            $this->actingAs($user, 'moonshine')->get('/')->assertInertia(fn (Page $page) => $page
                ->where('attendanceUrl', route('dashboard.attendance'))->where('qualityUrl', null));
        }
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.dashboard.grants'), [...$payload, 'attendance' => 0])->assertRedirect($accessUrl);
        $this->assertDatabaseHas('data_entry_assignments', ['id' => $assignment->id, 'is_active' => true]);
        $this->assertDatabaseHas('dashboard_section_grants', ['division_id' => $other->division_id, 'section' => 'quality']);
        $this->assertDatabaseMissing('dashboard_section_grants', ['division_id' => $assignment->division_id]);
        $this->put(route('moonshine.dashboard.grants'), [
            'division_id' => (string) $assignment->division_id, 'section' => 'quality', 'quality' => '1',
        ])->assertRedirect($accessUrl)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('dashboard_section_grants', ['division_id' => $assignment->division_id, 'section' => 'quality']);
        $this->assertNotSame($token, $this->actingAs($moderator, 'moonshine')->getJson(route('dashboard.changes'))->json('token'));
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.data-entry.assignments'), [
            'division_id' => $assignment->division_id, 'forms' => ['attendance_daily', 'fan_daily_fact'],
        ])->assertRedirect($formsUrl)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('data_entry_assignments', ['division_id' => $assignment->division_id, 'form_key' => 'fan_daily_fact', 'is_active' => true]);
        $this->assertDatabaseHas('dashboard_section_grants', ['division_id' => $assignment->division_id, 'section' => 'quality']);
    }

    public function test_invalid_grants_do_not_erase_existing_permissions(): void
    {
        $division = Division::query()->create(['name' => 'Проверка разрешений']);
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'attendance']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->putJson(route('moonshine.dashboard.grants'), [
            'division_id' => $division->id, 'mode' => 'all', 'attendance' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors(['safety', 'ssz', 'quality']);
        $this->assertDatabaseHas('dashboard_section_grants', ['division_id' => $division->id, 'section' => 'attendance']);
    }

    public function test_role_downgrade_immediately_blocks_admin_and_updates_dashboard_navigation(): void
    {
        $this->withoutVite();
        $user = MoonshineUser::factory()->moderator()->create();
        $this->actingAs($user, 'moonshine');
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $user->update(['moonshine_user_role_id' => MoonshineUser::ROLE_VIEWER]);
        $this->get(app(DataEntryPage::class)->entryUrl())->assertForbidden();
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->get('/')->assertInertia(fn (Page $page) => $page->where('entryUrl', null));
    }

    public function test_fixed_roles_cannot_be_created_renamed_or_deleted(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $resource = app(MoonShineUserRoleResource::class);
        $this->postJson($resource->getRoute('crud.store'), ['name' => 'Extra'])->assertForbidden();
        $this->putJson($resource->getRoute('crud.update', MoonshineUser::ROLE_MODERATOR), ['name' => 'Admin'])->assertForbidden();
        $this->deleteJson($resource->getRoute('crud.destroy', MoonshineUser::ROLE_VIEWER))->assertForbidden();
        $this->assertSame(MoonshineUser::ROLES, DB::table('moonshine_user_roles')->orderBy('id')->pluck('name', 'id')->all());
        $this->assertSame(MoonshineUser::ROLE_VIEWER, (new MoonshineUser)->moonshine_user_role_id);
    }

    public function test_guest_cannot_open_settings(): void
    {
        $this->get(app(DashboardAccessPage::class)->getUrl())->assertRedirect(route('moonshine.login'));
        $this->get(app(DivisionFormAssignmentsPage::class)->getUrl())->assertRedirect(route('moonshine.login'));

    }
}
