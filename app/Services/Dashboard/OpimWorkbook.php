<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

class OpimWorkbook extends XlsxWorksheet
{
    protected const LAST_COLUMN = 'Z';

    protected const bool PRESERVE_ROW_NUMBERS = true;

    private array $inputFields;

    public function __construct(private readonly array $sheet)
    {
        $this->inputFields = $sheet['fields'];
    }

    protected function sheetName(): string
    {
        return $this->sheet['name'];
    }

    protected function dateColumns(): array
    {
        return array_keys(array_intersect(array_column($this->inputFields, 0), ['arrival', 'delivery', 'release', 'plan', 'fact']));
    }

    protected function readHeader(array $cells): void
    {
        $fields = $this->sheet['fields'];
        if (($this->sheet['kind'] ?? '') === 'gazprom' && $cells !== array_column($fields, 1)) {
            array_splice($fields, array_search('spec', array_column($fields, 0), true) + 1, 0, [['specSuffix', 'Уточнение спец-ии']]);
        }
        $this->inputFields = $fields;
    }

    public function positions(string $path): array
    {
        $input = $this->read($path);
        $fields = $this->inputFields;
        $currencyColumn = array_search('currency', array_column($fields, 0), true);

        if (($input[1] ?? []) !== array_column($fields, 1)) {
            $this->invalid('Заголовки и порядок столбцов должны совпадать со скачанной таблицей.');
        }
        unset($input[1]);
        if (count($input) > 5000) {
            $this->invalid('За одну загрузку разрешено до 5 000 строк.');
        }
        $rows = [];
        foreach ($input as $line => $cells) {
            if (max(array_keys($cells)) >= count($fields)) {
                $this->invalid("Строка $line содержит лишние столбцы.");
            }
            $values = [];
            foreach ($fields as $i => [$key]) {
                if ($key === 'specSuffix') {
                    continue;
                }
                $value = $cells[$i] ?? '';
                if ($value === '=формула') {
                    $currency = $currencyColumn === false ? 'RUB' : mb_strtoupper(trim((string) ($cells[$currencyColumn] ?? '')));
                    if ($key !== 'vat' || ! in_array($currency, ['RUB', 'РУБ', 'РУБ.', '₽'], true)) {
                        $this->invalid("Строка $line. Авторасчёт предусмотрен только для рублёвой стоимости с НДС.");
                    }
                    $value = '';
                }
                $values[$key] = $value;
            }
            if (array_filter($values, fn ($v) => trim((string) $v) !== '')) {
                $rows[$line] = $values;
            }
        }
        if (! $rows) {
            $this->invalid('Добавьте хотя бы одну позицию.');
        }

        return $rows;
    }

    /** @return array<string,string> */
    public function columns(): array
    {
        $columns = [];
        foreach ($this->inputFields as $index => [$key]) {
            if ($key !== 'specSuffix') {
                $columns[$key] = chr(65 + $index);
            }
        }

        return $columns;
    }

    public function downloadTo(string $path): void
    {
        $fields = $this->sheet['fields'];
        $keys = array_column($fields, 0);
        $rows = [array_column($fields, 1)];
        foreach ($this->sheet['rows'] as $row) {
            $cells = [];
            foreach ($keys as $key) {
                if ($key === 'timing') {
                    $cells[] = OpimRegister::TIMING[$row['timingOverride314'] ?? ''];
                } elseif ($key === 'vat' && $row['vatMode'] === 'auto') {
                    $ref = chr(65 + array_search('base', $keys, true)).(count($rows) + 1);
                    $cells[] = ['formula' => "IF($ref=\"\",\"\",ROUND($ref*1.22,2))", 'value' => $row[$key] === null ? null : $row[$key] / 100];
                } elseif (in_array($key, OpimRegister::MONEY, true)) {
                    $cells[] = $row[$key] === null ? null : $row[$key] / 100;
                } else {
                    $cells[] = $row[$key] ?? null;
                }
            }
            $rows[] = $cells;
        }
        $this->write($path, $rows);
    }
}
