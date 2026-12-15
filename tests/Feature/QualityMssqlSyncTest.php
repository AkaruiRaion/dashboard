<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\ImportAutomationPage;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\Services\Dashboard\QualityMssqlSource;
use App\Services\Dashboard\QualityMssqlSync;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Tests\TestCase;

class QualityMssqlSyncTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const array ROW = [
        'CEX' => 181, 'OBOZN' => 'ПП-8', 'NAIM' => 'Деталь', 'NDOK' => 8308, 'DATAD' => '2026-12-10',
        'CEXV' => 0, 'KOL' => '12.000', 'KODOTKL' => '02', 'PRICH_OTKL' => 'Размер', 'OPOBN' => null,
    ];

    private const string FROM = '2026-12-01';

    private const string TO = '2026-12-15';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        config(['import_sources.quality_mssql.enabled' => true]);
        $this->travelTo(now('Europe/Moscow')->setDate(2026, 12, 15)->setTime(8, 0));
    }

    public function test_private_handoff_and_replay_ignore_guid_columns_and_row_order(): void
    {
        $first = self::ROW + ['id' => 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa', 'DATAD_STR' => 'ignored'];
        $second = ['OBOZN' => 'ПП-9', 'CEXV' => null, 'KODOTKL' => '', 'KOL' => null] + self::ROW;
        $run = $this->receive([$first, $second]);
        $this->assertSame('read', $run->stage);
        $this->assertSame('skip', $run->mode);
        Storage::disk('local')->assertExists($run->input_path);
        $this->assertDatabaseMissing('quality_act_records', ['act_number' => '8308']);
        $this->assertNull($this->sync()->status()['last_synchronized_at']);
        $this->assertDatabaseHas('jobs', ['queue' => 'imports']);
        $this->assertStringNotContainsString('ПП-8', DB::table('jobs')->value('payload'));
        $this->work('imports');
        Storage::disk('local')->assertMissing($run->input_path);
        $firstRecord = $this->positions()->where('part', 'ПП-8')->firstOrFail();
        $this->assertSame('0', $firstRecord->culprit);
        $this->assertSame('02', $firstRecord->deviation_code);
        $this->assertSame(12, $firstRecord->quantity);
        $this->assertNull($firstRecord->product);
        $this->assertSame(85, strlen($firstRecord->source_key));
        $this->assertDatabaseHas('quality_act_records', ['part' => 'ПП-9', 'culprit' => null, 'quantity' => null, 'deviation_code' => '']);
        $this->assertDatabaseHas('quality_position_revisions', ['record_id' => $firstRecord->id, 'version' => 1, 'author_name' => 'MSSQL']);
        app(RegisterImportJournal::class)->process($run->id, $run->job_uuid);
        $repeat = $this->receive([$second, ['ID' => 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb'] + array_reverse(self::ROW, true)]);
        $this->assertSame($run->sha256, $repeat->sha256);
        $this->work('imports');
        $this->assertSame(2, $this->positions()->count());
        $this->assertDatabaseCount('quality_position_revisions', 2);
        $this->assertSame(2, $this->items($repeat)->where('reason', 'unchanged')->count());
        $this->assertDatabaseHas('register_import_runs', ['id' => $repeat->id, 'status' => 'succeeded', 'row_count' => 2]);
    }

    public function test_content_changes_are_journaled_without_overwriting_manual_edits_or_restoring_removed_rows(): void
    {
        $second = ['OPOBN' => 0] + self::ROW;
        $this->receive([self::ROW, $second]);
        $this->work('imports');
        $author = MoonshineUser::factory()->create();
        $register = app(QualityPositionRegister::class);
        $first = $this->positions()->whereNull('operation')->firstOrFail();
        $register->correct($first->id, 1, $author, ['quantity' => 19, 'cause' => 'Ручное исправление'] + (array) $first);
        $deleted = $this->positions()->where('operation', '0')->firstOrFail();
        $register->correct($deleted->id, 1, $author, null);
        $run = $this->receive([['KOL' => '30.000', 'NAIM' => 'Новое название'] + self::ROW, $second]);
        $this->work('imports');
        $this->assertDatabaseHas('quality_act_records', ['id' => $first->id, 'quantity' => 19, 'part_name' => 'Деталь', 'cause' => 'Ручное исправление', 'version' => 2]);
        $this->assertNotNull($this->positions()->where('id', $deleted->id)->value('deleted_at'));
        $this->assertSame(4, DB::table('quality_position_revisions')->count());
        $this->assertSame(['different', 'deleted'], $this->items($run)->pluck('reason')->sortDesc()->values()->all());
        $this->actingAs($author, 'moonshine')->get(url()->query(app(RegisterImportJournalPage::class)->getUrl(), ['run' => $run->id]))
            ->assertOk()->assertSee('Конфликты')->assertSee('Ручное исправление')->assertSee('Новое название');
    }

    public function test_late_position_is_added_with_old_keys_present_and_a_possible_key_change_is_reported(): void
    {
        $this->receive([self::ROW]);
        $this->work('imports');
        $late = ['KODOTKL' => '03'] + self::ROW;
        $this->receive([self::ROW, $late]);
        $this->work('imports');
        $run = $this->receive([$late, ['OPOBN' => 45] + self::ROW]);
        $this->work('imports');
        $this->assertSame(2, $this->positions()->count());
        $this->assertSame(['key_changed', 'missing_from_source', 'unchanged'], $this->items($run)->pluck('reason')->sort()->values()->all());
        $empty = $this->receive([]);
        $this->work('imports');
        $this->assertSame(2, $this->positions()->count());
        $this->assertSame(2, $this->items($empty)->where('result', 'missing')->count());
        $this->assertSame('quality_empty', $this->sync()->status()['diagnostic']);
    }

    public function test_manual_and_archive_matches_are_sent_to_review(): void
    {
        DB::table('quality_act_records')->insert([
            'source_key' => QualityPositionRegister::MANUAL_SOURCE_PREFIX.'test', 'act_date' => self::ROW['DATAD'],
            'act_number' => '08308', 'unit' => 'Цех № 181', 'part' => 'пп-8', 'quantity' => 20,
        ]);
        $run = $this->receive([self::ROW, ['NDOK' => 8309] + self::ROW]);
        $this->work('imports');
        $this->assertSame(['added', 'conflict'], $this->items($run)->orderBy('result')->pluck('result')->all());
        $this->assertSame('local_match', $this->items($run)->where('result', 'conflict')->value('reason'));
        $this->assertDatabaseMissing('quality_act_records', ['act_number' => '8308']);
    }

    public function test_null_empty_codes_and_zero_produce_distinct_business_keys(): void
    {
        $rows = [
            ['CEXV' => null, 'KODOTKL' => null] + self::ROW,
            ['CEXV' => null, 'KODOTKL' => ''] + self::ROW,
            ['CEXV' => null, 'KODOTKL' => '0'] + self::ROW,
            ['CEXV' => 0, 'KODOTKL' => '0'] + self::ROW,
        ];
        $this->receive($rows);
        $this->work('imports');
        $this->assertSame(4, $this->positions()->count());
    }

    public function test_manual_publication_detects_an_already_imported_position(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_positions']);
        $assignment->division->update(['name' => 'Цех № 181']);
        $this->receive([self::ROW]);
        $this->work('imports');
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), [
            'report_date' => self::TO, 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1, 'rows' => ['positions' => [[
                'act_date' => self::ROW['DATAD'], 'act_number' => '08308', 'division_id' => $assignment->division_id, 'part' => 'ПП-8', 'quantity' => 12,
            ]]],
        ])->assertUnprocessable()->assertJsonValidationErrors('rows.positions');
        $this->assertDatabaseMissing('quality_act_records', ['act_number' => '08308']);
    }

    public function test_revoked_administrator_cannot_publish_the_queued_snapshot(): void
    {
        $admin = MoonshineUser::factory()->create();
        $this->source([self::ROW]);
        $this->assertTrue($this->sync()->enqueue('import', self::FROM, self::TO, $admin));
        $this->work('integrations');
        $admin->forceFill(['moonshine_user_role_id' => MoonshineUser::factory()->viewer()->create()->moonshine_user_role_id])->save();
        $run = $this->latest();
        $this->work('imports');
        $this->assertSame('cancelled', $this->items($run)->value('reason'));
        $this->assertSame(0, $this->positions()->count());
    }

    #[TestWith(['duplicate'])]
    #[TestWith(['columns'])]
    #[TestWith(['fraction'])]
    #[TestWith(['negative'])]
    #[TestWith(['overflow'])]
    #[TestWith(['outside'])]
    #[TestWith(['null_required'])]
    #[TestWith(['limit'])]
    public function test_invalid_snapshot_rejects_all_rows_before_publication(string $fault): void
    {
        $this->receive([self::ROW]);
        $this->work('imports');
        $second = ['NDOK' => 8309] + self::ROW;
        [$rows, $message] = match ($fault) {
            'duplicate' => [[self::ROW, ['NAIM' => 'Другое имя'] + self::ROW], 'повторяется составной ключ'],
            'columns' => [[array_diff_key(self::ROW, ['DATAD' => true])], 'неожиданный набор столбцов'],
            'fraction' => [[self::ROW, ['KOL' => '0.125'] + $second], 'KOL'],
            'negative' => [[self::ROW, ['KOL' => '-1.000'] + $second], 'KOL'],
            'overflow' => [[self::ROW, ['KOL' => '12345678901234567890123456789012345.000'] + $second], 'KOL'],
            'outside' => [[self::ROW, ['DATAD' => '2026-12-30'] + $second], 'вне периода'],
            'null_required' => [[self::ROW, ['OBOZN' => null] + $second], 'OBOZN'],
            'limit' => [[self::ROW, $second], 'Превышен лимит'],
        };
        if ($fault === 'limit') {
            config(['import_sources.quality_mssql.max_rows' => 1]);
        }
        $run = $this->receive($rows);
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString($message, $this->items($run)->value('message'));
        $this->assertSame(1, $this->positions()->count());
        $this->assertDatabaseEmpty('jobs');
    }

    #[TestWith(['incomplete'])]
    #[TestWith(['lost_connection'])]
    #[TestWith(['procedure_error'])]
    public function test_incomplete_or_failed_fetch_retries_without_publishing(string $fault): void
    {
        $this->receive([self::ROW]);
        $this->work('imports');
        $this->source([['NDOK' => 8309] + self::ROW], $fault);
        $this->assertTrue($this->sync()->enqueue('import', self::FROM, self::TO));
        $run = $this->latest();
        for ($index = 0; $index < 3; $index++) {
            $this->work('integrations');
            $this->travel(2)->minutes();
        }
        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'failed', 'attempts' => 3, 'row_count' => 1]);
        $this->assertSame('quality_fetch_error', $this->items($run)->value('reason'));
        $this->assertStringNotContainsString('secret-value', (string) DB::table('failed_jobs')->value('exception'));
        $this->assertSame(1, $this->positions()->count());
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_damaged_snapshot_and_disabled_source_cannot_publish(): void
    {
        $run = $this->receive([self::ROW]);
        Storage::disk('local')->put($run->input_path, 'corrupted');
        $this->work('imports');
        $this->assertSame('quality_snapshot_error', $this->items($run)->value('reason'));
        $next = $this->receive([self::ROW]);
        $this->sync()->configure(false, '03:00', MoonshineUser::factory()->create()->id);
        $this->work('imports');
        $this->assertSame('cancelled', $this->items($next)->value('reason'));
        Storage::disk('local')->assertMissing($next->input_path);
        $this->assertSame(0, $this->positions()->count());
        $this->assertFalse($this->sync()->enqueue('import', self::FROM, self::TO));
    }

    public function test_schedule_keeps_moscow_dates_across_year_and_a_separate_check_only_run(): void
    {
        $this->travelTo(now('Europe/Moscow')->setDate(2026, 12, 31)->setTime(2, 59));
        $this->artisan('dashboard:queue-quality-sync')->assertSuccessful();
        $this->assertDatabaseEmpty('jobs');
        $this->travel(1)->minute();
        $this->artisan('dashboard:queue-quality-sync')->assertSuccessful();
        $this->artisan('dashboard:queue-quality-sync')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertFalse($this->sync()->enqueue('import', self::FROM, self::TO));
        $this->travel(1)->day();
        $this->source([self::ROW], expectedPeriod: ['2026-01-01', '2026-12-31']);
        $this->work('integrations');
        $this->assertFalse($this->sync()->enqueue('due'));
        $this->work('imports');
        $this->artisan('dashboard:queue-quality-sync')->assertSuccessful();
        $this->assertDatabaseHas('register_import_runs', ['id' => $this->latest()->id, 'period_from' => '2027-01-01', 'period_to' => '2027-01-01']);
        $this->source([], expectedPeriod: ['2027-01-01', '2027-01-01']);
        $this->work('integrations');
        $this->work('imports');
        $synchronized = $this->sync()->status()['last_synchronized_at'];
        $this->receive([['NDOK' => 8309] + self::ROW], 'check');
        $this->assertDatabaseEmpty('jobs');
        $this->assertSame('quality_verified', $this->sync()->status()['diagnostic']);
        $this->assertSame($synchronized, $this->sync()->status()['last_synchronized_at']);
        $this->assertSame(1, $this->positions()->count());
    }

    public function test_admin_settings_production_veto_retry_and_dashboard_surfaces(): void
    {
        $this->actingAs(MoonshineUser::factory()->viewer()->create(), 'moonshine');
        $page = app(ImportAutomationPage::class)->getUrl();
        $this->get($page)->assertForbidden();
        $this->post($this->action('import'))->assertForbidden();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get($page)->assertOk()->assertSee('Качество — MSSQL')->assertSee('03:00');
        $this->post($this->action('settings'), ['daily_time' => '04:10', 'enabled' => '1'])->assertRedirect($page);
        $this->assertDatabaseHas('import_source_actions', ['source' => QualityMssqlSync::SOURCE, 'action' => 'settings']);
        $this->postJson($this->action('import'), ['from' => self::TO, 'to' => self::FROM])->assertUnprocessable();
        $this->app->instance('env', 'production');
        $this->withSession(['_token' => 'test-token'])->post($this->action('check'), ['_token' => 'test-token'])->assertForbidden();
        $this->assertFalse($this->sync()->enqueue('due'));
        $this->app->instance('env', 'testing');
        $this->receive([self::ROW, self::ROW]);
        $this->source([self::ROW]);
        $this->post($this->action('retry'))->assertRedirect($page);
        $before = $this->get(route('dashboard.overview'))->assertOk()->viewData('page')['props']['refreshToken'];
        $this->work('integrations');
        $this->work('imports');
        $position = $this->positions()->firstOrFail();
        $this->getJson(route('dashboard.quality.record', $position->id))->assertOk()
            ->assertJsonPath('source_label', 'Качество — MSSQL')->assertJsonMissingPath('mssql_content_hash');
        $period = ['period' => 'custom', 'from' => self::ROW['DATAD'], 'to' => self::ROW['DATAD']];
        $this->get(route('dashboard.quality', $period))->assertInertia(fn (AssertableInertia $page) => $page->where('quality.count', 1)->where('quality.quantity', 12));
        $this->get(route('dashboard.overview', $period))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('qualityCount', 1)->where('attention.rows.0.source', 'Качество — MSSQL')
            ->where('refreshToken', fn (string $token): bool => $token !== $before));
        $this->assertDatabaseHas('import_source_actions', ['source' => QualityMssqlSync::SOURCE, 'action' => 'retry']);
    }

    public function test_disabled_integration_starts_without_pdo_sqlsrv_and_does_not_queue(): void
    {
        config(['import_sources.quality_mssql.enabled' => false]);
        $this->artisan('dashboard:queue-quality-sync')->assertSuccessful();
        $this->assertDatabaseEmpty('jobs');
        if (! in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
            $received = 0;
            $this->expectExceptionMessage('отсутствует драйвер PDO_SQLSRV');
            app(QualityMssqlSource::class)->fetch(self::FROM, self::TO, $received);
        }
    }

    public function test_lost_publish_job_is_requeued_and_old_uuid_cannot_publish(): void
    {
        $run = $this->receive([self::ROW]);
        DB::table('jobs')->where('queue', 'imports')->delete();
        $this->travel(15)->minutes();
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertDatabaseHas('jobs', ['queue' => 'imports']);
        app(RegisterImportJournal::class)->process($run->id, $run->job_uuid);
        $this->assertSame(0, $this->positions()->count());
        $this->work('imports');
        $this->assertSame(1, $this->positions()->count());
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_stale_snapshot_is_refused_even_if_its_uuid_points_to_the_active_slot(): void
    {
        $run = $this->receive([self::ROW]);
        $journal = app(RegisterImportJournal::class);
        $newer = $journal->beginQuality(QualityMssqlSync::SOURCE, self::FROM, self::TO, false, null, null);
        $journal->finishQuality($newer, [], 1, 'succeeded', 'completed');
        $this->work('imports');
        $this->assertSame(0, $this->positions()->count());
        $this->assertSame('quality_stale', $this->items($run)->value('reason'));
        Storage::disk('local')->assertMissing($run->input_path);
    }

    public function test_publication_rolls_back_if_writing_the_journal_fails_and_can_be_retried(): void
    {
        $run = $this->receive([self::ROW]);
        $fail = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
            if ($fail && str_starts_with($sql, 'insert into') && str_contains($sql, 'register_import_items')) {
                throw new \RuntimeException('Simulated journal write failure.');
            }
        });
        $this->work('imports');
        $this->assertSame(0, $this->positions()->count());
        $this->assertDatabaseEmpty('quality_position_revisions');
        $this->assertNull($this->latest()->finished_at);
        Storage::disk('local')->assertExists($run->input_path);
        $fail = false;
        $this->travel(2)->minutes();
        $this->work('imports');
        $this->assertSame(1, $this->positions()->count());
        $this->assertDatabaseCount('quality_position_revisions', 1);
        $this->assertSame('succeeded', $this->latest()->status);
    }

    private function source(array $rows, string $fault = '', array $expectedPeriod = [self::FROM, self::TO]): void
    {
        $this->partialMock(QualityMssqlSource::class)->shouldAllowMockingProtectedMethods()
            ->shouldReceive('statement')->with(...$expectedPeriod)->andReturnUsing(fn () => $this->statement($rows, $fault));
    }

    private function statement(array $rows, string $fault): PDOStatement
    {
        return new class($rows, $fault, array_keys($rows[0] ?? self::ROW)) extends PDOStatement
        {
            private int $set = 0;

            private int $offset = 0;

            public function __construct(private readonly array $rows, private readonly string $fault, private readonly array $columns) {}

            public function columnCount(): int
            {
                return $this->set === 0 ? count($this->columns) : 1;
            }

            public function getColumnMeta(int $column): array
            {
                return ['name' => $this->set === 0 ? $this->columns[$column] : 'quality_sync_return_code'];
            }

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                return $this->rows[$this->offset++] ?? false;
            }

            public function fetchColumn(int $column = 0): mixed
            {
                return $this->offset++ === 0 ? (int) ($this->fault === 'procedure_error') : false;
            }

            public function nextRowset(): bool
            {
                if ($this->fault === 'lost_connection') {
                    $error = new PDOException('secret-value');
                    $error->errorInfo = ['08S01'];

                    throw $error;
                }
                $this->offset = 0;

                return ++$this->set === 1 && $this->fault !== 'incomplete';
            }
        };
    }

    private function receive(array $rows, string $action = 'import'): stdClass
    {
        $this->source($rows);
        $this->assertTrue($this->sync()->enqueue($action, self::FROM, self::TO));
        $this->work('integrations');

        return $this->latest();
    }

    private function work(string $queue): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--sleep' => 0])->assertSuccessful();
    }

    private function sync(): QualityMssqlSync
    {
        return app(QualityMssqlSync::class);
    }

    private function latest(): stdClass
    {
        return DB::table('register_import_runs')->where('source', QualityMssqlSync::SOURCE)->latest('id')->firstOrFail();
    }

    private function positions(): Builder
    {
        return DB::table('quality_act_records')->whereLike('source_key', QualityPositionRegister::MSSQL_SOURCE_PREFIX.'%');
    }

    private function items(stdClass $run): Builder
    {
        return DB::table('register_import_items')->where('run_id', $run->id);
    }

    private function action(string $action): string
    {
        return route('moonshine.import-automation', [QualityMssqlSync::SOURCE, $action]);
    }
}
