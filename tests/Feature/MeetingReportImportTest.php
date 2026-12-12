<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\MeetingReportImportPage;
use App\Services\Dashboard\MeetingReportWorkbook;
use App\Services\DataEntry\EnterpriseCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MeetingReportImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_downloads_the_roster_with_a_blank_meeting_date_and_text_fields(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $response = $this->actingAs($admin, 'moonshine')->get(route('moonshine.meeting-reports.template'))->assertDownload('Doklady.xlsx');
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $rows = app(MeetingReportWorkbook::class)->read($path);
            $this->assertSame(['Дата совещания'], $rows[1]);
            $this->assertSame(['Код участника', 'Докладчик', 'Ключевые тезисы', 'Подробный доклад'], $rows[2]);
            $this->assertSame('quality', $rows[3][0]);
            $this->assertSame(['shop-18', 'Цех 18'], $rows[8]);
            $this->assertCount(count(config('meeting_reports.participants')) + 2, $rows);
        } finally {
            unlink($path);
        }
    }

    public function test_upload_publishes_only_changed_fields_and_keeps_other_cards_and_indicators(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-12-03', 'meeting_reports.participants' => [
            'quality' => ['division' => 'УТК'],
            'shop-18' => ['division' => 'Цех 18', 'ssz' => ['Цех 18']],
            'opim' => ['division' => 'ОПиМ'],
        ]]);
        app(EnterpriseCalendar::class)->save(2026, ['2026-12-02', '2026-12-03', '2026-12-04']);
        $assignment = DataEntryAssignment::factory()->create();
        $assignment->division->update(['name' => 'Цех 18']);
        $admin = MoonshineUser::factory()->create(['name' => 'Администратор', 'division_id' => $assignment->division_id]);
        $this->actingAs($admin, 'moonshine')->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $save = route('moonshine.data-entry.save', $assignment);
        $attendance = ['report_date' => '2026-12-03', 'payload_complete' => 1, 'intent' => 'completed',
            'values' => ['plan' => 10, 'actual' => 8, 'unexcused' => 0]];
        $this->postJson($save, [...$attendance, 'version' => 0])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:15 Europe/Moscow'));
        $body = "Первый абзац.\nВторой абзац <уточнение>.";
        $book = [['shop-18', 'Цех 18', 'Исходные тезисы', $body], ['opim', 'ОПиМ', 'Только тезисы']];
        $state = route('dashboard.changes');
        $before = $this->getJson($state)->json('token');

        $this->upload(46359, $book)->assertSessionHasNoErrors();

        $published = $this->getJson($state)->json('token');
        $this->assertNotSame($before, $published);
        $this->upload('03.12.2026', $book, 'Другое имя.xlsx')->assertSessionHasNoErrors();
        $this->assertSame($published, $this->getJson($state)->json('token'));
        $this->upload('2026-12-03', [['shop-18', 'Цех 18', 'Уточнённые тезисы', " \n "]], 'Исправление.xlsx')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('report_meetings', 1);
        $this->assertDatabaseCount('meeting_report_revisions', 3);
        $this->assertDatabaseHas('meeting_report_revisions', ['theses' => 'Уточнённые тезисы', 'full_text' => null]);

        $url = route('dashboard.reports', ['date' => '2026-12-03']);
        $this->get(route('dashboard.overview', ['period' => 'custom', 'from' => '2026-12-02', 'to' => '2026-12-03']))
            ->assertInertia(fn (Page $page) => $page->where('reportsOverview', [
                'expected' => 3, 'published' => 2, 'date' => '2026-12-03', 'url' => $url,
            ])->missing('cards'));
        $this->get(route('dashboard.overview'))->assertInertia(fn (Page $page) => $page->where('reportsOverview', [
            'expected' => 3, 'published' => 0, 'date' => '2026-12-04',
            'url' => route('dashboard.reports', ['date' => '2026-12-04']),
        ]));

        $this->get($url)->assertInertia(fn (Page $page) => $page->where('publishedMeetingDates', ['2026-12-03'])
            ->where('coverage.expected', 3)->where('coverage.published', 2)->where('coverage.rows.1.publisher', 'Администратор')
            ->where('cards.0.theses', null)->where('cards.0.fullText', null)
            ->where('cards.1.theses', 'Уточнённые тезисы')->where('cards.1.fullText', $body)
            ->where('cards.1.thesesSource.file', 'Исправление.xlsx')->where('cards.1.fullTextSource.file', 'Доклады.xlsx')
            ->where('cards.1.attendance.fact', 8)->where('cards.2.theses', 'Только тезисы')
            ->where('cards.2.fullText', null)->where('cards.2.attendance.status', 'no_data'));

        $attendance['values']['actual'] = 9;
        $this->postJson($save, [...$attendance, 'version' => 1])->assertOk();
        $this->get($url)->assertInertia(fn (Page $page) => $page->where('cards.1.attendance.fact', 9)
            ->where('cards.1.theses', 'Уточнённые тезисы')->where('cards.1.fullText', $body));
        $this->get(app(MeetingReportImportPage::class)->getUrl())
            ->assertOk()->assertSeeText('Журнал редакций')->assertSeeText('Исправление.xlsx');
    }

    #[TestWith(['2026-12-05', [['shop-18', 'Цех 18', 'Текст']], 'Ячейка B1'])]
    #[TestWith(['31.11.2026', [['shop-18', 'Цех 18', 'Текст']], 'Ячейка B1'])]
    #[TestWith(['2026-12-03', [['shop-18', 'Цех 18', 'Текст'], ['unknown', '', 'Текст']], 'Строка 4'])]
    #[TestWith(['2026-12-03', [['shop-18', 'Цех 18', 'Текст'], ['shop-18', '', 'Ещё текст']], 'Объедините выступления участника'])]
    #[TestWith(['2026-12-03', [['shop-18', 'Цех 18', ['formula' => '1+1', 'value' => 2]]], 'формулу в ячейке C3'])]
    public function test_invalid_workbook_publishes_no_part_of_the_meeting(string $date, array $rows, string $message): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $response = $this->upload($date, $rows);

        $response->assertSessionHasErrors(['workbook']);
        $this->assertStringContainsString($message, session('errors')->first('workbook'));
        $this->assertDatabaseEmpty('report_meetings');
        $this->assertDatabaseEmpty('meeting_report_revisions');
    }

    public function test_empty_text_columns_do_not_create_a_meeting_or_revision(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->upload('2026-12-03', [['', '', '', ''], ['shop-18', 'Цех 18', ' ', null]])->assertSessionHasNoErrors();

        $this->assertDatabaseEmpty('report_meetings');
        $this->assertDatabaseEmpty('meeting_report_revisions');
    }

    public function test_publication_returns_to_the_journal_filtered_to_the_meeting(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $page = app(MeetingReportImportPage::class)->getUrl();
        $this->upload('2026-12-02', [['shop-18', 'Цех 18', 'Тезисы']], 'Другое совещание.xlsx');

        $response = $this->upload('2026-12-03', [['shop-18', 'Цех 18', 'Тезисы']], 'Совещание.xlsx');

        $response->assertRedirect($page.'?date=2026-12-03');
        $this->get($page.'?date=2026-12-03')->assertSeeText('Опубликовано карточек: 1')
            ->assertSeeText('Совещание.xlsx')->assertDontSeeText('Другое совещание.xlsx')
            ->assertSee(route('dashboard.reports', ['date' => '2026-12-03']));
        $this->get($page.'?date=2026-12-04')->assertSeeText('За указанную дату редакций нет.');
    }

    public function test_empty_journal_page_links_back_to_revisions_for_the_selected_date(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload('2026-12-03', [['shop-18', 'Цех 18', 'Тезисы']])->assertSessionHasNoErrors();
        $page = app(MeetingReportImportPage::class)->getUrl();

        $this->get($page.'?date=2026-12-03&revisions=2')
            ->assertSeeText('На этой странице редакций нет.')
            ->assertSee('href="'.e($page.'?date=2026-12-03&revisions=1').'"', escape: false);
    }

    public function test_xhr_upload_preserves_the_publication_summary_for_the_journal_page(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $url = app(MeetingReportImportPage::class)->getUrl().'?date=2026-12-03';

        $this->withHeader('Accept', 'application/json')->upload('2026-12-03', [['shop-18', 'Цех 18', 'Тезисы']])
            ->assertOk()->assertJsonPath('redirect', $url);

        $this->get($url, ['Accept' => 'text/html'])->assertOk()
            ->assertSeeText('Опубликовано карточек: 1')
            ->assertSee('href="#meeting-report-history"', escape: false);
    }

    public function test_only_admins_can_import_and_text_revisions_are_invisible_to_viewers_without_all_grants(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $division = DataEntryAssignment::factory()->create()->division;
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        DB::table('dashboard_section_grants')->insert([
            ['division_id' => $division->id, 'section' => 'attendance'],
            ['division_id' => $division->id, 'section' => 'ssz'],
        ]);
        $this->actingAs($moderator, 'moonshine');
        $this->get(route('moonshine.meeting-reports.template'))->assertForbidden();
        $this->get(app(MeetingReportImportPage::class)->getUrl())->assertForbidden();
        $this->post(route('moonshine.meeting-reports.store'))->assertForbidden();
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('reports', false)->json('token');

        $this->actingAs($admin, 'moonshine');
        $this->upload('2026-12-03', [['shop-18', 'Цех 18', null, 'Полный текст']])->assertSessionHasNoErrors();

        $this->actingAs($moderator, 'moonshine')->getJson(route('dashboard.changes'))->assertJsonPath('token', $token);
        $this->get(route('dashboard.reports', ['date' => '2026-12-03']))->assertRedirect(route('dashboard.overview'));
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'reports']);
        $this->get(route('dashboard.reports', ['date' => '2026-12-03', 'division' => 'Цех 18']))
            ->assertInertia(fn (Page $page) => $page->where('cards.0.theses', null)->where('cards.0.fullText', 'Полный текст'));
        $this->post(route('moonshine.meeting-reports.store'))->assertForbidden();
    }

    /** @param list<array> $cards */
    private function upload(string|int $date, array $cards, string $filename = 'Доклады.xlsx'): TestResponse
    {
        $workbook = app(MeetingReportWorkbook::class);
        [$dateRow, $headers] = $workbook->template();
        $dateRow[1] = $date;
        $path = tempnam(storage_path('framework/cache'), 'reports-test-');
        try {
            $workbook->write($path, [$dateRow, $headers, ...$cards]);

            return $this->post(route('moonshine.meeting-reports.store'), [
                'workbook' => new UploadedFile($path, $filename, test: true),
            ]);
        } finally {
            unlink($path);
        }
    }
}
