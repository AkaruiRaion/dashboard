<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Services\DataEntry\ReportingCalendar;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class MeetingReportWorkbook extends XlsxWorksheet
{
    public const string SHEET = 'Доклады';

    protected const LAST_COLUMN = 'D';

    protected const DATE_COLUMNS = [1];

    protected const bool PRESERVE_ROW_NUMBERS = true;

    protected const bool REJECT_FORMULAS = true;

    protected const string COLUMNS = '<col min="1" max="1" width="22" customWidth="1"/><col min="2" max="2" width="65" customWidth="1"/><col min="3" max="4" width="56" customWidth="1"/>';

    private const DATE_LABEL = 'Дата совещания';

    private const HEADERS = ['Код участника', 'Докладчик', 'Ключевые тезисы', 'Подробный доклад'];

    /** @return list<list<?string>> */
    public function template(): array
    {
        $rows = [[self::DATE_LABEL, null], self::HEADERS];
        foreach (config('meeting_reports.participants') as $key => $participant) {
            $label = $participant['division'].(isset($participant['role']) ? ' / '.$participant['role'] : '');
            $rows[] = [$key, $label, null, null];
        }

        return $rows;
    }

    /** @return array{date:string,cards:array<string,array{theses:?string,full_text:?string}>} */
    public function readReports(string $path): array
    {
        $rows = $this->read($path);
        $dateRow = $rows[1] ?? [];
        if (($dateRow[0] ?? null) !== self::DATE_LABEL || array_diff(array_keys($dateRow), [0, 1]) || ($rows[2] ?? []) !== self::HEADERS) {
            $this->invalid('Сохраните строку даты и заголовки из шаблона «Доклады».');
        }

        $today = now(ReportingCalendar::ZONE)->toDateString();
        $date = Str::trim($dateRow[1] ?? '');
        if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/D', $date)) {
            $date = implode('-', array_reverse(explode('.', $date)));
        }
        if (Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.$today]])->fails()) {
            $this->invalid('Ячейка B1. Укажите дату совещания в формате ДД.ММ.ГГГГ, не позднее сегодняшней даты по Москве.');
        }

        unset($rows[1], $rows[2]);
        $participants = config('meeting_reports.participants');
        $seen = [];
        $cards = [];
        foreach ($rows as $number => $row) {
            if (collect($row)->every(fn (?string $value): bool => Str::trim($value ?? '') === '')) {
                continue;
            }
            $participant = Str::trim($row[0] ?? '');
            if (! isset($participants[$participant])) {
                $this->invalid("Строка $number. Укажите код участника из шаблона.");
            }
            if (isset($seen[$participant])) {
                $this->invalid("Строка $number. Код «{$participant}» уже указан в строке {$seen[$participant]}. Объедините выступления участника.");
            }
            $seen[$participant] = $number;
            $theses = $this->text($row[2] ?? null, 'C'.$number);
            $fullText = $this->text($row[3] ?? null, 'D'.$number);
            if ($theses !== null || $fullText !== null) {
                $cards[$participant] = ['theses' => $theses, 'full_text' => $fullText];
            }
        }

        return ['date' => $date, 'cards' => $cards];
    }

    private function text(?string $value, string $address): ?string
    {
        $text = Str::trim(str_replace(["\r\n", "\r"], "\n", $value ?? ''));
        if (mb_strlen($text) > 32767) {
            $this->invalid("Ячейка $address. Допускается до 32 767 символов.");
        }

        return $text === '' ? null : $text;
    }
}
