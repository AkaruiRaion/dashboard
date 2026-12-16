<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Closure;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

abstract class XlsxWorksheet
{
    public const string SHEET = '';

    protected const LAST_COLUMN = 'P';

    protected function sheetName(): string
    {
        return static::SHEET;
    }

    protected function readHeader(array $cells): void {}

    protected function dateColumns(): array
    {
        return static::DATE_COLUMNS;
    }

    protected function lastColumn(): string
    {
        return static::LAST_COLUMN;
    }

    protected function columnLayout(): string
    {
        return static::COLUMNS;
    }

    protected const DATE_COLUMNS = [];

    protected const bool PRESERVE_ROW_NUMBERS = false;

    protected const bool READ_PERCENT_STYLES = false;

    protected const bool READ_CACHED_FORMULAS = false;

    protected const bool WRITE_DECIMAL_AMOUNTS = false;

    protected const bool REJECT_FORMULAS = false;

    protected const string COLUMNS = '<col min="1" max="2" width="21" customWidth="1"/><col min="3" max="3" width="56" customWidth="1"/><col min="4" max="16" width="25" customWidth="1"/>';

    private const XML = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @return array<int,array<int,string|null>> */
    public function read(string $path, array $skipDataHeaders = []): array
    {
        [, , $rows] = $this->readWorkbook($path, $skipDataHeaders);

        return $rows;
    }

    /** @return array{string, DOMXPath, array<int, array<int, string|null>>} */
    protected function readWorkbook(string $path, array $skipDataHeaders = [], ?Closure $matchesSheet = null): array
    {
        $zip = $this->openArchive($path);
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $use1904 = in_array($workbook->evaluate('string(//s:workbookPr/@date1904)'), ['1', 'true'], true);
            $targets = [];
            foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->query('//*[local-name()="Relationship"]') as $relationship) {
                if ($relationship->getAttribute('Type') === self::REL.'/worksheet' && ! $relationship->hasAttribute('TargetMode')) {
                    $targets[$relationship->getAttribute('Id')] = $relationship->getAttribute('Target');
                }
            }

            $strings = $this->sharedStrings($zip);
            $selected = null;
            $sheetNames = [];
            foreach ($workbook->query('/s:workbook/s:sheets/s:sheet') as $sheet) {
                $name = $sheet->getAttribute('name');
                if ($matchesSheet === null && $name !== $this->sheetName()) {
                    continue;
                }

                $target = $targets[$sheet->getAttributeNS(self::REL, 'id')] ?? null;
                if (! $target || str_contains($target, '..')) {
                    $this->invalidSheet($name, 'Некорректная ссылка на лист.');
                }
                $xml = $this->xml($zip, str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target);
                $sheetNames[] = '«'.$name.'»';
                if ($matchesSheet !== null && ! $matchesSheet($name, $xml, $strings)) {
                    continue;
                }
                if ($selected !== null) {
                    $this->invalidSheet($name, 'Заголовки шаблона найдены также на листе «'.$selected[0].'». Оставьте один лист для загрузки.');
                }
                $selected = [$name, $xml];
                if ($matchesSheet === null) {
                    break;
                }
            }
            if ($selected === null) {
                if ($matchesSheet === null) {
                    $this->invalid('В книге отсутствует лист «'.$this->sheetName().'».');
                }
                $this->invalid($sheetNames === []
                    ? 'В книге нет листов.'
                    : 'Листы '.implode(', ', $sheetNames).'. Не найдена шапка с заголовками шаблона.');
            }

            [$name, $xml] = $selected;
            $percentStyles = static::READ_PERCENT_STYLES ? $this->percentStyles($zip) : [];

