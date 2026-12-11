<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use DOMXPath;
use Illuminate\Support\Str;

class RegisterWorkbook extends XlsxWorksheet
{
    public const NAMES = ['emergency' => 'Аварийные задания', 'equipment' => 'Оборудование', 'map' => 'Карта'];

    public const FIELDS = [
        'emergency' => ['number' => 'Номер АЗ', 'issue_date' => 'Дата выдачи', 'recipient' => 'Адресат', 'summary' => 'Краткое поручение', 'description' => 'Полное поручение', 'owner' => 'Ответственный', 'due_date' => 'Срок', 'source' => 'Основание', 'initial_state' => 'Исходное состояние',
            'reason' => 'Причина', 'due_text' => 'Текст срочности', 'provided_division' => 'Обеспечиваемое подразделение', 'object' => 'Объект', 'preliminary' => 'Предварительное (0/1)', 'positions_text' => 'Позиции задания'],
        'equipment' => ['year' => 'Год', 'month' => 'Месяц', 'unit' => 'Код цеха', 'unit_label' => 'Название цеха', 'park' => 'Парк', 'plan' => 'План ППР', 'fact' => 'Факт ППР', 'unplanned' => 'Внеплановые ремонты', 'snapshot' => 'Дата среза'],
        'map' => ['engine' => 'Двигатель', 'place' => 'Место', 'runtime' => 'Наработка', 'area' => 'Область просмотра', 'region' => 'Страна / регион', 'city' => 'Город', 'address' => 'Адрес', 'operator' => 'Организация'],
    ];

    public const array EQUIPMENT_MONTHLY_HEADER = [
        'Месяц',
        'Цех',
        'Кол-во оборудования в цехе всего',
        'Кол-во оборудования в плановом ремонте (План)',
        'Фактически выполнено плановых ремонтов',
        'Кол-во оборудования на вне плановом ремонте',
    ];

    private const array MONTHS = [
        'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
        'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
    ];

    protected const bool PRESERVE_ROW_NUMBERS = true;

    protected const LAST_COLUMN = 'Z';

    public static function fields(string $dataset): array
    {
        return self::FIELDS[$dataset];
    }

    public function __construct(private readonly string $dataset) {}

