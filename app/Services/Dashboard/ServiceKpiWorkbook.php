<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use ZipArchive;

class ServiceKpiWorkbook extends XlsxWorksheet
{
    public const string SHEET = 'Лист1';

    public const string CODE_HEADER = 'Код показателя';

    protected const bool PRESERVE_ROW_NUMBERS = true;

    protected const bool READ_PERCENT_STYLES = true;

    protected const bool READ_CACHED_FORMULAS = true;

    public function __construct(private readonly ServiceKpiRegister $register) {}

    public function template(int $year, bool $allMonths = false): array
    {
        $table = DB::table('service_kpi_registers');
        $record = (clone $table)->where('year', $year)->first() ?? $table->orderByDesc('year')->first();
        $books = $record ? ServiceKpiRegister::books($record) : [];
        $existing = ! $allMonths && $record && (int) $record->year === $year ? array_merge(...array_column($books, 'months')) : [];
        $months = array_values(array_diff(ServiceKpiRegister::MONTHS, $existing)) ?: ServiceKpiRegister::MONTHS;
        $rows = [[self::CODE_HEADER, 'Наименование', ...$months]];
        $indicators = DB::table('service_kpi_indicators')->whereNull('archived_at')->orderBy('id')->get()->groupBy('group_id');
        foreach (DB::table('service_kpi_groups')->orderBy('id')->get() as $group) {
            if ($members = $indicators->get($group->id)) {
                $rows[] = [$group->name];
                foreach ($members as $row) {
                    $rows[] = [$row->code, $row->name];
                }
            }
        }

        return $rows;
    }

    public function writeTemplate(string $path, int $year): void
    {
        $rows = $this->template($year, allMonths: true);
        $zip = new ZipArchive;
        if (! copy(storage_path('app/excel-templates/service-kpi-project.xlsx'), $path) || $zip->open($path) !== true) {
            throw new RuntimeException('Не удалось открыть шаблон KPI.');
        }

        try {
            $part = 'xl/worksheets/sheet1.xml';
            $xml = $this->xml($zip, $part);
            $data = $xml->query('//s:sheetData')->item(0);
            $merges = $xml->query('//s:mergeCells')->item(0);
            $groupRows = $indicatorRows = [];
            foreach ($xml->query('s:row[position() > 1]', $data) as $row) {
                $key = $row->firstChild->textContent;
                if ($row->childNodes->item(1)->textContent === '') {
                    $groupRows[$key] = $row;
                } else {
                    $indicatorRows[$key] = $row;
                }
            }

            if ($data->childNodes->length !== count($rows)) {
                $xml->query('//s:rowBreaks')->item(0)?->remove();
            }
            $data->replaceChildren($data->firstChild);
            $merges->replaceChildren();
            $lastColumn = chr(64 + count($rows[0]));
            $xml->query('//s:dimension')->item(0)->setAttribute('ref', 'A1:'.$lastColumn.count($rows));
            foreach (array_slice($rows, 1, null, true) as $index => $values) {
                $number = $index + 1;
                if (count($values) === 1) {
                    $row = ($groupRows[$values[0]] ?? reset($groupRows))->cloneNode(true);
                    $merge = $xml->document->createElementNS($data->namespaceURI, 'mergeCell');
                    $merge->setAttribute('ref', "A{$number}:{$lastColumn}{$number}");
                    $merges->appendChild($merge);
                } else {
                    $row = ($indicatorRows[$values[0]] ?? reset($indicatorRows))->cloneNode(true);
                    if ($row->childNodes->item(1)->textContent !== $values[1]) {
                        $row->removeAttribute('ht');
                        $row->removeAttribute('customHeight');
                    }
                }
                $row->setAttribute('r', (string) $number);
                foreach ($row->childNodes as $column => $cell) {
                    $cell->setAttribute('r', chr(65 + $column).$number);
                    if (isset($values[$column])) {
                        $cell->firstChild->firstChild->textContent = $values[$column];
                    }
                }
                $data->appendChild($row);
            }
            if ($merges->hasChildNodes()) {
                $merges->setAttribute('count', (string) $merges->childNodes->length);
            } else {
                $merges->remove();
            }
            if (! $zip->addFromString($part, $xml->document->saveXML())) {
                throw new RuntimeException('Не удалось записать лист KPI.');
            }
        } finally {
            if (! $zip->close()) {
                throw new RuntimeException('Не удалось сохранить шаблон KPI.');
            }
        }
    }

    public function publish(int $year, string $filename, string $path, bool $replace = false, ?int $runId = null): array
    {
        return $this->publishRows($year, $filename, $this->read($path), $replace, $runId);
    }