            return [$name, $xml, $this->readRows($xml, $name, $strings, $use1904, $percentStyles, $skipDataHeaders)];
        } finally {
            $zip->close();
        }
    }

    private function readRows(DOMXPath $xml, string $name, array $strings, bool $use1904, array $percentStyles, array $skipDataHeaders): array
    {
        $rows = [];
        $number = 0;
        $skipColumns = [];
        $cellAddress = '/^([A-'.$this->lastColumn().'])[1-9]\d*$/D';
        foreach ($xml->query('//s:sheetData/s:row') as $row) {
            $number = $row->hasAttribute('r') ? (int) $row->getAttribute('r') : $number + 1;
            $cells = [];
            foreach ($xml->query('s:c', $row) as $cell) {
                $ref = $cell->getAttribute('r');
                if ($number > 1 && $skipColumns && preg_match('/^([A-P])[1-9]\d*$/D', $ref, $address) && isset($skipColumns[ord($address[1]) - 65])) {
                    continue;
                }
                $type = $cell->getAttribute('t');
                $raw = $xml->query('s:v', $cell)->item(0)?->textContent;
                $value = match ($type) {
                    'inlineStr' => $this->strings($xml, $cell),
                    's' => $strings[$raw] ?? $this->invalidSheet($name, "Некорректная строка в ячейке $ref.", $number, $ref),
                    'b', 'e' => $this->invalidSheet($name, "Исправьте значение в ячейке $ref.", $number, $ref),
                    default => $raw,
                };
                if ($value === null && ! $xml->query('s:f', $cell)->length) {
                    continue;
                }
                if (! preg_match($cellAddress, $ref, $match)) {
                    $this->invalidSheet($name, "Лишний столбец или неверный адрес ячейки $ref.", $number, $ref);
                }
                $index = ord($match[1]) - 65;
                if (array_key_exists($index, $cells)) {
                    $this->invalidSheet($name, "Повторяется ячейка $ref.", $number, $ref);
                }
                if (in_array($index, $this->dateColumns(), true) && in_array($type, ['', 'n'], true) && is_numeric($value)) {
                    $value = $this->serialDate((float) $value, $use1904, $name, $number, $ref)->format('Y-m-d');
                }
                if (static::PRESERVE_ROW_NUMBERS && substr($ref, 1) !== (string) $number) {
                    $this->invalidSheet($name, "Адрес ячейки $ref расходится с номером строки.", $number, $ref);
                }
                if ($xml->query('s:f', $cell)->length) {
                    if (static::REJECT_FORMULAS) {
                        $this->invalidSheet($name, "Замените формулу в ячейке $ref на значение.");
                    }
                    if (static::READ_CACHED_FORMULAS && (! in_array($type, ['', 'n'], true) || ! is_numeric($raw))) {
                        $this->invalidSheet($name, "Пересчитайте формулу в ячейке $ref и сохраните книгу.");
                    }
                    if (! static::READ_CACHED_FORMULAS) {
                        $value = '=формула';
                    }
                }
                if (isset($percentStyles[(int) $cell->getAttribute('s')]) && in_array($type, ['', 'n'], true) && is_numeric($value)) {
                    $percentage = (float) $value * 100;
                    if (! is_finite($percentage)) {
                        $this->invalidSheet($name, "Некорректное процентное значение в ячейке $ref.");
                    }
                    $value = json_encode($percentage, JSON_THROW_ON_ERROR);
                }
                $cells[$index] = $value;
            }
            if ($number === 1) {
                $this->readHeader($cells);
            }
            if ($number === 1 && $skipDataHeaders) {
                foreach ($cells as $column => $label) {
                    if ($column >= 2 && in_array(mb_strtolower(trim((string) $label)), $skipDataHeaders, true)) {
                        $skipColumns[$column] = true;
                    }
                }
            }
            if ($cells !== []) {
                if (static::PRESERVE_ROW_NUMBERS) {
                    if ($number < 1 || $number > 1048576 || isset($rows[$number])) {
                        $this->invalidSheet($name, "Некорректный номер строки $number.");
                    }
                    $rows[$number] = $cells;
                } else {
                    $rows[] = $cells;
                }
            }
        }

        return $rows;
    }

    protected function serialDate(float $serial, bool $use1904, string $name, int $number, string $ref): \DateTimeImmutable
    {
        if ($serial < 0 || $serial > 2958465 || floor($serial) !== $serial || (! $use1904 && $serial === 60.0)) {
            $this->invalidSheet($name, "Некорректная дата в ячейке $ref.", $number, $ref);
        }
        $epoch = $use1904 ? '1904-01-01' : ($serial < 60 ? '1899-12-31' : '1899-12-30');

        return (new \DateTimeImmutable($epoch))->modify('+'.(int) $serial.' days');
    }

    protected function openArchive(string $path): ZipArchive
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->invalid('Выберите книгу Excel в формате XLSX.');
        }

        return $zip;
    }

    /** @return list<string> */
    protected function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $strings = [];
        $xml = $this->xml($zip, 'xl/sharedStrings.xml');
        foreach ($xml->query('//s:si') as $entry) {
            $strings[] = $this->strings($xml, $entry);
        }

        return $strings;
    }

    /** @return array<int,true> */
    private function percentStyles(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return [];
        }
        $styles = $this->xml($zip, 'xl/styles.xml');
        $formats = [9 => true, 10 => true];
        foreach ($styles->query('//s:numFmts/s:numFmt') as $format) {
            $code = preg_replace('/"[^"]*"|\\\\./', '', $format->getAttribute('formatCode'));
            $formats[(int) $format->getAttribute('numFmtId')] = str_contains($code, '%');
        }
        $percent = [];
        foreach ($styles->query('//s:cellXfs/s:xf') as $index => $style) {
            if ($formats[(int) $style->getAttribute('numFmtId')] ?? false) {
                $percent[$index] = true;
            }
        }

        return $percent;
    }

    protected function strings(DOMXPath $xml, DOMElement $node): string
    {
        $text = '';
        foreach ($xml->query('.//s:t[not(ancestor::s:rPh)]', $node) as $part) {
            $text .= $part->textContent;
        }

        return $text;
    }

    protected function xml(ZipArchive $zip, string $part): DOMXPath
    {
        $stat = $zip->statName($part);
        if (! $stat || $stat['size'] > 16 * 1024 * 1024) {
            $this->invalid('Не удалось прочитать структуру книги XLSX.');
        }
        $bytes = $zip->getFromName($part);
        $doc = new DOMDocument;
        if (! $bytes || ! @$doc->loadXML($bytes, LIBXML_NONET) || $doc->doctype) {
            $this->invalid('Некорректный XML в книге XLSX.');
        }
        $xml = new DOMXPath($doc);
        $xml->registerNamespace('s', self::XML);

        return $xml;
    }

    public function write(string $path, array $rows): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Не удалось создать файл XLSX.');
        }
        $package = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="'.$package.'"><Relationship Id="rId1" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="'.self::XML.'" xmlns:r="'.self::REL.'"><sheets><sheet name="'.htmlspecialchars($this->sheetName(), ENT_XML1, 'UTF-8').'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="'.$package.'"><Relationship Id="rId1" Type="'.self::REL.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $xml = '<worksheet xmlns="'.self::XML.'"><cols>'.$this->columnLayout().'</cols><sheetData>';
        foreach ($rows as $i => $row) {
            $number = $i + 1;
            $xml .= '<row r="'.$number.'">';
            foreach ($row as $col => $v) {
                if ($v === null) {
                    continue;
                }
                $ref = chr(65 + $col).$number;
                if (is_array($v)) {
                    $xml .= '<c r="'.$ref.'"'.($v['value'] === null ? ' t="str"' : '').'><f>'.htmlspecialchars($v['formula'], ENT_XML1, 'UTF-8').'</f><v>'.$v['value'].'</v></c>';

                    continue;
                }
                $decimal = static::WRITE_DECIMAL_AMOUNTS && $col >= 3 && is_numeric($v);
                $xml .= is_string($v) && ! $decimal ? '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($v, ENT_XML1, 'UTF-8').'</t></is></c>' : '<c r="'.$ref.'"><v>'.$v.'</v></c>';
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        if (! $zip->close()) {
            throw new \RuntimeException('Не удалось сохранить XLSX.');
        }
    }

    protected function invalidSheet(string $name, string $message, ?int $row = null, ?string $cell = null): never
    {
        $this->invalid('Лист «'.$this->sheetName().'». '.$message);
    }

    protected function invalid(string $message): never
    {
        throw ValidationException::withMessages(['workbook' => $message]);
    }
}
