<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Tests\TestCase;

class ImportQueueTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $journalUrl;

    public function test_background_upload_preserves_context_and_replays_the_same_result(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $operator = MoonshineUser::factory()->create();
        $this->actingAs($operator, 'moonshine');
        $run = $this->upload();
        $status = route('moonshine.register-import.status', $run->id);
        $job = DB::table('jobs')->sole();
        $this->assertSame('imports', $job->queue);
        $this->assertSame($run->job_uuid, json_decode($job->payload)->uuid);
        $this->assertStringNotContainsString('secret.xlsx', $job->payload);
        $this->assertStringNotContainsString('UploadedFile', $job->payload);
        $this->assertSame($run->sha256, hash_file('sha256', Storage::disk('local')->path($run->input_path)));
        $this->assertDatabaseHas('register_import_runs', [
            'id' => $run->id, 'report_year' => 2097, 'mode' => 'skip', 'trigger' => 'manual',
            'operator_id' => $operator->id, 'attempts' => 0, 'status' => 'queued',
        ]);
        $this->assertDatabaseMissing('equipment_repair_archive', ['year' => 2097]);
        $this->getJson($status)->assertExactJson(['status' => 'queued', 'stage' => 'validated', 'attempts' => 0]);
        $this->get($this->journalUrl)->assertSee('В очереди')->assertSee('data-import-status', false);

        $this->deliver();
        $this->getJson($status)->assertJsonPath('status', 'succeeded');
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'fact' => 0]);
        Storage::disk('local')->assertMissing($run->input_path);
        $this->upload(21, 'replace');
        $this->deliver();
        Queue::connection('database')->pushRaw($job->payload, 'imports');
        $this->deliver();
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'park' => 21]);
        $this->assertDatabaseCount('equipment_repair_versions', 1);
        $this->assertDatabaseCount('register_import_items', 2);
        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'attempts' => 1, 'revision' => '1']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_plain_form_redirects_to_the_attempt_and_legacy_rows_keep_their_own_year(): void
    {
        $this->withoutVite();
        $disk = Storage::fake('local');
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        config(['queue.equipment_async' => true]);
        $path = $disk->path('legacy.xlsx');
        (new RegisterWorkbook('equipment'))->write($path, [
            array_values(RegisterWorkbook::fields('equipment')), [2096, 2, '998', 'Цех', 11, 0, 0, 0],
        ]);
        $response = $this->post(route('moonshine.register-import.store', 'equipment'), [
            'year' => 2097, 'mode' => 'replace', 'workbook' => new UploadedFile($path, 'legacy.xlsx', test: true),
        ]);

        $run = DB::table('register_import_runs')->sole();
        $response->assertRedirectContains('run='.$run->id)->assertSessionHasNoErrors();
        $this->get($response->headers->get('Location'))->assertSee('Обновить статус');
        $this->deliver();
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2096, 'month' => 2, 'unit' => '998', 'fact' => 0]);
        $this->assertDatabaseMissing('equipment_repair_archive', ['year' => 2097]);
    }

    public function test_system_delivery_cannot_overwrite_a_manual_correction(): void
    {
        $disk = Storage::fake('local');
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload(20, 'replace');
        $this->deliver();
        $path = $disk->path('automatic.xlsx');
        (new RegisterWorkbook('equipment'))->write($path, [
            RegisterWorkbook::EQUIPMENT_MONTHLY_HEADER, ['Январь', '999', 42, 1, 0, 0],
        ]);
        $result = app(RegisterImportJournal::class)->equipment($path, 'automatic.xlsx', 2097, 'replace', trigger: 'automatic');

        $this->deliver();

        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'park' => 20]);
        $this->assertDatabaseHas('register_import_items', ['run_id' => $result['id'], 'reason' => 'different', 'result' => 'skipped']);
        $this->assertDatabaseCount('equipment_repair_versions', 0);
    }

    public function test_active_attempt_keeps_a_shared_copy_until_its_last_use(): void
    {
        $disk = Storage::fake('local');
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $first = $this->upload();
        $second = $this->upload();
        DB::table('register_import_runs')->where('id', $second->id)->update([
            'input_path' => $first->input_path, 'sha256' => $first->sha256, 'file_size' => $first->file_size,
        ]);

        $this->deliver();
        $disk->assertExists($first->input_path);
        $this->deliver();

        $disk->assertMissing($first->input_path);
        $this->assertSame(2, DB::table('register_import_runs')->whereNull('input_path')->where('status', 'succeeded')->count());
    }

    #[TestWith(['retry_after', 600])]
    #[TestWith(['after_commit', true])]
    #[TestWith(['connection', 'separate'])]
    public function test_unsafe_queue_settings_prevent_registration(string $setting, string|int|bool $value): void
    {
        Storage::fake('local');
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->withoutExceptionHandling();
        config(['database.connections.separate' => config('database.connections.sqlite')]);
        config(["queue.connections.database.$setting" => $value]);
        try {
            $this->upload();
            $this->fail('Invalid queue configuration accepted');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('очереди импортов', $exception->getMessage());
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('register_import_runs', 0);
        Storage::disk('local')->assertDirectoryEmpty('imports');
    }

    #[TestWith(['revoke'])]
    #[TestWith(['delete'])]
    #[TestWith(['corrupt'])]
    #[TestWith(['validation'])]
    public function test_permanent_error_is_recorded_once_without_retry(string $reason): void
    {
        Storage::fake('local');
        $operator = MoonshineUser::factory()->create();
        $this->actingAs($operator, 'moonshine');
        $run = $this->upload($reason === 'validation' ? -1 : 12);
        match ($reason) {
            'revoke' => $operator->update(['moonshine_user_role_id' => MoonshineUser::ROLE_MODERATOR]),
            'delete' => Storage::disk('local')->delete($run->input_path),
            'corrupt' => Storage::disk('local')->put($run->input_path, str_repeat('X', $run->file_size)),
            default => null,
        };

        $this->deliver();

        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'failed', 'attempts' => 1]);
        $this->assertDatabaseCount('register_import_items', 1);
        $this->assertDatabaseMissing('equipment_repair_archive', ['year' => 2097]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        Storage::disk('local')->assertMissing($run->input_path);
        if ($reason === 'revoke') {
            $this->getJson(route('moonshine.register-import.status', $run->id))->assertForbidden();
            $this->get($this->journalUrl)->assertForbidden();
        }
    }

    public function test_recovery_keeps_live_and_released_jobs_and_only_prunes_unused_copies(): void
    {
        $disk = Storage::fake('local');
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $run = $this->upload();
        $orphan = 'imports/'.Str::uuid().'.xlsx';
        $disk->put($orphan, 'orphan');
        $queue = Queue::connection('database');
        $reserved = $queue->pop('imports');
        $this->travel(2)->days();
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $disk->assertMissing($orphan);
        $disk->assertExists($run->input_path);
        $this->assertDatabaseCount('jobs', 1);
        $reserved->release(30);
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        DB::table('jobs')->delete();
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotSame($run->job_uuid, DB::table('register_import_runs')->sole()->job_uuid);
        $this->deliver();
        $this->assertDatabaseHas('register_import_runs', ['operation_id' => $run->operation_id, 'status' => 'succeeded']);
    }

    public function test_queue_insertion_error_rolls_back_both_records(): void
    {
        Storage::fake('local');
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->withoutExceptionHandling();
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'insert into "jobs"')) {
                throw new RuntimeException('simulated queue failure');
            }
        });

        try {
            $this->upload();
            $this->fail('Queue insertion should fail');
        } catch (RuntimeException $error) {
            $this->assertSame('simulated queue failure', $error->getMessage());
        }
        $this->assertDatabaseCount('register_import_runs', 0);
        $this->assertDatabaseCount('jobs', 0);
        Storage::disk('local')->assertDirectoryEmpty('imports');
    }

    private function upload(int $park = 12, string $mode = 'skip'): stdClass
    {
        config(['queue.equipment_async' => true]);
        $path = Storage::disk('local')->path('secret.xlsx');
        (new RegisterWorkbook('equipment'))->write($path, [
            RegisterWorkbook::EQUIPMENT_MONTHLY_HEADER, ['Январь', '999', $park, 1, 0, 0],
        ]);
        $response = $this->post(route('moonshine.register-import.store', 'equipment'), [
            'workbook' => new UploadedFile($path, 'secret.xlsx', test: true), 'year' => 2097, 'mode' => $mode, 'trigger' => 'automatic',
        ], ['Accept' => 'application/json'])->assertOk();
        $this->journalUrl = $response->json('redirect');

        return DB::table('register_import_runs')->latest('id')->firstOrFail();
    }

    private function deliver(): void
    {
        $job = Queue::connection('database')->pop('imports');
        $this->assertNotNull($job);
        $job->fire();
    }
}