    /** @return array{sheet: string, rows: array<int, array<int, string|null>>} */
    public function readEquipment(string $path, ?int $year): array
    {
        $legacyHeader = array_values(self::fields('equipment'));
        [$sheet, $xml, $rows] = $this->readWorkbook($path, matchesSheet: function (string $name, DOMXPath $xml, array $strings) use ($legacyHeader): bool {
            foreach ($xml->query('//s:sheetData/s:row') as $row) {
                $header = [];
                foreach ($xml->query('s:c[@t="s" or @t="inlineStr" or @t="str"][not(s:f)]', $row) as $cell) {
                    $value = $xml->query('s:v', $cell)->item(0)?->textContent;
                    $text = match ($cell->getAttribute('t')) {
                        's' => $strings[$value] ?? '',
                        'inlineStr' => $this->strings($xml, $cell),
                        default => $value ?? '',
                    };
                    if (preg_match('/^([A-Z])[1-9]\d*$/D', $cell->getAttribute('r'), $address)) {
                        $header[ord($address[1]) - 65] = Str::trim($text);
                    }
                }
                if ($header == self::EQUIPMENT_MONTHLY_HEADER || ($name === $this->sheetName() && $header == $legacyHeader)) {
                    return true;
                }
            }

            return false;
        });

        foreach ($rows as $line => $cells) {
            $cells = array_map(fn (?string $value): string => Str::trim($value ?? ''), $cells);
            if ($cells == self::EQUIPMENT_MONTHLY_HEADER || ($sheet === $this->sheetName() && $cells == $legacyHeader)) {
                $headerLine = $line;
                $monthly = $cells == self::EQUIPMENT_MONTHLY_HEADER;
                break;
            }
        }
        if (! isset($headerLine)) {
            $this->invalidSheet($sheet, 'Некорректная шапка. Сохраните заголовки шаблона.');
        }
        $data = array_filter($rows, fn (int $line): bool => $line > $headerLine, ARRAY_FILTER_USE_KEY);
        $normalized = [1 => $legacyHeader];
        if ($monthly && $year === null) {
            throw EquipmentImportValidationException::at(
                ['year' => 'Выберите отчётный год для книги ОГМех.'],
                ['sheet' => $sheet],
            );
        }
        $merges = $monthly ? $this->monthMerges($xml) : [];
        $placeholders = $filledBlocks = [];
        ksort($data);
        foreach ($data as $line => $cells) {
            $cells = array_filter(array_map(fn (?string $value): string => Str::trim($value ?? ''), $cells), fn (string $value): bool => $value !== '');
            if ($cells === []) {
                continue;
            }
            if (! $monthly) {
                $normalized[$line] = $cells;

                continue;
            }
            if (max(array_keys($cells)) >= count(self::EQUIPMENT_MONTHLY_HEADER)) {
                $this->invalidSheet($sheet, "Строка $line. Лишние столбцы после F.", $line);
            }

            while ($merges !== [] && $merges[array_key_first($merges)] < $line) {
                unset($merges[array_key_first($merges)]);
            }
            $anchor = array_key_first($merges);
            $anchor = $anchor !== null && $anchor <= $line ? $anchor : null;
            $monthName = $anchor === null ? ($cells[0] ?? '') : ($rows[$anchor][0] ?? '');
            $month = array_search(mb_strtolower(Str::trim($monthName)), self::MONTHS, true);
            if ($month === false) {
                $this->invalidSheet($sheet, "Ячейка A$line. Укажите название месяца на русском языке.", $line, "A$line");
            }
            if ($anchor !== null) {
                if (array_intersect_key($cells, [2 => true, 3 => true, 4 => true, 5 => true])) {
                    $filledBlocks[$anchor] = true;
                } else {
                    $placeholders[$line] = $anchor;
                }
            }
            $normalized[$line] = [(string) $year, (string) ($month + 1), $cells[1] ?? null, null,
                $cells[2] ?? null, $cells[3] ?? null, $cells[4] ?? null, $cells[5] ?? null];
        }
        foreach (array_diff($placeholders, array_keys($filledBlocks)) as $line => $anchor) {
            unset($normalized[$line]);
        }

        return ['sheet' => $sheet, 'rows' => $normalized];
    }

    protected function invalidSheet(string $name, string $message, ?int $row = null, ?string $cell = null): never
    {
        if ($this->dataset !== 'equipment') {
            parent::invalidSheet($name, $message, $row, $cell);
        }

        throw EquipmentImportValidationException::at(['workbook' => 'Лист «'.$name.'». '.$message], [
            'sheet' => $name, 'row_number' => $row >= 1 && $row <= 1048576 ? $row : null,
            'cell' => $cell !== null && preg_match('/\A[A-Z]{1,3}[1-9][0-9]{0,6}\z/', $cell) ? $cell : null,
        ]);
    }

    /** @return array<int, int> */
    private function monthMerges(DOMXPath $xml): array
    {
        $merges = [];
        foreach ($xml->query('/s:worksheet/s:mergeCells/s:mergeCell') as $merge) {
            if (preg_match('/^A([1-9]\d*):A([1-9]\d*)$/D', $merge->getAttribute('ref'), $address)) {
                $merges[(int) $address[1]] = (int) $address[2];
            }
        }
        ksort($merges);

        return $merges;
    }

    protected function sheetName(): string
    {
        return self::NAMES[$this->dataset];
    }

    protected function lastColumn(): string
    {
        return $this->dataset === 'map' ? chr(64 + count(self::fields('map'))) : parent::lastColumn();
    }

    protected function columnLayout(): string
    {
        if ($this->dataset !== 'equipment') {
            return parent::columnLayout();
        }

        return '<col min="1" max="2" width="17" customWidth="1"/>'
            .'<col min="3" max="3" width="39" customWidth="1"/>'
            .'<col min="4" max="6" width="55" customWidth="1"/>';
    }

    protected function dateColumns(): array
    {
        return match ($this->dataset) {
            'emergency' => [1, 6], 'equipment' => [8], default => [],
        };
    }
}
