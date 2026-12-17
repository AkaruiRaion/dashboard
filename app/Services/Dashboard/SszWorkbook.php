<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use Closure;
use DOMElement;
use DOMXPath;
use Generator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SszWorkbook extends XlsxWorksheet
{
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public const UNITS = ['Цех 1', 'Участок 4', 'Цех 2', 'Цех 5', 'Цех 6', 'Цех 9', 'Цех 10', 'Цех 11', 'Цех 17', 'Цех 18', 'ИЦ', 'ЗМЗ'];

    public const EXCLUDED_UNITS = ['Участок 27', 'Цех 27'];

    public static function excludesUnit(string $name): bool
    {
        return in_array(Division::dashboardName($name), self::EXCLUDED_UNITS, true);
    }

    public const CATEGORIES = ['manufacture' => ['B', 'C'], 'new_parts' => ['D', 'E'], 'repair' => ['F', 'G'],
        'nk38' => ['H', 'I'], 'fan' => ['J', 'K'], 'nk86' => ['L', 'M'], 'otp_make' => ['N', 'O'], 'otp_delivery' => ['P', 'Q']];

    private const HEADERS = [
        'A2' => 'цех', 'B2' => 'изготовление', 'D2' => 'нов.детали', 'F2' => 'рем.пп', 'H2' => 'нк38ст',
        'J2' => 'вентилятор', 'L2' => 'нк86', 'N2' => 'о.т.п.', 'R2' => 'скорно', 'S2' => 'причиныкорректировок',
        'T2' => 'итого', 'Y2' => 'отклоненияотссз',
        'D3' => 'нк1618ст', 'F3' => 'нк1618ст', 'N3' => 'изгот.', 'P3' => 'сдача',
        'T4' => 'п', 'U4' => 'ф',
    ];

    /**
     * @param  array<int, true>  $completed
     * @return Generator<int, array{sheet:string,date:?string,read?:Closure,error?:string}>
     */
    public function days(string $path, array $completed = [], ?Closure $onStart = null): Generator
    {
        $zip = $this->openArchive($path);
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $sheets = $workbook->query('/s:workbook/s:sheets/s:sheet');
            if ($sheets->length === 0) {
                $this->invalid('В книге нет листов.');
            }
            if ($onStart !== null && ! $onStart($sheets->length)) {
                return;
            }
            $targets = [];
            foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->query('//*[local-name()="Relationship"]') as $relationship) {
                if ($relationship->getAttribute('Type') === self::REL.'/worksheet' && ! $relationship->hasAttribute('TargetMode')) {
                    $target = $relationship->getAttribute('Target');
                    if ($target !== '' && ! str_contains($target, '..')) {
                        $targets[$relationship->getAttribute('Id')] = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
                    }
                }
            }
            $strings = $this->sharedStrings($zip);
            foreach ($sheets as $offset => $sheet) {
                $index = $offset + 1;
                if (isset($completed[$index])) {
                    continue;
                }
                $name = $sheet->getAttribute('name');
                $date = null;
                try {
                    $target = $targets[$sheet->getAttributeNS(self::REL, 'id')] ?? $this->invalid('Некорректная ссылка на лист.');
                    $xml = $this->xml($zip, $target);
                    $title = $this->value($xml, $xml->query('//s:sheetData/s:row/s:c[@r="A1"]')->item(0), $strings);
                    $date = $this->date($title);
                    $this->checkSheetDate($date, $name);
                } catch (ValidationException $error) {
                    yield $index => ['sheet' => $name, 'date' => $date, 'error' => $error->getMessage()];

                    continue;
                }

                yield $index => ['sheet' => $name, 'date' => $date, 'read' => fn (): array => $this->readDay($xml, $strings)];
            }
        } finally {
            $zip->close();
        }
    }

    private function date(?string $title): string
    {
        if (! preg_match('/\bза\h+(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})(?=\D|$)/ui', $title ?? '', $match)) {
            $this->invalid('Ячейка A1. Укажите полную отчётную дату в заголовке после слова «за».');
        }
        [, $day, $month, $year] = $match;
        $year = strlen($year) === 2 ? 2000 + (int) $year : (int) $year;
        if ($year < 1000 || ! checkdate((int) $month, (int) $day, $year)) {
            $this->invalid('Ячейка A1. Некорректная отчётная дата.');
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function checkSheetDate(string $date, string $sheet): void
    {
        [$year, $month, $day] = array_map(intval(...), explode('-', $date));
        if (preg_match('/\A(\d{1,2})\.(\d{1,2})(?:\.(\d{4}|\d{2}))?\.?\z/D', trim($sheet), $tab)
            && ((int) $tab[1] !== $day || (int) $tab[2] !== $month
                || (isset($tab[3]) && (int) $tab[3] !== (strlen($tab[3]) === 2 ? $year % 100 : $year)))) {
            $this->invalid('Отчётная дата в A1 расходится с названием листа.');
        }

    }

    /** @return array{rows:list<array>,diagnostic:?string} */
    private function readDay(DOMXPath $xml, array $strings): array
    {
        $cells = [];
        foreach ($xml->query('//s:sheetData/s:row/s:c') as $cell) {
            $ref = $cell->getAttribute('r');
            if (! preg_match('/\A([A-Z])([1-9]\d*)\z/D', $ref, $address) || in_array($address[1], ['V', 'W', 'X'], true)) {
                continue;
            }
            if (isset($cells[$ref]) || $cell->parentNode->getAttribute('r') !== $address[2]) {
                $this->invalid("Ячейка {$ref}. Некорректный адрес или повтор.");
            }
            $cells[$ref] = $cell;
        }
        $value = fn (string $ref): ?string => $this->value($xml, $cells[$ref] ?? null, $strings);
        $headers = self::HEADERS;
        foreach (self::CATEGORIES as [$plan, $fact]) {
            $headers[$plan.'4'] = 'п';
            $headers[$fact.'4'] = 'ф';
        }
        foreach ($headers as $ref => $expected) {
            if (preg_replace('/[\s\p{Pd}]+/u', '', Str::lower($value($ref) ?? '')) !== $expected) {
                $this->invalid("Ячейка {$ref}. Заголовок не соответствует шаблону ССЗ.");
            }
        }
        if (! str_starts_with(preg_replace('/\s+/u', '', Str::lower($value('Z2') ?? '')), 'отклоненияпооун')) {
            $this->invalid('Ячейка Z2. Заголовок не соответствует шаблону ССЗ.');
        }

        $rows = [];
        $remaining = self::UNITS;
        $diagnostic = null;
        for ($line = 5; ; $line++) {
            $label = $value('A'.$line);
            $unit = $this->unit($label ?? '');
            if ($diagnostic === null && self::excludesUnit($unit)) {
                $diagnostic = "Ячейка A{$line}. Подразделение «{$label}» исключено из ССЗ. Строка пропущена.";

                continue;
            }
            $isTotal = $remaining === [];
            if ($isTotal ? $unit !== 'Итого' : ! in_array($unit, $remaining, true)) {
                $expected = $isTotal ? 'Итого' : implode(', ', $remaining);
                $this->invalid("Ячейка A{$line}. Ожидается строка: {$expected}.");
            }
            $remaining = array_diff($remaining, [$unit]);
            $legacyTotal = $isTotal && $diagnostic !== null;
            $fields = [];
            foreach (self::CATEGORIES as $category => [$plan, $fact]) {
                $fields['plan_'.$category] = $legacyTotal ? $this->sum($rows, 'plan_'.$category) : $this->number($xml, $cells[$plan.$line] ?? null, $strings);
                $fields['fact_'.$category] = $legacyTotal ? $this->sum($rows, 'fact_'.$category) : $this->number($xml, $cells[$fact.$line] ?? null, $strings);
            }
            $hasIncompleteRow = $legacyTotal && collect($rows)->contains(fn (array $row): bool => ($row['fields']['plan'] === null) !== ($row['fields']['fact'] === null));
            foreach (['plan' => 'T', 'fact' => 'U'] as $side => $column) {
                if ($legacyTotal) {
                    $fields[$side] = $hasIncompleteRow ? null : $this->sum($rows, $side);

                    continue;
                }
                $cell = $cells[$column.$line] ?? null;
                $hasInputs = collect($fields)->contains(fn (?string $number, string $key): bool => str_starts_with($key, $side.'_') && $number !== null);
                $number = $this->number($xml, $cell, $strings);
                $fields[$side] = ! $hasInputs && $this->formula($xml, $cell) && (float) $number === 0.0 ? null : $number;
            }
            $fields['correction'] = $legacyTotal ? $this->sum($rows, 'correction') : $this->number($xml, $cells['R'.$line] ?? null, $strings, signed: true);
            foreach (['correction_reason' => 'S', 'note' => 'Y', 'oun' => 'Z'] as $field => $column) {
                $text = $value($column.$line);
                if (mb_strlen($text ?? '') > 5000) {
                    $this->invalid("Ячейка {$column}{$line}. Допускается до 5000 символов.");
                }
                $fields[$field] = $text;
            }
            $rows[] = ['line' => $line, 'label' => $label, 'unit' => $unit, 'fields' => $fields, 'is_total' => $isTotal];
            if ($isTotal) {
                break;
            }
        }
        foreach (array_keys($cells) as $ref) {
            if (str_starts_with($ref, 'A') && (int) substr($ref, 1) > $line && $value($ref) !== null) {
                $this->invalid("Ячейка {$ref}. Лишняя строка после итога.");
            }
        }

        return compact('rows', 'diagnostic');
    }

    private function sum(array $rows, string $field): ?string
    {
        $values = array_filter(array_column(array_column($rows, 'fields'), $field), fn (?string $value): bool => $value !== null);
        $total = array_sum(array_map(function (string $value): int {
            [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');

            return ((int) $whole * 10000 + (int) str_pad($fraction, 4, '0')) * (str_starts_with($value, '-') ? -1 : 1);
        }, $values));

        return $values === [] ? null : sprintf('%s%d.%04d', $total < 0 ? '-' : '', intdiv(abs($total), 10000), abs($total) % 10000);
    }

    private function unit(string $value): string
    {
        $unit = Division::dashboardName($value);

        return match (Str::lower($unit)) {
            'иц' => 'ИЦ', 'итого' => 'Итого', default => $unit,
        };
    }

    private function formula(DOMXPath $xml, ?DOMElement $cell): bool
    {
        return $cell !== null && $xml->query('s:f', $cell)->length > 0;
    }

    private function value(DOMXPath $xml, ?DOMElement $cell, array $strings): ?string
    {
        if ($cell === null) {
            return null;
        }
        $ref = $cell->getAttribute('r');
        $raw = $xml->query('s:v', $cell)->item(0)?->textContent;
        $value = match ($cell->getAttribute('t')) {
            'inlineStr' => $this->strings($xml, $cell),
            's' => $strings[$raw] ?? $this->invalid("Ячейка {$ref}. Некорректная текстовая ячейка."),
            'str' => $raw ?? '',
            'b', 'e' => $this->invalid("Ячейка {$ref}. Исправьте значение."),
            default => $raw,
        };
        if ($this->formula($xml, $cell) && $value === null) {
            $this->invalid("Ячейка {$ref}. Пересчитайте формулу и сохраните книгу.");
        }

        return $value === null || Str::trim($value) === '' ? null : Str::trim($value);
    }

    private function number(DOMXPath $xml, ?DOMElement $cell, array $strings, bool $signed = false): ?string
    {
        $value = $this->value($xml, $cell, $strings);
        if ($value === null) {
            return null;
        }
        $value = str_replace(',', '.', $value);
        if (! preg_match($signed ? '/\A-?\d{1,12}(?:\.\d{1,4})?\z/D' : '/\A\d{1,12}(?:\.\d{1,4})?\z/D', $value)) {
            $this->invalid('Ячейка '.$cell->getAttribute('r').'. Ожидается число с точностью до четырёх знаков.');
        }

        return $value;
    }
}
