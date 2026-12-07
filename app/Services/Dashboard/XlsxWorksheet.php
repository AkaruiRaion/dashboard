<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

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

    protected function dateColumns(): array
    {
        return static::DATE_COLUMNS;
    }

    protected function lastColumn(): string
    {
        return static::LAST_COLUMN;
    }

    protected const DATE_COLUMNS = [];

    protected const bool PRESERVE_ROW_NUMBERS = false;

    protected const bool READ_PERCENT_STYLES = false;

    protected const bool READ_CACHED_FORMULAS = false;

    protected const bool REJECT_FORMULAS = false;

    protected const string COLUMNS = '<col min="1" max="2" width="21" customWidth="1"/><col min="3" max="3" width="56" customWidth="1"/><col min="4" max="16" width="25" customWidth="1"/>';

    private const XML = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @return array<int,array<int,string|null>> */
    public function read(string $path, array $skipDataHeaders = []): array
    {
        $zip = $this->openArchive($path);
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $use1904 = in_array($workbook->evaluate('string(//s:workbookPr/@date1904)'), ['1', 'true'], true);
            $sheet = $workbook->query('//s:sheet[@name="'.$this->sheetName().'"]')->item(0);
            if (! $sheet instanceof DOMElement) {
                $this->invalid('В книге отсутствует лист «'.$this->sheetName().'».');
            }
            $id = $sheet->getAttributeNS(self::REL, 'id');
            $target = null;
            foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->query('//*[local-name()="Relationship"]') as $rel) {
                if ($rel->getAttribute('Id') === $id && $rel->getAttribute('Type') === self::REL.'/worksheet' && ! $rel->hasAttribute('TargetMode')) {
                    $target = $rel->getAttribute('Target');
                }
            }
            if (! $target || str_contains($target, '..')) {
                $this->invalid('Некорректная ссылка на лист.');
            }
            $strings = $this->sharedStrings($zip);
            $xml = $this->xml($zip, str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target);
            $percentStyles = static::READ_PERCENT_STYLES ? $this->percentStyles($zip) : [];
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
                        's' => $strings[$raw] ?? $this->invalidSheet("Некорректная строка в ячейке $ref."),
                        'b', 'e' => $this->invalidSheet("Исправьте значение в ячейке $ref."),
                        default => $raw,
                    };
                    if ($value === null && ! $xml->query('s:f', $cell)->length) {
                        continue;
                    }
                    if (! preg_match($cellAddress, $ref, $match)) {
                        $this->invalidSheet("Лишний столбец или неверный адрес ячейки $ref.");
                    }
                    $index = ord($match[1]) - 65;
                    if (array_key_exists($index, $cells)) {
                        $this->invalidSheet("Повторяется ячейка $ref.");
                    }
                    if (in_array($index, $this->dateColumns(), true) && in_array($type, ['', 'n'], true) && is_numeric($value)) {
                        $serial = (float) $value;
                        if ($serial < 0 || $serial > 2958465 || floor($serial) !== $serial || (! $use1904 && $serial === 60.0)) {
                            $this->invalidSheet("Некорректная дата в ячейке $ref.");
                        }
                        $epoch = $use1904 ? '1904-01-01' : ($serial < 60 ? '1899-12-31' : '1899-12-30');
                        $value = (new \DateTimeImmutable($epoch))->modify('+'.(int) $serial.' days')->format('Y-m-d');
                    }
                    if (static::PRESERVE_ROW_NUMBERS && substr($ref, 1) !== (string) $number) {
                        $this->invalidSheet("Адрес ячейки $ref расходится с номером строки.");
                    }
                    if ($xml->query('s:f', $cell)->length) {
                        if (static::REJECT_FORMULAS) {
                            $this->invalidSheet("Замените формулу в ячейке $ref на значение.");
                        }
                        if (static::READ_CACHED_FORMULAS && (! in_array($type, ['', 'n'], true) || ! is_numeric($raw))) {
                            $this->invalidSheet("Пересчитайте формулу в ячейке $ref и сохраните книгу.");
                        }
                        if (! static::READ_CACHED_FORMULAS) {
                            $value = '=формула';
                        }
                    }
                    if (isset($percentStyles[(int) $cell->getAttribute('s')]) && in_array($type, ['', 'n'], true) && is_numeric($value)) {
                        $percentage = (float) $value * 100;
                        if (! is_finite($percentage)) {
                            $this->invalidSheet("Некорректное процентное значение в ячейке $ref.");
                        }
                        $value = json_encode($percentage, JSON_THROW_ON_ERROR);
                    }
                    $cells[$index] = $value;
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
                            $this->invalidSheet("Некорректный номер строки $number.");
                        }
                        $rows[$number] = $cells;
                    } else {
                        $rows[] = $cells;
                    }
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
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
        $xml = '<worksheet xmlns="'.self::XML.'"><cols>'.static::COLUMNS.'</cols><sheetData>';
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
                $xml .= is_string($v) ? '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($v, ENT_XML1, 'UTF-8').'</t></is></c>' : '<c r="'.$ref.'"><v>'.$v.'</v></c>';
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        if (! $zip->close()) {
            throw new \RuntimeException('Не удалось сохранить XLSX.');
        }
    }

    private function invalidSheet(string $message): never
    {
        $this->invalid('Лист «'.$this->sheetName().'». '.$message);
    }

    protected function invalid(string $message): never
    {
        throw ValidationException::withMessages(['workbook' => $message]);
    }
}
