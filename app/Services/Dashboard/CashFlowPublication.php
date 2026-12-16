<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class CashFlowPublication
{
    public function __construct(
        private readonly CashFlowImport $cash,
        private readonly CashFlowMonthlyWorkbook $monthly,
        private readonly CashFlowWorkbook $project,
        private readonly RegisterImportJournal $journal,
    ) {}

    /** @return array{id:int,status:string,summary:list<string>,errors:list<string>} */
    public function import(?string $path, ?string $filename, int $year, string $format, ?int $month, string $mode, int $operatorId, string $operatorName): array
    {
        $id = $this->journal->beginCashFlow($format, $filename, $operatorId, $operatorName);
        $summary = $errors = [];
        $last = null;
        try {
            $this->journal->validateCashFlow($id, $path, $filename, $year, $mode);
            $units = $format === 'project'
                ? [['sheet' => CashFlowWorkbook::SHEET, 'month' => null, 'rows' => $this->project->read($path), 'items' => []]]
                : $this->monthly->periods($path, $format, $year, $month);

            foreach ($units as $unit) {
                $context = ['year' => $year, 'month' => $unit['month'], 'sheet' => $unit['sheet']];
                try {
                    [$items, $revision] = DB::transaction(function () use ($id, $unit, $context, $format, $mode, $year): array {
                        $items = $unit['items'];
                        $revision = null;
                        if ($unit['rows']) {
                            DB::table('cash_flow_statements')->where('year', 2026)->lockForUpdate()->firstOrFail();
                            $current = DB::table('cash_flow_statements')->where('year', $year)->lockForUpdate()->first();
                            if ($format === 'project') {
                                $this->cash->apply($year, $unit['rows'], $mode === 'skip');
                                $next = DB::table('cash_flow_statements')->where('year', $year)->value('revision');
                                $revision = $next !== $current?->revision ? $next : null;
                                $items[] = ['result' => $revision ? ($current ? 'replaced' : 'added') : 'skipped', 'reason' => $revision ? 'value_changed' : 'unchanged'];
                            } else {
                                $revision = $this->merge($year, $format, $unit['month'], $unit['rows'], $mode, $items);
                            }
                        }
                        foreach ($items as &$item) {
                            $item += $context;
                            if (in_array($item['result'], ['added', 'replaced'], true)) {
                                $item['history_revision'] = $revision;
                            }
                        }
                        unset($item);
                        $this->journal->appendItems($id, $items);

                        return [$items, $revision];
                    }, 3);
                } catch (Throwable $error) {
                    $items = [$this->error($error) + $context];
                    $this->journal->appendItems($id, $items);
                    $revision = null;
                }
                $last = $revision ?? $last;
                $counts = array_count_values(array_column($items, 'result'));
                $notes = [];
                foreach ($items as $item) {
                    if ($item['result'] === 'rejected') {
                        $errors[] = $unit['sheet'].' — '.$item['message'];
                    } elseif (in_array($item['reason'], ['date_mismatch', 'ignored_sheet', 'not_selected', 'different'], true)) {
                        $notes[] = $item['message'];
                    }
                }
                $label = $unit['sheet'].($unit['month'] === 0 ? ' (начало года)' : '');
                $summary[] = sprintf('%s — добавлено %d, заменено %d, пропущено %d, отклонено %d. %s', $label,
                    $counts['added'] ?? 0, $counts['replaced'] ?? 0, $counts['skipped'] ?? 0, $counts['rejected'] ?? 0, implode(' ', array_unique($notes)));
            }
        } catch (Throwable $error) {
            $item = $this->error($error);
            $this->journal->appendItems($id, [$item + ['year' => $year, 'month' => $month]]);
            $errors[] = $item['message'];
        }
        $status = $errors ? ($last ? 'partial' : 'failed') : 'succeeded';
        $this->journal->finishCashFlow($id, $status, $last);
        $errors = array_slice(array_unique($errors), 0, 10);

        return compact('id', 'status', 'summary', 'errors');
    }

    private function error(Throwable $error): array
    {
        if (! $error instanceof ValidationException) {
            report($error);
        }

        return ['result' => 'rejected', 'reason' => 'validation',
            'message' => $error instanceof ValidationException ? $error->getMessage() : 'Ошибка обработки. Публикация периода отменена.'];
    }

    private function merge(int $year, string $format, int $month, array $rows, string $mode, array &$items): ?string
    {
        [$periods, $articles] = $this->cash->structure($year);
        $changed = false;
        $flows = $format === 'flows';
        $ids = $flows ? (new CashFlowArticles($articles))->identify($rows) : [];
        $accounts = [];
        foreach ($periods[0]['accounts'] as $index => $account) {
            $accounts[CashFlowMonthlyWorkbook::bankKey($account['bank'], $account['account'])][] = $index;
        }
        foreach ($rows as $n => $row) {
            if (! $row['values']) {
                if ($flows && $ids[$n] === null) {
                    $items[] = ['result' => 'skipped', 'reason' => 'ambiguous', 'cell' => "B$n", 'row_number' => $n,
                        'item_key' => mb_substr($row['label'], 0, 255), 'message' => 'Неоднозначная статья без сумм. Требуется сверка справочника.'];
                }

                continue;
            }
            if ($flows) {
                $key = $ids[$n];
                if ($key !== null) {
                    $this->includeArticle($articles, $rows, $ids, $n, $month);
                }
            } else {
                $n = $row['row'];
                $key = $row['key'];
                $matches = $accounts[$key] ?? [];
                if (count($matches) > 1) {
                    $key = null;
                } elseif (! $matches) {
                    $index = count($periods[0]['accounts']);
                    foreach ($periods as &$period) {
                        $period['accounts'][] = ['bank' => $row['bank'], 'account' => $row['account'], 'amounts' => [null, null, null]];
                    }
                    unset($period);
                } else {
                    $index = $matches[0];
                }
            }
            foreach ($row['values'] as $column => $amount) {
                $cell = $column.$n;
                $item = ['cell' => $cell, 'row_number' => $n, 'item_key' => mb_substr($row['label'], 0, 255), 'source_key' => $key === null ? null : "$key.$column"];
                if ($key === null) {
                    $items[] = $item + ['result' => 'rejected', 'reason' => 'ambiguous', 'message' => "$cell Неоднозначная позиция «{$row['label']}». Требуется сверка."];

                    continue;
                }
                if (! $flows) {
                    $value = &$periods[$month]['accounts'][$index]['amounts'][ord($column) - ord('D')];
                } else {
                    $field = ['C' => 'plans', 'D' => 'values', 'G' => 'offsets'][$column];
                    $articles[$key][$field] ??= array_fill(0, 12, null);
                    $value = &$articles[$key][$field][$month - 1];
                }
                $applied = $this->change($value, $amount, $mode, $item, $items);
                unset($value);
                $changed = $changed || $applied;
                if ($flows && $row['total']) {
                    $section = $row['section'];
                    if ($column === 'D') {
                        $target = &$periods[$month][$section];
                    } else {
                        $target = &$periods[$month][$field][$section];
                    }
                    $applied = $this->change($target, $amount, $mode, ['source_key' => "$section.$column", 'item_key' => "Свод · $section"] + $item, $items);
                    unset($target);
                    $changed = $changed || $applied;
                }
            }
        }
        if (! $changed) {
            if (! array_filter($rows, fn (array $row): bool => (bool) $row['values'])) {
                $items[] = ['result' => 'skipped', 'reason' => 'empty_cell', 'message' => 'Нет исходных сумм.'];
            }

            return null;
        }

        if ($flows) {
            $periods[$month]['hasDetails'] = true;
        }

        return $this->cash->save($year, $periods, $articles, $format, $month);
    }

    private function change(mixed &$value, string $amount, string $mode, array $item, array &$items): bool
    {
        $before = $value;
        $same = $before !== null && BigDecimal::of((string) $before)->isEqualTo($amount);
        $apply = ! $same && ($before === null || $mode === 'replace');
        $items[] = $item + [
            'result' => $apply ? ($before === null ? 'added' : 'replaced') : 'skipped',
            'reason' => $apply ? ($before === null ? 'missing_value' : 'value_changed') : ($same ? 'unchanged' : 'different'),
            'message' => ! $apply && ! $same ? 'Есть расхождения. Сохранены прежние значения.' : null,
            'details' => ['before' => $before, 'incoming' => $amount, 'after' => $apply ? $amount : $before],
        ];
        if ($apply) {
            $value = $amount;
        }

        return $apply;
    }

    private function includeArticle(array &$articles, array $rows, array $ids, int $n, int $month): void
    {
        $id = $ids[$n];
        $row = $rows[$n];
        $root = $row['section'] === 'inflow' ? 66 : 274;
        $new = ! isset($articles[$id]);
        if ($new) {
            $articles[$id] = [
                'section' => $row['section'], 'code' => $row['code'], 'label' => $row['label'],
                'values' => array_fill(0, 12, null), 'children' => array_fill(0, 12, null),
            ];
        }
        if (! $row['total'] && $row['code'] === '' && $id !== 120) {
            $parent = $ids[$row['parent']];
            if (! isset($articles[$parent])) {
                $this->includeArticle($articles, $rows, $ids, $row['parent'], $month);
            }
        } elseif ($id > 274) {
            $parent = $root;
        } else {
            return;
        }
        $children = &$articles[$parent]['children'][$month - 1];
        if (! in_array($id, $children ?? [], true)) {
            $children[] = $id;
        }
    }
}
