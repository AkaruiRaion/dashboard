<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ImportSelectorArchive extends Command
{
    protected $signature = 'dashboard:import-selector-archive';

    protected $description = 'Перенести и проверить архив из утверждённого HTML-макета';

    public function handle(): int
    {
        $path = base_path('dashboard_v3_6.html');
        $file = new \SplFileObject($path);
        $archive = null;
        foreach ($file as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'const ASR_ARCHIVE = ')) {
                $archive = json_decode(rtrim(substr($line, strlen('const ASR_ARCHIVE = ')), ';'), true, flags: JSON_THROW_ON_ERROR);
                break;
            }
        }
        if (! isset($archive['metadata'], $archive['selectors'])) {
            $this->error('В макете отсутствует ASR_ARCHIVE.');

            return self::FAILURE;
        }
        $encode = static fn (array $row): string => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $meetings = $reports = $facts = [];
        foreach ($archive['selectors'] as $i => $meeting) {
            $meetings[] = ['id' => $meeting['selector_id'], 'selector_date' => $meeting['selector_date'], 'position' => $i,
                'payload' => $encode(Arr::except($meeting, 'reports'))];
            foreach ($meeting['reports'] as $j => $report) {
                $reports[] = ['id' => $report['report_id'], 'selector_id' => $meeting['selector_id'], 'position' => $j,
                    'formal' => (int) $report['is_formal_report'], 'payload' => $encode(Arr::except($report, 'facts'))];
                foreach ($report['facts'] as $k => $fact) {
                    $facts[] = ['id' => $fact['fact_id'], 'report_id' => $report['report_id'], 'position' => $k,
                        'topic' => $fact['topic'], 'payload' => $encode($fact)];
                }
            }
        }
        if ([count($meetings), count($reports), count($facts)] !== [9, 755, 1046]) {
            throw new RuntimeException('Состав архива отличается от утверждённой версии v3.6.');
        }
        DB::transaction(function () use ($archive, $encode, $meetings, $reports, $facts): void {
            foreach ([
                'selector_archives' => [['id' => 'v3.6', 'metadata' => $encode($archive['metadata'])]],
                'selector_meetings' => $meetings, 'selector_reports' => $reports, 'selector_facts' => $facts,
            ] as $table => $rows) {
                if (! DB::table($table)->exists()) {
                    foreach (array_chunk($rows, 50) as $batch) {
                        DB::table($table)->insert($batch);
                    }
                }
                $saved = DB::table($table)->get()->keyBy('id');
                if ($saved->count() !== count($rows)) {
                    throw new RuntimeException("Не совпало количество записей в $table.");
                }
                foreach ($rows as $row) {
                    $record = $saved->get($row['id']);
                    foreach ($row as $key => $value) {
                        if ($record === null || (string) $record->$key !== (string) $value) {
                            throw new RuntimeException("Расхождение архива: $table / {$row['id']} / $key.");
                        }
                    }
                }
            }
        });
        $this->info('Проверены 9 селекторов, 755 записей докладов и 1046 фактов.');

        return self::SUCCESS;
    }
}
