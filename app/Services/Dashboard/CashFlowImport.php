<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashFlowImport
{
    public const MONTHS = ['На начало года', 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];

    public function structure(int $year): array
    {
        $table = DB::table('cash_flow_statements');
        $record = $table->where('year', $year)->first();
        if (! $record) {
            $reference = json_decode(file_get_contents(database_path('seeders/cash-flow-reference.json')), true, flags: JSON_THROW_ON_ERROR);
            foreach ($reference['periods'] as $i => &$period) {
                $period['date'] = sprintf('%04d-%02d-01', $year + intdiv($i, 12), $i % 12 + 1);
            }

            return [$reference['periods'], $reference['articles']];
        }

        return [json_decode($record->periods, true, flags: JSON_THROW_ON_ERROR), json_decode($record->articles, true, flags: JSON_THROW_ON_ERROR)];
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
            $rows[] = [($article['section'] ?? ($id <= 66 ? 'inflow' : 'outflow')) === 'inflow' ? 'Приход · статьи' : 'Расход · статьи', $id.($article['code'] !== '' ? ' · '.$article['code'] : ''), $article['label'], null, ...$values];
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
        $changedArticles = [];
        $originalPeriods = $periods;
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
            if ($row === null && ((int) $code > 274 || ($section === 'Остатки' && (int) substr($code, 1) > 11))) {
                continue;
            }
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
                if (($value === null && $incoming === null) || ($value !== null && $incoming !== null && BigDecimal::of((string) $value)->isEqualTo((string) $incoming))) {
                    unset($value);

                    continue;
                }
                if (! $skipExisting || $value === null) {
                    if ($section !== 'Остатки' && $section !== 'Свод') {
                        $changedArticles[$i] = true;
                    }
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
            if (($period['inflow'] === null) !== ($period['outflow'] === null)
                && ($originalPeriods[$month + 1]['inflow'] !== $period['inflow'] || $originalPeriods[$month + 1]['outflow'] !== $period['outflow'])) {
                $this->invalid('Укажите и приход, и расход за '.self::MONTHS[$month + 1].'.');
            }
            if (! empty($period['hasDetails']) && ! isset($changedArticles[$month + 1])) {
                continue;
            }
            $done = [];
            foreach (array_keys($articles) as $id) {
                $this->rollup($id, $month, $articles, $done);
            }
        }
        if ($skipExisting && ! $addedValues) {
            return;
        }
        $this->save($year, $periods, $articles, 'project');
    }

    public function save(int $year, array $periods, array $articles, string $kind, ?int $month = null): ?string
    {
        $current = DB::table('cash_flow_statements')->where('year', $year)->lockForUpdate()->first();
        $previous = $current ? [
            'periods' => json_decode($current->periods, true, flags: JSON_THROW_ON_ERROR),
            'articles' => json_decode($current->articles, true, flags: JSON_THROW_ON_ERROR),
        ] : null;
        if ($previous && json_encode($previous, JSON_THROW_ON_ERROR) === json_encode(compact('periods', 'articles'), JSON_THROW_ON_ERROR)) {
            return null;
        }
        $stamp = now();
        $revision = (string) Str::uuid();
        DB::table('cash_flow_versions')->insert([
            'revision' => $revision, 'previous_revision' => $current?->revision,
            'year' => $year, 'kind' => $kind, 'month' => $month,
            'balance_date' => $kind === 'balances' ? $periods[$month]['date'] : null,
            'previous' => $previous === null ? null : json_encode($previous, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $stamp,
        ]);
        DB::table('cash_flow_statements')->upsert([[
            'year' => $year, 'periods' => json_encode($periods, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'articles' => json_encode($articles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $stamp, 'updated_at' => $stamp, 'revision' => $revision,
        ]], ['year'], ['periods', 'articles', 'updated_at', 'revision']);

        return $revision;
    }

    private function rollup(int $id, int $month, array &$articles, array &$done): int|float|string|null
    {
        $children = $articles[$id]['children'][$month];
        if ($children && ! isset($done[$id])) {
            $sum = null;
            foreach ($children as $child) {
                $value = $this->rollup($child, $month, $articles, $done);
                if ($value !== null) {
                    $sum = ($sum ?? BigDecimal::zero())->plus((string) $value);
                }
            }
            $articles[$id]['values'][$month] = $sum?->toFloat();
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
