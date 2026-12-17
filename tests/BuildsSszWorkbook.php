<?php

declare(strict_types=1);

namespace Tests;

use ZipArchive;

trait BuildsSszWorkbook
{
    private function padSszBook(string $path, int $bytes): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $entry = 'xl/media/test-padding.bin';
        if ($zip->locateName($entry) !== false) {
            $this->assertTrue($zip->deleteName($entry));
        }
        $this->assertTrue($zip->addFromString($entry, str_repeat('0', $bytes)));
        $this->assertTrue($zip->setCompressionName($entry, ZipArchive::CM_STORE));
        $this->assertTrue($zip->close());
        clearstatcache(true, $path);
    }

    private function sszBook(string $path, array $days, int $year = 2027, bool $legacy = false): void
    {
        copy(base_path('storage/app/excel-templates/ssz-project.xlsx'), $path);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $original = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($legacy) {
            $original = preg_replace_callback('/\b(r="(?:[A-Z]+)?)(\d+)"/', fn (array $ref): string => $ref[1].((int) $ref[2] >= 15 ? (int) $ref[2] + 1 : $ref[2]).'"', $original);
            $original = str_replace('<row r="16"', '<row r="15"><c r="A15"><v>27</v></c></row><row r="16"', $original);
        }
        $workbook = $zip->getFromName('xl/workbook.xml');
        $relationships = $zip->getFromName('xl/_rels/workbook.xml.rels');
        $tabs = '';
        $number = 0;
        foreach ($days as $tab => $cells) {
            $number++;
            $part = "worksheets/ssz-test-{$number}.xml";
            $tabs .= '<sheet name="'.$tab.'" sheetId="'.$number.'" r:id="sszTest'.$number.'"/>';
            $relationships = str_replace('</Relationships>', '<Relationship Id="sszTest'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="'.$part.'"/></Relationships>', $relationships);
            $date = rtrim($tab, '.').'.'.$year;
            $values = ['A1' => 'Отчёт по выполнению суточного задания за '.$date, ...$cells];
            $sheet = $original;
            foreach ($values as $ref => $value) {
                $sheet = preg_replace('/<c r="'.$ref.'"(?: [^>]*)?(?:(?<=\/)\>|(?<!\/)\>.*?<\/c>)/s', '', $sheet);
                if ($value !== null) {
                    $cell = is_string($value) ? '<c r="'.$ref.'" t="inlineStr"><is><t>'.$value.'</t></is></c>' : '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                    $sheet = preg_replace('/(<row r="'.substr($ref, 1).'"[^>]*>)/', '$1'.$cell, $sheet);
                }
            }
            $zip->addFromString('xl/'.$part, $sheet);
        }
        $zip->addFromString('xl/workbook.xml', preg_replace('/<sheets>.*?<\/sheets>/s', '<sheets>'.$tabs.'</sheets>', $workbook));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $relationships);
        $this->assertTrue($zip->close());
    }
}
