<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessImportRun;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\ImportAutomationPage;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\Services\Dashboard\ImportFiles;
use App\Services\Dashboard\ImportSources;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ImportAutomationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->page = app(ImportAutomationPage::class)->getUrl();
        config([
            'import_sources.enabled' => true,
            'import_sources.sources.equipment.enabled' => true,
            'import_sources.sources.equipment.interval' => 60,
            'import_sources.sources.equipment.year' => 2097,
            'import_sources.sources.equipment.filename' => 'book.xlsx',
            'import_sources.sources.equipment.ready' => 'rename',
            'import_sources.sources.equipment.stable' => false,
        ]);
    }

    #[TestWith(['moderator'])]
    #[TestWith(['viewer'])]
    public function test_only_an_administrator_can_read_or_control_sources(string $role): void
    {
        $this->actingAs(MoonshineUser::factory()->{$role}()->create(), 'moonshine');
        $this->get($this->page)->assertForbidden();
        foreach (['settings', 'check', 'import', 'retry'] as $action) {
            $this->post($this->url($action), ['interval' => 1, 'enabled' => 1])->assertForbidden();
        }
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseEmpty('import_source_actions');
    }

    public function test_status_refresh_shows_safe_diagnostics_and_queue_counts_without_polling(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->partialMock(ImportFiles::class)->shouldNotReceive('stage');
        $this->freezeTime();
        config(['import_sources.sources.equipment.directory' => 'smb://user:secret@fileserver']);
        DB::table('import_source_states')->insert(['source' => 'equipment', 'diagnostic' => 'unknown-sensitive-text']);
        DB::table('failed_jobs')->insert([
            'uuid' => Str::uuid(), 'queue' => 'imports', 'connection' => 'database',
            'payload' => '{}', 'exception' => 'secret',
        ]);
        DB::table('jobs')->insert(['queue' => 'imports', 'payload' => '{}', 'attempts' => 0,
            'created_at' => now()->timestamp - 75, 'available_at' => now()->timestamp]);
        $id = Queue::connection('database')->pushOn('imports', new ProcessImportRun(123));
        DB::table('jobs')->where('id', $id)->update(['reserved_at' => now()->timestamp]);

        $this->get($this->page)->assertOk()->assertSeeInOrder(['imports', '1', '1', '1', '75 с'])
            ->assertSee('Оборудование')->assertSee('KPI')->assertSee('ОПиМ')->assertSee('ССЗ')
            ->assertSee('Ошибка проверки')->assertDontSee('secret')->assertDontSee('unknown-sensitive-text')
            ->assertSee(url()->query(app(RegisterImportJournalPage::class)->getUrl(), ['dataset' => 'equipment', 'trigger' => 'automatic']));
        $this->assertDatabaseHas('import_source_states', ['last_checked_at' => null]);
        $this->assertDatabaseCount('jobs', 2);
    }

    #[TestWith(['import_sources.enabled'])]
    #[TestWith(['import_sources.sources.equipment.enabled'])]
    #[TestWith(['import_sources.allow_production'])]
    public function test_environment_veto_covers_settings_and_all_manual_launches(string $flag): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        if ($flag === 'import_sources.allow_production') {
            $this->app->instance('env', 'production');
            $this->post($this->url('import'))->assertStatus(419);
        }
        config([$flag => false]);
        foreach (['settings', 'check', 'import', 'retry'] as $action) {
            $this->withSession(['_token' => 'test-token'])->post($this->url($action), [
                '_token' => 'test-token', 'enabled' => 1, 'interval' => 1, 'allow_production' => true,
            ])->assertForbidden();
        }
        $this->assertFalse(app(ImportSources::class)->enqueue('equipment', retry: true));
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseEmpty('import_source_actions');
    }

    public function test_only_valid_intervals_flags_and_registered_sources_are_accepted(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->post(route('moonshine.import-automation', ['unknown', 'check']))->assertMethodNotAllowed();
        $this->post($this->url('exec'))->assertMethodNotAllowed();
        foreach ([0, 1441, 1.5, 'abc'] as $value) {
            $this->postJson($this->url('settings'), ['enabled' => 1, 'interval' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('interval')->assertJsonPath('errors.interval.0', 'Укажите целое число минут от 1 до 1440.');
        }
        $this->postJson($this->url('settings'), ['enabled' => 2, 'interval' => 1])->assertJsonValidationErrors('enabled');
        $this->assertDatabaseEmpty('import_source_actions');
    }

    public function test_settings_cancel_queued_checks_and_change_the_schedule_with_an_audit_trail(): void
    {
        $user = MoonshineUser::factory()->create();
        $this->actingAs($user, 'moonshine');
        $this->freezeTime();
        $sources = app(ImportSources::class);
        $this->assertTrue($sources->enqueue('equipment', due: true));
        $this->post($this->url('settings'), ['enabled' => 0, 'interval' => 1440])->assertRedirect($this->page);
        $this->get($this->page)->assertSee('Отключён администратором');
        $this->assertFalse($sources->enqueue('equipment'));
        $this->post($this->url('settings'), ['enabled' => 1, 'interval' => 1])->assertRedirect($this->page);
        $this->consume('integrations');
        $this->assertNull($sources->status('equipment')['last_checked_at']);
        $this->assertFalse($sources->enqueue('equipment', due: true));
        $this->travel(1)->minute();
        $this->assertTrue($sources->enqueue('equipment', due: true));
        $entry = DB::table('import_source_actions')->oldest('id')->first();
        $this->assertSame($user->id, $entry->actor_id);
        $this->assertSame('equipment', $entry->source);
        $this->assertSame('settings', $entry->action);
        $this->assertNotNull($entry->created_at);
        $this->assertSame(['enabled' => true, 'interval_minutes' => 60], json_decode($entry->previous_settings, true));
        $this->assertSame(['enabled' => false, 'interval_minutes' => 1440], json_decode($entry->new_settings, true));
    }

    public function test_check_only_respects_the_marker_then_conflicting_imports_keep_the_published_value(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $path = Storage::fake('local')->path('book.xlsx');
        config([
            'import_sources.sources.equipment.directory' => dirname($path),
            'import_sources.sources.equipment.ready' => 'marker',
        ]);
        foreach ([21, 22] as $park) {
            (new RegisterWorkbook('equipment'))->write($path, [
                RegisterWorkbook::EQUIPMENT_MONTHLY_HEADER, ['Январь', '999', $park, 1, 0, 0],
            ]);
            $this->post($this->url('check'))->assertRedirect($this->page);
            $this->consume('integrations');
            $this->get($this->page)->assertSee('Файл не готов');
            $this->assertDatabaseEmpty('jobs');
            file_put_contents($path.'.ready', hash_file('sha256', $path));
            $this->post($this->url('import'))->assertRedirect($this->page);
            $this->consume('integrations');
            $this->consume('imports');
        }

        $this->get($this->page)->assertSee('Конфликт');
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'park' => 21]);
    }

    public function test_check_only_verifies_and_releases_the_copy_then_import_deduplicates_and_retries_failures(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $disk = Storage::fake('local');
        $path = $disk->path('book.xlsx');
        config(['import_sources.sources.equipment.directory' => dirname($path)]);
        (new RegisterWorkbook('equipment'))->write($path, [
            RegisterWorkbook::EQUIPMENT_MONTHLY_HEADER, ['Январь', '999', 21, 1, 0, 0],
        ]);

        $this->post($this->url('check'), ['directory' => 'invalid'])->assertRedirect($this->page);
        $this->get($this->page)->assertSee('Ожидает проверки');
        $this->assertDatabaseHas('import_source_states', ['last_checked_at' => null]);
        $this->consume('integrations');
        $this->get($this->page)->assertSee('Копия проверена без публикации');
        $this->assertDatabaseHas('import_source_states', [
            'last_sha256' => hash_file('sha256', $path), 'last_synchronized_at' => null, 'run_ids' => null,
        ]);
        $this->assertDatabaseEmpty('register_import_runs');
        $this->assertDatabaseEmpty('jobs');
        $this->assertSame([], $disk->files('imports'));

        $this->post($this->url('import'))->assertRedirect($this->page);
        $this->consume('integrations');
        $run = DB::table('register_import_runs')->sole();
        $journal = app(RegisterImportJournalPage::class)->getUrl();
        $attempt = url()->query($journal, ['run' => $run->id]);
        $this->get($this->page)->assertSee('Ожидает импорта')->assertSee('Попытка №'.$run->id)->assertSee($attempt);
        $this->get($attempt)->assertOk()->assertSee('book.xlsx');
        $this->get(url()->query($journal, ['dataset' => 'equipment', 'trigger' => 'automatic']))->assertOk()->assertSee($attempt);
        $disk->delete($run->input_path);
        $this->consume('imports');
        $this->get($this->page)->assertSee('Повторить неуспешный импорт');
        $this->post($this->url('retry'))->assertRedirect($this->page);
        $this->consume('integrations');
        $this->post($this->url('settings'), ['enabled' => 0, 'interval' => 5]);
        $this->consume('imports');
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'park' => 21]);
        $this->get($this->page)->assertSee('Успешно');
        $this->post($this->url('settings'), ['enabled' => 1, 'interval' => 5]);
        $this->post($this->url('import'))->assertRedirect($this->page);
        $this->consume('integrations');
        $this->get($this->page)->assertSee('Без изменений');
        $this->assertDatabaseCount('register_import_runs', 2);
        $this->assertDatabaseEmpty('jobs');
        $this->assertSame(['check', 'import', 'retry', 'import'], DB::table('import_source_actions')
            ->whereNotNull('job_uuid')->orderBy('id')->pluck('action')->all());
    }

    private function url(string $action): string
    {
        return route('moonshine.import-automation', ['equipment', $action]);
    }

    private function consume(string $queue): void
    {
        $job = Queue::connection('database')->pop($queue);
        $this->assertNotNull($job);
        $job->fire();
        $job->delete();
    }
}
