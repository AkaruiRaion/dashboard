<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Brick\Math\BigDecimal;
use DOMXPath;
use Illuminate\Validation\ValidationException;

class CashFlowMonthlyWorkbook extends XlsxWorksheet
{
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private string $sheet;

    private array $formulas = [];

    private array $types = [];

    private array $warnings = [];

    public static function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower(str_replace(['Ё', 'ё'], 'е', $text))));
    }

    /** @return iterable<array{sheet:string, month:?int, rows:array, items:array}> */
    public function periods(string $path, string $format, int $year, ?int $selected): iterable
    {
        $this->warnings = [];
        $zip = $this->openArchive($path);
        try {
            $links = [];
            foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->query('//*[local-name()="Relationship"]') as $link) {
                $part = $link->getAttribute('Target');
                if ($link->getAttribute('Type') === self::REL.'/worksheet' && ! $link->hasAttribute('TargetMode')
                    && preg_match('~^(?:/xl/)?worksheets/[\w.-]+\.xml$~D', $part)) {
                    $links[$link->getAttribute('Id')] = str_starts_with($part, '/') ? substr($part, 1) : 'xl/'.$part;
                }
            }

            $strings = $this->sharedStrings($zip);
            $months = array_map(self::normalize(...), CashFlowImport::MONTHS);
            $sheets = [];
            foreach ($this->xml($zip, 'xl/workbook.xml')->query('/s:workbook/s:sheets/s:sheet') as $sheet) {
                $this->sheet = $sheet->getAttribute('name');
                $name = self::normalize($this->sheet);
                $month = $format === 'flows' ? array_search($name, $months, true)
                    : (preg_match('/^'.$year.'\s*\(\s*(1[0-2]|0?[1-9])\s*м\s*\)$/uD', $name, $match) ? (int) $match[1] : null);
                if (! $month || ($selected && $selected !== $month && $format === 'flows')) {
                    yield $this->unit($month ?: null, [], [$this->notice($month ? 'not_selected' : 'ignored_sheet',
                        $month ? 'Месяц не выбран.' : 'Сводный лист или другой формат / год. Пропущен.')]);

                    continue;
                }
                $sheets[$month][] = [$this->sheet, $links[$sheet->getAttributeNS(self::REL, 'id')] ?? null];
            }
            if (! $sheets || ($selected && ! isset($sheets[$selected]))) {
                $this->invalid('В книге нет месячных листов выбранного периода и формата.');
            }

            ksort($sheets);
            $opening = null;
            $conflict = false;
            foreach ($sheets as $month => $candidates) {
                [$this->sheet, $part] = $candidates[0];
                $this->warnings = [];
                try {
                    if (count($candidates) !== 1 || ! $part) {
                        $this->fail('Повторяется месяц или недоступен лист. Проверьте структуру книги.');
                    }
                    $rows = $this->cells($this->xml($zip, $part), $strings);
                    if ($format === 'flows') {
                        yield $this->unit($month, $this->turnover($rows, $year, $month));

                        continue;
                    }
                    $headers = $this->balanceHeaders($rows, $year, $month);
                } catch (ValidationException $error) {
                    yield $this->failure($month, $error);

                    continue;
                }

                try {
                    $first = $this->balances($rows, $headers[0], "$year-01-01");
                    $snapshot = [];
                    foreach ($first as $row) {
                        if ($row['values']) {
                            $snapshot[$row['key']] = $row['values'];
                        }
                    }
                    if ($snapshot && $opening && $opening['snapshot'] !== $snapshot) {
                        $conflict = true;
                        yield $this->unit(0, [], $this->conflicts($opening['unit'], $first));
                    } elseif ($snapshot && ! $opening) {
                        $opening = ['unit' => $this->unit(0, $first), 'snapshot' => $snapshot];
                    } else {
                        yield $this->unit(0, [], [$this->notice($snapshot ? 'unchanged' : 'empty_cell', $snapshot ? 'Повтор начального остатка.' : 'Начальные остатки не заполнены.')]);
                    }
                } catch (ValidationException $error) {
                    yield $this->failure(0, $error);
                }
                $this->warnings = [];
                if ($selected && $selected !== $month) {
                    yield $this->unit($month, [], [$this->notice('not_selected', 'Конечный остаток не выбран.')]);

                    continue;
                }
                try {
                    $date = sprintf('%04d-%02d-01', $year + intdiv($month, 12), $month % 12 + 1);
                    yield $this->unit($month, $this->balances($rows, $headers[1], $date));
                } catch (ValidationException $error) {
                    yield $this->failure($month, $error);
                }
            }
            if ($opening && ! $conflict) {
                yield $opening['unit'];
            }
        } finally {
            $zip->close();
        }
    }

    private function conflicts(array $opening, array $incoming): array
    {
        $items = [];
        foreach ($incoming + $opening['rows'] as $key => $position) {
            foreach (['D', 'E', 'F'] as $column) {
                $first = $opening['rows'][$key]['values'][$column] ?? null;
                $next = $incoming[$key]['values'][$column] ?? null;
                if ($first === $next) {
                    continue;
                }
                $sheet = $opening['sheet'];
                $left = $first === null ? 'пусто' : $column.$opening['rows'][$key]['row'].' = '.$first;
                $right = $next === null ? 'пусто' : $column.$position['row'].' = '.$next;
                $message = "Входящий остаток «{$position['label']}» расходится. {$sheet} ($left), {$this->sheet} ($right). Начало года не опубликовано.";
                $items[] = $this->notice('opening_conflict', $message, 'rejected', isset($incoming[$key]) ? $column.$position['row'] : null)
                    + ['source_key' => "$key.$column", 'item_key' => mb_substr($position['label'], 0, 255)];
            }
        }

        return $items;
    }

    private function unit(?int $month, array $rows, array $items = []): array
    {
        return ['sheet' => $this->sheet, 'month' => $month, 'rows' => $rows, 'items' => [...$this->warnings, ...$items]];
    }

    private function notice(string $reason, string $message, string $result = 'skipped', ?string $cell = null): array
    {
        return compact('reason', 'result', 'message', 'cell') + ['row_number' => $cell ? (int) substr($cell, 1) : null];
    }

    private function failure(int $month, ValidationException $error): array
    {
        return $this->unit($month, [], [$this->notice('structure', $error->getMessage(), 'rejected', $error->location['cell'] ?? null)]);
    }

    private function fail(string $message, ?string $cell = null): never
    {
        throw RegisterImportValidationException::onSheet($this->sheet, trim("$cell $message"), $cell ? (int) substr($cell, 1) : null, $cell);
    }

    /** @return array<int,array<string,string>> */
    private function cells(DOMXPath $xml, array $strings): array
    {
        $rows = $this->formulas = $this->types = [];
        $shared = [];
        foreach ($xml->query('//s:sheetData/s:row/s:c') as $cell) {
            $ref = $cell->getAttribute('r');
            if (! preg_match('/^([A-H])([1-9]\d{0,6})$/D', $ref, $parts)) {
                continue;
            }
            [, $column, $number] = $parts;
            if ($number > 1048576 || ($cell->parentNode->hasAttribute('r') && $cell->parentNode->getAttribute('r') !== $number)) {
                $this->fail('Координата не соответствует строке.', $ref);
            }
            $type = $cell->getAttribute('t');
            $value = trim(match ($type) {
                's' => $strings[$xml->evaluate('string(s:v)', $cell)] ?? $this->fail('Не найдена строка XLSX.', $ref),
                'inlineStr' => $this->strings($xml, $cell),
                default => $xml->evaluate('string(s:v)', $cell),
            });
            $formula = $xml->query('s:f', $cell)->item(0);
            if ($value === '' && ! $formula) {
                continue;
            }
            if (isset($rows[$number][$column]) || count($rows) > 5000) {
                $this->fail('Повтор координаты или слишком много строк.', $ref);
            }
            if ($formula) {
                $expression = $formula->textContent;
                if ($formula->getAttribute('t') === 'shared') {
                    $group = $formula->getAttribute('si');
                    if ($expression !== '') {
                        $shared[$group] = [$column, $number, $expression];
                    } elseif (isset($shared[$group])) {
                        [$baseColumn, $baseNumber, $base] = $shared[$group];
                        $expression = preg_replace_callback('/(\$?)([A-H])(\$?)(\d+)/', static function (array $ref) use ($column, $number, $baseColumn, $baseNumber): string {
                            $letter = $ref[1] ? $ref[2] : chr(ord($ref[2]) + ord($column) - ord($baseColumn));
                            $row = $ref[3] ? $ref[4] : $ref[4] + $number - $baseNumber;

                            return $letter.$row;
                        }, $base);
                    }
                }
                $this->formulas[$ref] = $expression;
            }
            $this->types[$ref] = $type;
            $rows[$number][$column] = $value;
        }
        foreach ($xml->query('//s:mergeCell') as $merge) {
            if (preg_match('/^B(\d+):B(\d+)$/D', $merge->getAttribute('ref'), $range) && isset($rows[$range[1]]['B'])) {
                for ($number = $range[1] + 1; $number <= min($range[2], $range[1] + 5000); $number++) {
                    if (isset($rows[$number]['C'])) {
                        $rows[$number]['B'] ??= $rows[$range[1]]['B'] ?? '';
                    }
                }
            }
        }
        ksort($rows);

        return $rows;
    }

    private function amount(string $ref, string $value): string
    {
        $type = $this->types[$ref];
        if ($type === 'e') {
            $this->fail("Ошибка Excel $value.", $ref);
        }
        if (isset($this->formulas[$ref]) && ! in_array($type, ['', 'n'], true) && $value !== '') {
            $this->fail('Нужен числовой результат формулы.', $ref);
        }
        if ($value === '') {
            $this->fail('Нет сохранённого результата формулы. Пересчитайте и сохраните книгу.', $ref);
        }
        $value = str_replace(['−', ','], ['-', '.'], $value);
        if (preg_match('/^[+-]?\d{1,3}(?:[ \x{00a0}\x{202f}]\d{3})+(?:\.\d+)?$/uD', $value)) {
            $value = preg_replace('/\s/u', '', $value);
        }
        if (in_array($type, ['b', 'd'], true) || strlen($value) > 48 || ! preg_match('/^[+-]?\d+(?:\.\d+)?(?:[Ee][+-]?\d{1,2})?$/D', $value)) {
            $this->fail('Ожидается числовая сумма в тыс. руб.', $ref);
        }
        $number = BigDecimal::of($value)->strippedOfTrailingZeros();
        if ($number->abs()->isGreaterThan('1000000000000') || $number->getScale() > 6) {
            $this->fail('Допустимо до 10¹² тыс. руб. по модулю и до 6 знаков после запятой.', $ref);
        }

        return (string) $number;
    }

    /** Trace only simple local references to distinguish template zeros. Never evaluate formulas. */
    private function hasInput(string $ref, array $inputs, array &$visited): bool
    {
        if (isset($inputs[$ref])) {
            return true;
        }
        if (isset($visited[$ref]) || ! isset($this->formulas[$ref])) {
            return false;
        }
        $visited[$ref] = true;
        $formula = str_replace('$', '', strtoupper($this->formulas[$ref]));
        if (strlen($formula) > 8192 || count($visited) > 256 || str_contains($formula, '!') || ! preg_match('/^[CDG0-9+():,\s\-SUM]+$/D', $formula)) {
            return false;
        }
        preg_match_all('/([CDG])(\d+)(?::\1(\d+))?/', $formula, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $end = min((int) ($match[3] ?? $match[2]), (int) $match[2] + 5000);
            for ($n = (int) $match[2]; $n <= $end; $n++) {
                if ($this->hasInput($match[1].$n, $inputs, $visited)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function turnover(array $rows, int $year, int $month): array
    {
        $title = $unit = false;
        $section = $parent = null;
        $totals = $articles = $inputs = [];
        $name = self::normalize(CashFlowImport::MONTHS[$month]);
        foreach ($rows as $n => $row) {
            $code = $row['A'] ?? '';
            $label = $row['B'] ?? '';
            $text = self::normalize($label);
            if (str_contains(self::normalize($code), 'исполнение бддс')) {
                if (! preg_match('/\bза '.$name.' '.$year.'(?!\d)/u', self::normalize($code))) {
                    $this->fail('Заголовок не соответствует выбранному году и месяцу листа.', "A$n");
                }
                $title = true;

                continue;
            }
            if ($this->thousands($row['G'] ?? '')) {
                $unit = true;

                continue;
            }
            if (in_array($text, ['приход', 'расход'], true)) {
                if (! str_contains(self::normalize($row['C'] ?? ''), 'план') || ! str_contains(self::normalize($row['D'] ?? ''), 'факт')
                    || ! str_contains(self::normalize($row['G'] ?? ''), 'зачет')) {
                    $this->fail('Проверьте колонки плана, факта и зачёта.', "C$n");
                }
                $section = $text === 'приход' ? 'inflow' : 'outflow';
                $parent = null;

                continue;
            }
            if (! $section || ($code === '1' && $label === '2')) {
                continue;
            }
            $total = preg_match('/^итого\s*:?$/uD', $text) === 1;
            if ($total) {
                if (isset($totals[$section])) {
                    $this->fail('Повтор итоговой строки раздела.', "B$n");
                }
                $totals[$section] = $n;
            }
            $values = [];
            foreach (['C', 'D', 'G'] as $column) {
                if (! isset($row[$column])) {
                    continue;
                }
                $ref = $column.$n;
                $values[$column] = $this->amount($ref, $row[$column]);
                if (! isset($this->formulas[$ref])) {
                    $inputs[$ref] = true;
                }
            }
            if ($label === '') {
                if ($values) {
                    $this->fail('Не указано наименование статьи.', "B$n");
                }

                continue;
            }
            $articles[$n] = compact('section', 'total', 'code', 'label', 'parent', 'values');
            if ($total) {
                $section = null;
            } elseif ($code !== '') {
                $parent = $n;
            }
        }
        if (! $title || ! $unit || count($totals) !== 2) {
            $this->fail('Проверьте заголовок, единицы (тыс. руб.) и итоги обоих разделов.');
        }
        foreach ($articles as $n => $article) {
            foreach ($article['values'] as $column => $value) {
                $ref = $column.$n;
                $visited = [];
                if ($value === '0' && ! $this->hasInput($ref, $inputs, $visited)) {
                    unset($articles[$n]['values'][$column]);
                    $this->warnings[] = $this->notice('formula_zero', 'Ноль формулы без подтверждённых исходных значений.', cell: $ref) + ['item_key' => mb_substr($article['label'], 0, 255)];
                }
            }
        }

        return $articles;
    }

    private function thousands(string $value): bool
    {
        return preg_match('/тыс\.?\s*руб/u', self::normalize($value)) === 1;
    }

    /** @return array{int,int} */
    private function balanceHeaders(array $rows, int $year, int $month): array
    {
        $headers = [];
        $unit = false;
        foreach ($rows as $n => $row) {
            $text = self::normalize($row['B'] ?? '');
            if (str_contains($text, 'по движению денежных средств') && ! preg_match('/за 0?'.$month.' мес\.? '.$year.'(?!\d)/u', $text)) {
                $this->fail('Период справки не совпадает с названием листа.', "B$n");
            }
            $unit = $unit || $this->thousands($row['H'] ?? '');
            if (str_starts_with($text, 'остаток денежных средств')) {
                $headers[] = $n;
            }
        }
        if (count($headers) !== 2 || ! $unit) {
            $this->fail('Нужны две таблицы фактических остатков и единица «тыс. руб.».');
        }

        return $headers;
    }

    private function balances(array $rows, int $header, string $date): array
    {
        $expected = date('d.m.Y', strtotime($date));
        if (! str_contains($rows[$header]['B'], $expected)) {
            $this->fail("Ожидается остаток на $expected.", "B$header");
        }
        $columns = false;
        $positions = [];
        foreach ($rows as $n => $row) {
            if ($n <= $header || (! $columns && ! isset($row['B']))) {
                continue;
            }
            $bank = $row['B'] ?? '';
            $account = $row['C'] ?? '';
            $text = self::normalize($bank);
            if (str_starts_with($text, 'итого остаток')) {
                if (! $positions) {
                    $this->fail('Не найдены позиции банков.', "B$n");
                }
                if (! str_contains($bank, $expected) && ! str_contains($bank, date('d.m.y', strtotime($date)))) {
                    $this->warnings[] = $this->notice('date_mismatch', "Подпись «{$bank}» расходится с заголовком. Использована дата $expected.", cell: "B$n");
                }
                ksort($positions);

                return $positions;
            }
            if (! $columns) {
                foreach (['B' => 'банка', 'C' => 'валюта', 'D' => 'остатки', 'E' => 'гоз', 'F' => 'депозиты', 'G' => 'итого'] as $column => $word) {
                    if (! str_contains(self::normalize($row[$column] ?? ''), $word)) {
                        $this->fail('Проверьте порядок столбцов таблицы банков.', $column.$n);
                    }
                }
                $columns = true;

                continue;
            }
            if (! $bank || ! $account || str_starts_with($text, 'остаток денежных средств')) {
                $this->fail('Не указан банк или позиция счёта.', "B$n");
            }
            $key = self::bankKey($bank, $account);
            if (isset($positions[$key])) {
                $this->fail("Неоднозначная позиция $bank · $account.", "B$n");
            }
            $values = [];
            foreach (['D', 'E', 'F'] as $column) {
                if (isset($row[$column])) {
                    $value = $this->amount($column.$n, $row[$column]);
                    if ($value !== '0' || ! isset($this->formulas[$column.$n])) {
                        $values[$column] = $value;
                    }
                }
            }
            if (isset($row['G'])) {
                $total = $this->amount("G$n", $row['G']);
                $sum = BigDecimal::zero();
                foreach ($values as $amount) {
                    $sum = $sum->plus($amount);
                }
                if (! $sum->isEqualTo($total)) {
                    $this->fail("Итого банка $bank расходится с D–F. Уточните распределение.", "G$n");
                }
            }
            $positions[$key] = compact('key', 'bank', 'account', 'values') + ['row' => $n, 'label' => "$bank · $account"];
        }
        $this->fail('Не найдена итоговая строка остатков.', "B$header");
    }

    public static function bankKey(string $bank, string $account): string
    {
        $name = self::normalize($bank);
        if ($name === 'новикомбанк (гоз)') {
            $name = 'новикомбанк';
        }

        return hash('sha256', $name."\0".self::normalize($account));
    }
}
