<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMElement;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class OpimOriginalWorkbook extends XlsxWorksheet
{
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const GAZPROM = [
        'number' => 'A', 'engine' => 'D', 'type' => 'C', 'principal' => 'E', 'repairType' => 'F', 'release' => 'I', 'arrival' => 'J',
        'status' => 'K', 'delivery' => 'L', 'spec' => 'M', 'base' => 'Q', 'vat' => 'R', 'advance' => 'U', 'plan' => 'AD', 'fact' => 'AE', 'invoice' => 'AQ',
    ];

    private const OPERATORS = [
        'number' => 'A', 'engine' => 'B', 'customer' => 'C', 'subject' => 'D', 'arrival' => 'G', 'status' => 'H', 'contract' => 'I',
        'base' => 'K', 'vat' => 'L', 'advance' => 'M', 'plan' => 'R', 'fact' => 'S', 'invoice' => 'AA',
    ];

    private string $name;

    private bool $use1904;

    private array $formats = [];

    private array $merges = [];

    public function __construct(private readonly string $kind = '', private readonly int $year = 0)
    {
        $this->name = isset(OpimRegister::SOURCES[$kind]) ? OpimRegister::SOURCES[$kind].' '.$year : '';
    }

    /** @return array<int,array<string,list<string>>> Names grouped by year and kind, including ambiguous matches. */
    public static function availableSheets(string $path): array
    {
        $reader = new self;
        $zip = $reader->openArchive($path);
        try {
            $sheets = [];
            foreach ($reader->annualSheets($reader->xml($zip, 'xl/workbook.xml')) as [$year, $kind, $name]) {
                $sheets[$year][$kind][] = $name;
            }
            ksort($sheets);

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    /** @return array{sheet:string,asOf:string,blocks:list<string>,rows:array<int,array>,locations:array<int,array>} */
    public function positions(string $path): array
    {
        $zip = $this->openArchive($path);
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $this->use1904 = in_array($workbook->evaluate('string(//s:workbookPr/@date1904)'), ['1', 'true'], true);
            $part = $this->worksheet($zip, $workbook);
            $xml = $this->xml($zip, $part);
            $this->formats = $this->formats($zip);
            $this->merges = [];
            foreach ($xml->query('//s:mergeCell') as $merge) {
                [$start,$end] = explode(':', $merge->getAttribute('ref')) + [1 => ''];
                $this->merges[$start] = $end;
            }
            $notes = $this->notes($zip, $part, $xml);

            return $this->parse($xml, $this->sharedStrings($zip), $notes);
        } finally {
            $zip->close();
        }
    }

    private function worksheet(ZipArchive $zip, DOMXPath $book): string
    {
        $this->name = OpimRegister::SOURCES[$this->kind].' '.$this->year;
        $id = null;
        foreach ($this->annualSheets($book) as [$year, $kind, $name, $relationship]) {
            if ($year !== $this->year || $kind !== $this->kind) {
                continue;
            }
            if ($id !== null) {
                $this->fail('Повторяется лист выбранного года.');
            }
            $id = $relationship;
            $this->name = $name;
        }
        foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->query('//*[local-name()="Relationship"]') as $link) {
            if ($link->getAttribute('Id') === $id && $link->getAttribute('Type') === self::REL.'/worksheet' && ! $link->hasAttribute('TargetMode')) {
                $target = $link->getAttribute('Target');
                if (preg_match('~^(?:/xl/)?worksheets/[\w.-]+\.xml$~D', $target)) {
                    return str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
                }
            }
        }
        $this->fail('Не найден лист выбранного года.');
    }

    /** @return iterable<array{int,string,string,string}> */
    private function annualSheets(DOMXPath $book): iterable
    {
        $kinds = array_flip(array_map($this->normalize(...), OpimRegister::SOURCES));
        foreach ($book->query('/s:workbook/s:sheets/s:sheet') as $sheet) {
            $name = $sheet->getAttribute('name');
            if (preg_match('/^(.+) (\d{4})$/D', $this->normalize($name), $parts) && isset($kinds[$parts[1]])) {
                yield [(int) $parts[2], $kinds[$parts[1]], $name, $sheet->getAttributeNS(self::REL, 'id')];
            }
        }
    }

    /** @return array<string,string> */
    private function notes(ZipArchive $zip, string $part, DOMXPath $sheet): array
    {
        $rels = dirname($part).'/_rels/'.basename($part).'.rels';
        $target = null;
        $error = 'Не удалось надёжно прочитать примечания XLSX. Пересохраните книгу в Excel.';
        if ($zip->locateName($rels) !== false) {
            $links = $this->xml($zip, $rels);
            $links->registerNamespace('p', 'http://schemas.openxmlformats.org/package/2006/relationships');
            if (! $links->query('/p:Relationships')->length) {
                $this->fail($error);
            }
            foreach ($links->query('/p:Relationships/*') as $link) {
                $type = $link->getAttribute('Type');
                $path = $link->getAttribute('Target');
                if ($link->localName !== 'Relationship' || ! $link->getAttribute('Id')) {
                    $this->fail($error);
                }
                if ($type !== self::REL.'/comments') {
                    if (str_contains(strtolower($type.$path), 'comment') || ! $type || ! $path) {
                        $this->fail($error);
                    }

                    continue;
                }
                if ($target || $link->hasAttribute('TargetMode') || ! preg_match('~^(?:\.\./|/xl/)([\w./-]+\.xml)$~D', $path, $matches) || str_contains($matches[1], '..')) {
                    $this->fail($error);
                }
                $target = 'xl/'.$matches[1];
            }
        }
        if (! $target) {
            if ($sheet->query('//s:legacyDrawing')->length) {
                $this->fail($error);
            }

            return [];
        }
        try {
            $xml = $this->xml($zip, $target);
        } catch (ValidationException) {
            $this->fail($error);
        }
        if ($xml->query('/s:comments/s:commentList')->length !== 1 || $xml->query('//s:comment')->length !== $xml->query('/s:comments/s:commentList/s:comment')->length) {
            $this->fail($error);
        }
        $notes = [];
        foreach ($xml->query('/s:comments/s:commentList/*') as $comment) {
            $ref = $comment->getAttribute('ref');
            if (! preg_match('/^[A-Z]{1,3}[1-9]\d*$/D', $ref) || isset($notes[$ref]) || ! $xml->query('self::s:comment/s:text//s:t', $comment)->length) {
                $this->fail($error);
            }
            $notes[$ref] = trim(str_replace(["\r\n", "\r"], "\n", $this->strings($xml, $comment)));
        }

        return $notes;
    }

    private function formats(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return [];
        }
        $xml = $this->xml($zip, 'xl/styles.xml');
        $codes = [17 => 'mmm-yy'];
        foreach ($xml->query('//s:numFmt') as $format) {
            $codes[$format->getAttribute('numFmtId')] = $format->getAttribute('formatCode');
        }
        $formats = [];
        foreach ($xml->query('//s:cellXfs/s:xf') as $index => $style) {
            $formats[$index] = $codes[$style->getAttribute('numFmtId')] ?? '';
        }

        return $formats;
    }

    private function normalize(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    }

    protected function invalidSheet(string $name, string $message, ?int $row = null, ?string $cell = null): never
    {
        $error = RegisterImportValidationException::onSheet($name, $message, $row, $cell);
        $error->location['reason'] = 'validation';
        throw $error;
    }

    private function fail(string $message, ?int $line = null, ?string $column = null, bool $position = false): never
    {
        $ref = $column ? $column.$line : null;
        if ($position) {
            $this->invalidSheet($this->name, "$ref. $message", $line, $ref);
        }
        throw RegisterImportValidationException::onSheet($this->name, ($ref ? "$ref. " : '').$message, $line, $ref);
    }

    /** @return array{array<string,string>,array<string,string>,array<string,string>,array<string,true>} */
    private function cells(DOMXPath $xml, DOMElement $row, int $line, array $strings): array
    {
        $cells = $styles = $formulas = $errors = [];
        foreach ($xml->query('s:c', $row) as $cell) {
            $ref = $cell->getAttribute('r');
            if (! preg_match('/^([A-Z]{1,3})'.$line.'$/D', $ref, $match) || isset($cells[$match[1]])) {
                $this->fail("Неверный или повторный адрес $ref.", $line);
            }
            $col = $match[1];
            $type = $cell->getAttribute('t');
            $raw = $xml->query('s:v', $cell)->item(0)?->textContent;
            $value = match ($type) {
                'inlineStr' => $this->strings($xml, $cell),
                's' => $strings[$raw] ?? null,
                'b', 'e' => null,
                default => $raw,
            };
            if ($formula = $xml->query('s:f', $cell)->item(0)) {
                $formulas[$col] = $formula->textContent;
            }
            if (($formula && trim((string) $value) === '') || ($value === null && in_array($type, ['b', 'e', 's'], true))) {
                $errors[$col] = true;
                $value = '#ERROR';
            }
            if (trim((string) $value) !== '') {
                $cells[$col] = trim($value);
                if (in_array($type, ['', 'n'], true) && is_numeric($value)) {
                    $styles[$col] = $this->formats[$cell->getAttribute('s')] ?? '';
                }
            }
        }

        return [$cells, $styles, $formulas, $errors];
    }

    private function parse(DOMXPath $xml, array $strings, array $notes): array
    {
        $gas = $this->kind === 'gazprom';
        $columns = $gas ? self::GAZPROM : self::OPERATORS;
        $engine = $columns['engine'];
        $rows = $locations = $blocks = $titles = [];
        $group = $customer = $contract = '';
        $groupLine = $contractLine = null;
        $pending = $currency = null;
        $summary = false;
        $merged = [];
        $previous = 0;
        foreach ($xml->query('/s:worksheet/s:sheetData/s:row') as $row) {
            $line = (int) $row->getAttribute('r');
            if ($line <= $previous || $line > 1048576) {
                $this->fail("Нарушена нумерация строк у строки $line.");
            }
            $previous = $line;
            [$cells, $styles, $formulas, $errors] = $this->cells($xml, $row, $line, $strings);
            if (! $cells) {
                continue;
            }
            $label = $cells[$engine] ?? '';
            if ($this->normalize($label) === 'двигатели') {
                if ($pending) {
                    $this->fail('Пропущена нижняя строка шапки.', $line, $engine);
                }
                $pending = $this->header($cells, $gas, $line);
                $summary = false;

                continue;
            }
            if ($pending) {
                if ($this->normalize($cells[$columns['plan']] ?? '') !== 'план' || $this->normalize($cells[$columns['fact']] ?? '') !== 'факт'
                    || ($gas && $this->normalize($cells['F'] ?? '') !== 'вид ремонта')) {
                    $this->fail('Проверьте нижний уровень шапки, план и факт.', $line, $columns['plan']);
                }
                if ($currency !== $pending) {
                    $blocks[] = $currency = $pending;
                    $group = $customer = $contract = '';
                    $groupLine = $contractLine = null;
                    $merged = [];
                }
                $pending = null;

                continue;
            }
            if (! $currency) {
                $titles[] = implode(' ', $cells);

                continue;
            }
            if ($summary || ($gas && $label === '' && (str_starts_with($this->normalize($cells['M'] ?? ''), 'реализация, отгрузка') || str_contains($this->normalize($cells['C'] ?? ''), 'организация') && isset($cells['E'],$cells['G'])))) {
                $summary = true;

                continue;
            }
            if (preg_match('/^(итого|всего|итог)\b/iu', $cells['A'] ?? '') || preg_match('/^(итого|всего|итог)\b/iu', $label)
                || ((! $label || isset($formulas[$engine])) && preg_grep('/^(SUBTOTAL|SUM)\(/i', $formulas) && ! isset($cells['A']))) {
                $group = $customer = $contract = '';
                $groupLine = $contractLine = null;
                $merged = [];

                continue;
            }
            if (array_keys($cells) === ['A'] && is_numeric($cells['A'])) {
                continue;
            }
            if ($gas && $label === '' && ! $formulas && $this->placeholder($cells)) {
                continue;
            }
            if ($bad = array_intersect(array_values($columns), array_keys($errors))) {
                $this->fail('Исправьте значение или пересчитайте формулу и сохраните книгу в Excel.', $line, reset($bad), true);
            }
            if ($label !== '' && (count($cells) === 1 || (count($cells) === 2 && isset($cells['A']) && str_contains($label, '№') && ! is_numeric($cells['A'])))) {
                $merged = [];
                if (substr_count($label, '№') > 1 || str_ends_with($label, '№')) {
                    $this->fail('Неоднозначный договор в заголовке.', $line, $engine);
                }
                if (preg_match('/^(.*?)\s*№\s*(.+)$/uD', $label, $parts)) {
                    if ($parts[1] !== '' && ! preg_match('/^договор\b/iu', $parts[1])) {
                        $group = $label;
                        $groupLine = $line;
                        $customer = trim(preg_replace('/\s+договор$/iu', '', $parts[1]));
                    } elseif ($group === '') {
                        $this->fail('Договор без группы заказчика.', $line, $engine);
                    }
                    $contract = $parts[2];
                    $contractLine = $line;
                } else {
                    $group = $label;
                    $groupLine = $line;
                    $customer = $gas ? $label : '';
                    $contract = '';
                    $contractLine = null;
                }

                continue;
            }
            if ($label === '') {
                $this->fail('Укажите обозначение двигателя.', $line, $engine, true);
            }
            if ($gas && ($customer === '' || $contract === '')) {
                $this->fail('Не определены заказчик и договор в заголовке D.', $line, $engine, true);
            }
            if ($gas && (isset($cells['N']) || (isset($cells['M']) && ($this->merges['M'.$line] ?? '') !== 'N'.$line))) {
                $this->fail('Проверьте объединение M:N.', $line, 'M', true);
            }
            if ($currency === 'USD' && (isset($cells['L']) || ($this->merges['K'.$line] ?? '') !== 'L'.$line)) {
                $this->fail('Для USD требуется объединение K:L.', $line, 'K', true);
            }
            if (count($rows) >= 5000) {
                $this->fail('За одну загрузку разрешено до 5 000 позиций.');
            }
            $coordinates = [];
            $values = ['currency' => $currency];
            foreach ($columns as $key => $column) {
                if ($currency === 'USD' && $key === 'vat') {
                    continue;
                }
                $coordinates[$key] = $column.$line;
                $values[$key] = $this->value($key, $cells[$column] ?? '', $styles[$column] ?? null, $line, $column);
            }
            if (! $gas) {
                foreach (['customer', 'contract'] as $key) {
                    $col = $columns[$key];
                    $ref = $coordinates[$key];
                    if (preg_match('/^'.$col.'(\d+)$/D', $this->merges[$ref] ?? '', $end)) {
                        $merged[$key] = ['end' => (int) $end[1], 'ref' => $ref, 'value' => $values[$key]];
                    } elseif (isset($merged[$key]) && $line <= $merged[$key]['end']) {
                        if ($values[$key] !== '') {
                            $this->fail('Противоречивое значение в объединённой ячейке.', $line, $col, true);
                        }
                        $values[$key] = $merged[$key]['value'];
                        $coordinates[$key] = $merged[$key]['ref'];
                    }
                }
            } else {
                $values['customer'] = $customer;
                $values['contract'] = $contract;
                $coordinates['customer'] = 'D'.$groupLine;
                $coordinates['contract'] = 'D'.$contractLine;
            }
            $coordinates['comments'] = $coordinates['fact'];
            $values['comments'] = $notes[$coordinates['fact']] ?? '';
            $locations[$line] = compact('group', 'groupLine', 'coordinates') + ['groupContract' => $contract];
            $rows[$line] = $values;
        }
        if ($pending || $blocks !== ($gas ? ['RUB'] : ['RUB', 'USD'])) {
            $this->fail('Проверьте шапки и порядок валютных блоков '.($gas ? 'RUB.' : 'RUB → USD.'));
        }
        $asOf = $this->asOf(implode(' ', $titles));

        return ['sheet' => $this->name] + compact('asOf', 'blocks', 'rows', 'locations');
    }

    private function header(array $cells, bool $gas, int $line): string
    {
        $labels = $gas
            ? ['C' => 'тип гтд', 'E' => 'прин', 'I' => 'сдача', 'J' => 'поступления', 'K' => 'состояние', 'L' => 'срок поставки', 'M' => 'номер спец', 'AD' => 'план реализации', 'AQ' => 'счет-фактура']
            : ['C' => 'заказчик', 'D' => 'предмет договора', 'G' => 'поступления', 'H' => 'состояние', 'I' => 'номер договора', 'R' => 'план реализации', 'AA' => 'счет-фактура'];
        foreach ($labels as $col => $expected) {
            if (! str_contains(str_replace('ё', 'е', $this->normalize($cells[$col] ?? '')), $expected)) {
                $this->fail("Проверьте заголовок «$expected».", $line, $col);
            }
        }
        $usd = ! $gas && preg_match('/^L\d+$/', $this->merges['K'.$line] ?? '');
        if ($usd && isset($cells['L'])) {
            $this->fail('Противоречивый заголовок K:L.', $line, 'K');
        }
        $amounts = $gas ? ['Q' => 'без ндс', 'R' => 'с ндс', 'U' => 'оплата 50%']
            : ($usd ? ['K' => 'стоимость выполненных работ', 'M' => 'оплата аванса'] : ['K' => 'без ндс', 'L' => 'с ндс', 'M' => 'оплата аванса']);
        foreach ($amounts as $col => $expected) {
            $title = $this->normalize($cells[$col] ?? '');
            $rub = preg_match('/руб|rub|₽/u', $title);
            $dollar = preg_match('/usd|\$|долл/u', $title);
            if (! str_contains($title, $expected) || ($usd ? (! $dollar || $rub) : (! $rub || $dollar))) {
                $this->fail('Проверьте валюту и финансовые заголовки.', $line, $col);
            }
        }

        return $usd ? 'USD' : 'RUB';
    }

    private function asOf(string $title): string
    {
        if (preg_match_all('/\bна\s+(\d{4})(?!\d)/iu', $title, $years) !== 1 || (int) $years[1][0] !== $this->year
            || preg_match_all('/состояние\s+на/iu', $title) !== 1
            || ! preg_match('/состояние\s+на\s+(\d{1,2})\.(\d{1,2})\.(\d{4})/iu', $title, $date)
            || preg_match_all('/\d{1,2}\.\d{1,2}\.\d{4}/', $title) !== 1
            || (int) $date[3] !== $this->year || ! checkdate((int) $date[2], (int) $date[1], $this->year)) {
            $this->fail('Проверьте отчётный год и единственную дату «Состояние на» в заголовке.');
        }

        return sprintf('%04d-%02d-%02d', $this->year, $date[2], $date[1]);
    }

    private function placeholder(array $cells): bool
    {
        return count($cells) === 9 && is_numeric($cells['A'] ?? null)
            && ($cells['J'] ?? '') === 'дд.мм.гггг' && ($cells['L'] ?? '') === 'дд.мм.гггг'
            && ($cells['Q'] ?? '') === '0' && ($cells['R'] ?? '') === '0' && ($cells['U'] ?? '') === '0'
            && preg_match('/^октябрь \d{4}$/u', $cells['AD'] ?? '') && is_numeric($cells['AE'] ?? null)
            && ($cells['AQ'] ?? '') === '00-0000';
    }

    private function value(string $key, string $value, ?string $format, int $line, string $col): string
    {
        if ($format === null) {
            return $value;
        }
        if (in_array($key, ['arrival', 'delivery', 'release', 'plan', 'fact'], true)) {
            $date = $this->serialDate((float) $value, $this->use1904, $this->name, $line, $col.$line);
            if ($key === 'plan' && preg_match('/m+[^d]*y+/i', $format) && ! preg_match('/d/i', $format)) {
                return OpimRegister::MONTHS[(int) $date->format('n') - 1].' '.$date->format('Y');
            }

            return $date->format('d.m.Y');
        }
        if (in_array($key, ['number', 'engine', 'invoice', 'contract', 'spec'], true) && ctype_digit($value)
            && preg_match('/^0+(?:-0+)*$/D', $format)) {
            $digits = str_pad($value, substr_count($format, '0'), '0', STR_PAD_LEFT);
            if (strlen($digits) === substr_count($format, '0')) {
                $i = 0;

                return preg_replace_callback('/0/', static function () use (&$i, $digits): string {
                    return $digits[$i++];
                }, $format);
            }
        }
        if (in_array($key, OpimRegister::MONEY, true) && strlen($value) <= 1000 && ! preg_match('/e[+-]?\d{4,}/i', $value)) {
            return (string) BigDecimal::of($value)->toScale(2, RoundingMode::HalfUp);
        }

        return $value;
    }
}
