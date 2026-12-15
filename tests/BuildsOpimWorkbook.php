<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use DOMXPath;
use ZipArchive;

trait BuildsOpimWorkbook
{
    private array $files = [];

    private function original(): string
    {
        $path = base_path('storage/app/excel-templates/ОПиМ.xlsx');
        if (! is_file($path)) {
            $this->markTestSkipped('Для проверки оригинала нужен ОПиМ.xlsx из Excel.');
        }

        return $path;
    }

    private function opimBook(array $gas = [], array $operators = [], ?string $note = "Первая\nВторая", array $replace = [], int $year = 2027): string
    {
        $path = tempnam(storage_path('framework/cache'), 'opim-');
        $this->files[] = $path;
        copy($this->original(), $path);
        $zip = new ZipArchive;
        $zip->open($path);
        foreach (['xl/workbook.xml', 'xl/sharedStrings.xml'] as $name) {
            $zip->addFromString($name, strtr(str_replace('2026', (string) $year, $zip->getFromName($name)), $replace));
        }
        foreach ([1 => $operators, 2 => $gas] as $i => $cells) {
            $name = "xl/worksheets/sheet$i.xml";
            $doc = new DOMDocument;
            $doc->loadXML($zip->getFromName($name));
            $xml = new DOMXPath($doc);
            foreach ($cells as $ref => $value) {
                $cell = $xml->query('//*[local-name()="c" and @r="'.$ref.'"]')->item(0);
                $cell->textContent = '';
                if (is_array($value)) {
                    $cell->setAttribute('t', $value[1] ?? 'n');
                    $cell->appendChild($doc->createElementNS($cell->namespaceURI, 'f', '1+1'));
                    if ($value[0] === null) {
                        continue;
                    }
                    $value = $value[0];
                } else {
                    $cell->setAttribute('t', is_string($value) ? 'str' : 'n');
                }
                $cell->appendChild($doc->createElementNS($cell->namespaceURI, 'v', (string) $value));
            }
            $zip->addFromString($name, strtr($doc->saveXML(), $replace));
            $name = "xl/comments$i.xml";
            $contents = $zip->getFromName($name);
            $ref = $i === 1 ? 'S5' : 'AE6';
            $contents = preg_replace('~<comment ref="'.$ref.'".*?</comment>~s', '', $contents);
            $text = htmlspecialchars($note ?? '', ENT_XML1);
            $insert = $note === null ? '' : '<comment ref="'.$ref.'" authorId="0"><text><t>'.$text.'</t></text></comment>';
            $zip->addFromString($name, strtr(str_replace('</commentList>', $insert.'</commentList>', $contents), $replace));
        }
        $zip->close();

        return $path;
    }

    private function removeOpimBooks(): void
    {
        foreach ($this->files as $path) {
            unlink($path);
        }
    }

    private function cumulativeOpimBook(): string
    {
        $path = $this->opimBook(['D6' => 'Двигатель Этап 3', 'AD6' => 'декабрь 2025', 'AE6' => '01.02.2029'],
            ['B5' => 'Двигатель Этап 3', 'K5' => 10], replace: ['16.10.2026' => '15.12.2026'], year: 2026);
        $zip = new ZipArchive;
        $zip->open($path);
        $strings = new DOMDocument;
        $strings->loadXML($zip->getFromName('xl/sharedStrings.xml'));
        $shared = $strings->getElementsByTagName('si');
        $extraSheets = $extraLinks = $extraTypes = '';
        $relationship = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet';
        foreach ([2028, 2027] as $year) {
            foreach ([2 => '  гтд  рэн ', 1 => 'Независимые операторы '] as $number => $prefix) {
                $id = $year * 2 + $number;
                $part = "sheet$id.xml";
                $doc = new DOMDocument;
                $doc->loadXML($zip->getFromName("xl/worksheets/sheet$number.xml"));
                $xml = new DOMXPath($doc);
                foreach ($xml->query('//*[local-name()="c" and @t="s"]/*[local-name()="v"]') as $value) {
                    $string = $shared->item((int) $value->textContent)->textContent;
                    if (str_contains($string, '2026')) {
                        $value->parentNode->setAttribute('t', 'str');
                        $value->textContent = str_replace('2026', (string) $year, $string);
                    }
                }
                $zip->addFromString("xl/worksheets/$part", $doc->saveXML());
                $zip->addFromString("xl/worksheets/_rels/$part.rels", $zip->getFromName("xl/worksheets/_rels/sheet$number.xml.rels"));
                $extraSheets .= '<sheet name="'.$prefix.$year.'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
                $extraLinks .= '<Relationship Id="rId'.$id.'" Type="'.$relationship.'" Target="worksheets/'.$part.'"/>';
                $extraTypes .= '<Override PartName="/xl/worksheets/'.$part.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            }
        }
        foreach (['xl/workbook.xml' => ['<sheets>', '<sheets>'.$extraSheets],
            'xl/_rels/workbook.xml.rels' => ['</Relationships>', $extraLinks.'</Relationships>'],
            '[Content_Types].xml' => ['</Types>', $extraTypes.'</Types>']] as $name => [$from, $to]) {
            $zip->addFromString($name, str_replace($from, $to, $zip->getFromName($name)));
        }
        $zip->close();

        return $path;
    }
}
