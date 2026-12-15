<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\ImportQueue;
use App\Services\Dashboard\ImportSources;
use App\Services\Dashboard\QualityMssqlSync;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class ImportAutomationPage extends Page
{
    private const array DIAGNOSTICS = [
        'checking' => 'Идёт проверка книги',
        'cancelled' => 'Проверка отменена при отключении',
        'verified' => 'Копия проверена без публикации',
        'registered' => 'Копия передана в очередь импорта',
        'unchanged' => 'Для этой версии уже есть попытка',
        'import_pending' => 'Предыдущий импорт ещё не завершён',
        'not_ready' => 'Нет подходящего маркера SHA-256',
        'waiting_for_stability' => 'Нужно повторное наблюдение через интервал опроса',
        'file_changed' => 'При копировании файл изменился',
        'directory_unavailable' => 'Каталог недоступен',
        'file_unavailable' => 'Файл недоступен',
        'too_large' => 'Превышен допустимый размер',
        'invalid_workbook' => 'Повреждённая или неполная книга XLSX',
        'invalid_configuration' => 'Проверьте параметры источника в окружении',
        'technical_error' => 'Техническая ошибка проверки',
    ];

    private const array QUALITY_DIAGNOSTICS = [
        'quality_queued' => 'Ожидает воркера',
        'quality_checking' => 'Выполняется P_GETBRAK',
        'quality_retrying' => 'Ожидается технический повтор',
        'quality_verified' => 'Подключение и выгрузка проверены',
        'quality_received' => 'Проверенный снимок передан в очередь импорта',
        'quality_published' => 'Данные опубликованы',
        'quality_unchanged' => 'Синхронизация завершена без новых редакций',
        'quality_partial' => 'Есть расхождения для сверки',
        'quality_empty' => 'Пустая выгрузка',
    ];

    public function getTitle(): string
    {
        return 'Автоматизация';
    }

    public function getBreadcrumbs(): array
    {
        return [app(DataImportPage::class)->getUrl() => 'Импорт данных', '#' => $this->getTitle()];
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);

        $sources = app(ImportSources::class);
        $queue = app(ImportQueue::class);
        $rows = [];
        foreach (config('import_sources.sources') as $code => $config) {
            $state = $sources->status($code, persist: false);
            $restriction = $sources->environmentRestriction($code);
            $busy = $state['check_job_uuid'] && $queue->hasJob('integrations', $state['check_job_uuid']);
            $diagnostic = $state['diagnostic'];
            $conflict = $state['runs'] && DB::table('register_import_items')
                ->whereIn('run_id', $state['runs'])->where('reason', 'different')->exists();
            $publication = match ($state['result']) {
                'pending' => $state['processing'] ? 'Обрабатывается' : 'Ожидает импорта',
                'partial' => 'Частичный результат',
                'failed' => 'Ошибка',
                'succeeded' => $conflict ? 'Конфликт' : 'Успешно',
                default => 'Нет попыток',
            };
            [$label, $color] = match (true) {
                ! $state['enabled'] => ['Отключён', 'gray'],
                $busy => [$diagnostic === 'checking' ? 'Проверяется' : 'Ожидает проверки', 'info'],
                $state['result'] === 'pending' => [$publication, 'info'],
                $diagnostic === null || $diagnostic === 'cancelled' => ['Ожидает проверки', 'info'],
                in_array($diagnostic, ['waiting_for_stability', 'not_ready', 'file_changed'], true) => ['Файл не готов', 'warning'],
                $diagnostic === 'verified' => ['Книга проверена', 'success'],
                ! in_array($diagnostic, ['registered', 'unchanged', 'import_pending'], true) => ['Ошибка', 'error'],
                $state['result'] === 'failed' => ['Ошибка', 'error'],
                $conflict || $state['result'] === 'partial' => [$publication, 'warning'],
                $diagnostic === 'unchanged' => ['Без изменений', 'success'],
                default => [$publication, 'success'],
            };
            $rows[$code] = [
                ...$state, ...compact('busy', 'restriction', 'label', 'color', 'publication', 'conflict'),
                'name' => RegisterImportJournalPage::DATASETS[$code],
                'message' => $diagnostic ? (self::DIAGNOSTICS[$diagnostic] ?? 'Ошибка проверки') : 'Проверок ещё не было',
                'directory' => preg_match('~^(?:/(?!/)|[A-Za-z]:[/\\\\])[^@?\x00-\x1f]*$~D', (string) $config['directory']) ? $config['directory'] : 'Не задан',
                'filename' => preg_match('~^[^/\\\\:@?\x00-\x1f]+\.xlsx$~iD', (string) $config['filename']) ? $config['filename'] : 'Не задано',
                'year' => $code === 'ssz' ? 'Даты из книги' : ($config['year'] === null ? 'Текущий по Москве' : (int) $config['year']),
                'mode' => $config['mode'] === 'skip' ? 'Пропуск (skip)' : 'Недопустимый режим',
                'ready' => match ($config['ready']) {
                    'rename' => 'Атомарное переименование',
                    'marker' => 'Маркер .ready с SHA-256',
                    default => 'Не задано',
                }.($config['stable'] ? ' · два наблюдения' : ''),
            ];
        }

        $queues = ['integrations', 'imports'];
        $jobs = DB::table(config('queue.connections.database.table'))->whereIn('queue', $queues)
            ->selectRaw('queue, COUNT(*) - COUNT(reserved_at) AS waiting, COUNT(reserved_at) AS reserved_count,
                MIN(CASE WHEN reserved_at IS NULL THEN created_at END) AS oldest')
            ->groupBy('queue')->get()->keyBy('queue');
        $failed = DB::table(config('queue.failed.table'))->whereIn('queue', $queues)
            ->selectRaw('queue, COUNT(*) AS quantity')->groupBy('queue')->pluck('quantity', 'queue');
        $quality = app(QualityMssqlSync::class)->status();
        $quality['message'] ??= self::QUALITY_DIAGNOSTICS[$quality['diagnostic']] ?? 'Проверок ещё не было';
        $today = now(QualityMssqlSync::ZONE);
        $quality['from'] = $today->copy()->startOfYear()->toDateString();
        $quality['to'] = $today->toDateString();

        return [Box::make('Очереди', [
            FlexibleRender::make(view('moonshine.import-automation', [
                ...compact('rows', 'queues', 'jobs', 'failed', 'quality'),
                'pageUrl' => $this->getUrl(),
                'journalUrl' => app(RegisterImportJournalPage::class)->getUrl(),
            ])),
        ])];
    }
}