    public function publishRows(int $year, string $filename, array $rows, bool $replace, ?int $runId = null, ?Closure $recordImport = null, bool $automatic = false): array
    {
        ksort($rows);
        $header = $rows[1] ?? [];
        if (mb_strtolower(trim($header[0] ?? '')) !== mb_strtolower(self::CODE_HEADER)) {
            $this->invalidSheet(self::SHEET, 'В колонке A укажите постоянные коды. Используйте утверждённый шаблон KPI.', 1, 'A1');
        }
        unset($rows[1]);
        $months = [];
        for ($col = 2; $col <= ($header ? max(array_keys($header)) : 0); $col++) {
            $index = array_search(mb_strtolower(trim($header[$col] ?? '')), array_map('mb_strtolower', ServiceKpiRegister::MONTHS), true);
            if ($index === false || in_array(ServiceKpiRegister::MONTHS[$index], $months, true)) {
                $this->invalidSheet(self::SHEET, 'В первой строке с колонки C укажите названия месяцев без повторов и пропусков между колонками.', 1, chr(65 + $col).'1');
            }
            $months[] = ServiceKpiRegister::MONTHS[$index];
        }
        if (! $months) {
            $this->invalidSheet(self::SHEET, 'В заголовке отсутствуют месяцы.', 1, 'C1');
        }
        $groups = $names = $codeRows = [];
        $current = null;
        foreach ($rows as $line => $cells) {
            $number = trim($cells[0] ?? '');
            $name = trim($cells[1] ?? '');
            $data = array_filter($cells, fn ($v, $k): bool => $k >= 2 && trim((string) $v) !== '', ARRAY_FILTER_USE_BOTH);
            if ($number === '' && $name === '' && ! $data) {
                continue;
            }
            if (! $data && (($number === '') !== ($name === ''))) {
                $label = preg_replace('/\s+/u', ' ', $name !== '' ? $name : $number);
                if (preg_match('/^[\d.]+$/u', $label)) {
                    $this->invalidSheet(self::SHEET, "Строка $line: укажите название показателя.", $line);
                }
                if (isset($names[mb_strtolower($label)])) {
                    $this->invalidSheet(self::SHEET, "Строка $line: служба «{$label}» повторяется.", $line);
                }
                $names[mb_strtolower($label)] = true;
                $current = $line;
                $groups[$line] = ['row' => $line, 'name' => $label, 'rows' => []];

                continue;
            }
            $key = strtolower($number);
            if ($current === null || ! preg_match('/\A[A-Za-z0-9_]{1,80}\z/', $number)
                || $name === '' || mb_strlen($name) > 512) {
                $this->invalidSheet(self::SHEET, "Строка $line: проверьте группу, постоянный код и название показателя.", $line);
            }
            if (isset($codeRows[$key])) {
                throw RegisterImportValidationException::at([
                    'workbook' => 'Лист «'.self::SHEET.'». '."Код «{$number}» в ячейке A$line повторяется. Первое вхождение в ячейке A{$codeRows[$key]}.",
                ], [
                    'sheet' => self::SHEET, 'row_number' => $line, 'cell' => 'A'.$line, 'item_key' => $number,
                    'details' => ['group' => $groups[$current]['name'], 'name' => $name],
                ]);
            }
            if ($data && max(array_keys($data)) >= count($months) + 2) {
                $this->invalidSheet(self::SHEET, "Строка $line: значение находится за пределами указанных месяцев.", $line, chr(65 + max(array_keys($data))).$line);
            }
            $codeRows[$key] = $line;
            $values = [];
            foreach ($months as $i => $month) {
                $values[] = $this->percentage($cells[$i + 2] ?? null, $month, $line, chr(67 + $i).$line, $number, $name, $groups[$current]['name']);
            }
            $groups[$current]['rows'][] = ['row' => $line, 'indicator_code' => $number, 'name' => $name, 'values' => $values];
        }
        if (! $groups) {
            $this->invalidSheet(self::SHEET, 'В книге отсутствуют строки служб и показателей.');
        }
        foreach ($groups as $group) {
            if ($group['rows'] === []) {
                $this->invalidSheet(self::SHEET, 'У службы «'.$group['name'].'» отсутствуют строки показателей.', $group['row']);
            }
        }

        return $this->register->append($year, ['file' => $filename, 'sheet' => self::SHEET, 'months' => $months, 'services' => array_values($groups)], $replace, $runId, $recordImport, $automatic);
    }

    protected function invalidSheet(string $name, string $message, ?int $row = null, ?string $cell = null): never
    {
        throw RegisterImportValidationException::onSheet($name, $message, $row, $cell);
    }

    private function percentage(string|int|float|null $raw, string $month, int $line, string $cell, string $code, string $name, string $group): ?float
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $number = str_replace(',', '.', trim(preg_replace('/%$/u', '', $raw)));
        if (! is_numeric($number) || ! is_finite((float) $number) || (float) $number < 0 || (float) $number > 100) {
            throw RegisterImportValidationException::at(['workbook' => "В ячейке $cell ожидается число от 0 до 100%."], [
                'sheet' => self::SHEET, 'row_number' => $line, 'cell' => $cell, 'item_key' => $code,
                'month' => array_search($month, ServiceKpiRegister::MONTHS, true) + 1,
                'details' => ['group' => $group, 'name' => $name],
            ]);
        }

        return (float) $number;
    }
}
