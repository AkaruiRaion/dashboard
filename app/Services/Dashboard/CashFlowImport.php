<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashFlowImport
{
    private const MONTHS = ['На начало года', 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];

    private function structure(int $year): array
    {
        $table = DB::table('cash_flow_statements');
        $record = (clone $table)->where('year', $year)->first() ?? $table->where('year', 2026)->firstOrFail();
        $periods = json_decode($record->periods, true, flags: JSON_THROW_ON_ERROR);
        $articles = json_decode($record->articles, true, flags: JSON_THROW_ON_ERROR);
        if ((int) $record->year !== $year) {
            foreach ($periods as $i => &$period) {
                $period['date'] = sprintf('%04d-%02d-01', $year + intdiv($i, 12), $i % 12 + 1);
                $period['inflow'] = $period['outflow'] = null;
                foreach ($period['accounts'] as &$account) {
                    $account['amounts'] = [null, null, null];
                }
                unset($account);
            }
            unset($period);
            foreach ($articles as &$article) {
                $article['values'] = array_fill(0, 12, null);
            }
            unset($article);
        }

        return [$periods, $articles];
    }

    private function headers(): array
    {
        return ['Раздел', 'Код', 'Наименование', ...array_map(fn (string $month): string => $month.', тыс. руб.', self::MONTHS)];
    }

    public function sheet(int $year): array
    {
        [$periods, $articles] = $this->structure($year);
        $rows = [$this->headers(), ['Свод', 'IN', 'Приход', ...array_column($periods, 'inflow')], ['Свод', 'OUT', 'Расход', ...array_column($periods, 'outflow')]];
        foreach ($periods[0]['accounts'] as $i => $account) {
            foreach (['Расчётные счета', 'Счета ГОЗ', 'Депозиты'] as $k => $kind) {
                $rows[] = ['Остатки', 'B'.($i + 1).'-'.($k + 1), $account['bank'].' · '.$account['account'].' · '.$kind,
                    ...array_map(fn (array $p) => $p['accounts'][$i]['amounts'][$k], $periods)];
            }
        }
        $sheetRows = array_combine(array_keys($articles), range(count($rows) + 1, count($rows) + count($articles)));
        foreach ($articles as $id => $article) {
            $values = $article['values'];
            foreach ($article['children'] as $month => $children) {
                if ($children) {
                    $cells = implode(',', array_map(fn (int $child): string => chr(69 + $month).$sheetRows[$child], $children));
                    $values[$month] = ['formula' => 'IF(COUNT('.$cells.'),SUM('.$cells.'),"")', 'value' => $values[$month]];
                }
            }
            $rows[] = [$id <= 66 ? 'Приход · статьи' : 'Расход · статьи', $id.($article['code'] ? ' · '.$article['code'] : ''), $article['label'], null, ...$values];
        }

        return $rows;
    }

    public function apply(int $year, array $rows, bool $skipExisting = false): void
    {
        DB::transaction(function () use ($year, $rows, $skipExisting): void {
            DB::table('cash_flow_statements')->where('year', 2026)->lockForUpdate()->firstOrFail();
            $this->publish($year, $rows, $skipExisting);
        }, 3);
    }

    private function publish(int $year, array $rows, bool $skipExisting): void
    {
        if (array_shift($rows) !== $this->headers()) {
            $this->invalid('Заголовки должны совпадать с листом «Данные ДДС» из шаблона.');
        }
        [$periods, $articles] = $this->structure($year);
        $addedValues = false;
        $indexed = [];
        foreach ($rows as $row) {
            $key = trim($row[0] ?? '').'|'.trim($row[1] ?? '');
            if (isset($indexed[$key])) {
                $this->invalid("Повторяется строка $key. Импорт отменён.");
            }
            $indexed[$key] = $row;
        }
        foreach (array_slice($this->sheet($year), 1) as [$section, $code, $label]) {
            $key = "$section|$code";
            $row = $indexed[$key] ?? null;
            if ($row === null) {
                $this->invalid("Отсутствует строка $key.");
            }
            unset($indexed[$key]);
            if ($section === 'Остатки' && trim($row[2] ?? '') !== $label) {
                $this->invalid("Проверьте банк и тип счёта в строке $code.");
            }
            foreach (array_keys($periods) as $i) {
                $raw = $row[3 + $i] ?? null;
                if ($section === 'Остатки') {
                    [$bank, $kind] = explode('-', substr($code, 1));
                    $value = &$periods[$i]['accounts'][$bank - 1]['amounts'][$kind - 1];
                } elseif ($i > 0 && $section === 'Свод') {
                    $value = &$periods[$i][$code === 'IN' ? 'inflow' : 'outflow'];
                } elseif ($i > 0) {
                    $id = (int) $code;
                    if (! $skipExisting) {
                        $articles[$id]['label'] = trim($row[2] ?? '') ?: $label;
                    }
                    if ($articles[$id]['children'][$i - 1]) {
                        continue;
                    }
                    $value = &$articles[$id]['values'][$i - 1];
                } else {
                    continue;
                }
                $incoming = $this->number($raw === null ? null : (string) $raw, $key);
                if (! $skipExisting || $value === null) {
                    $addedValues = $addedValues || ($value === null && $incoming !== null);
                    $value = $incoming;
                }
                unset($value);
            }
        }
        if ($indexed !== []) {
            $this->invalid('Обнаружены строки с неизвестными кодами.');
        }
        foreach (array_slice($periods, 1) as $month => $period) {
            if (($period['inflow'] === null) !== ($period['outflow'] === null)) {
                $this->invalid('Укажите и приход, и расход за '.self::MONTHS[$month + 1].'.');
            }
            $done = [];
            foreach (array_keys($articles) as $id) {
                $this->rollup($id, $month, $articles, $done);
            }
        }
        if ($skipExisting && ! $addedValues) {
            return;
        }
        $stamp = now();
        DB::table('cash_flow_statements')->upsert([[
            'year' => $year, 'periods' => json_encode($periods, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'articles' => json_encode($articles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $stamp, 'updated_at' => $stamp, 'revision' => (string) Str::uuid(),
        ]], ['year'], ['periods', 'articles', 'updated_at', 'revision']);
    }

    private function rollup(int $id, int $month, array &$articles, array &$done): int|float|null
    {
        $children = $articles[$id]['children'][$month];
        if ($children && ! isset($done[$id])) {
            $sum = null;
            foreach ($children as $child) {
                $value = $this->rollup($child, $month, $articles, $done);
                if ($value !== null) {
                    $sum = ($sum ?? 0) + $value;
                }
            }
            $articles[$id]['values'][$month] = $sum;
            $done[$id] = true;
        }

        return $articles[$id]['values'][$month];
    }

    private function number(?string $value, string $key): ?float
    {
        $value = str_replace('−', '-', trim($value ?? ''));
        if (in_array($value, ['', '-', '—'], true)) {
            return null;
        }
        if (! preg_match('/^[+-]?(?:\d+|\d{1,3}(?:[ \x{00a0}\x{202f}]\d{3})+)(?:[.,]\d+)?(?:[eE][+-]?\d+)?$/uD', $value)) {
            $this->invalid("В строке $key ожидается числовая сумма.");
        }
        $value = str_replace(["\u{00a0}", "\u{202f}", ' ', ','], ['', '', '', '.'], $value);
        if (abs((float) $value) > 1e12) {
            $this->invalid("Сумма в строке $key превышает диапазон шаблона.");
        }

        return (float) $value;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['workbook' => $message]);
    }
}
