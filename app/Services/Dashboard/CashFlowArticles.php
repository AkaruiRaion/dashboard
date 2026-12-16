<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

class CashFlowArticles
{
    private array $codes = [];

    private array $children = [];

    private array $names = [];

    private array $publishedChildren = [];

    public function __construct(array $articles)
    {
        foreach ($articles as $id => $article) {
            $section = $article['section'] ?? ($id <= 66 ? 'inflow' : 'outflow');
            $code = self::code($article['code']);
            $this->names[$id] = CashFlowMonthlyWorkbook::normalize($article['label']);
            if ($code !== '') {
                $this->codes[$section][$code][] = $id;
            }
            foreach ($article['children'] as $children) {
                foreach ($children ?? [] as $child) {
                    if ($articles[$child]['code'] === '') {
                        foreach (['values', 'plans', 'offsets'] as $metric) {
                            if (array_filter($articles[$child][$metric] ?? [], static fn (mixed $value): bool => $value !== null)) {
                                $this->publishedChildren[$id][$child] = true;
                            }
                        }
                        $this->children[$id][CashFlowMonthlyWorkbook::normalize($articles[$child]['label'])][$child] = true;
                    }
                }
            }
        }
        // In the project template the first group lacks a code and the second shares its child's code.
        $this->codes['outflow']['р10-1000'] = [179];
        $this->codes['outflow']['в1'] = [271];
        $this->codes['outflow']['в1.1'] = [272];
    }

    private static function code(string $value): string
    {
        return rtrim(str_replace(' ', '', CashFlowMonthlyWorkbook::normalize($value)), '.');
    }

    /** @return array<int,?int> Excel row to stable article ID, null for unresolved rows. */
    public function identify(array $rows): array
    {
        $ids = $seen = [];
        foreach ($rows as $n => $row) {
            $section = $row['section'];
            $name = CashFlowMonthlyWorkbook::normalize($row['label']);
            $code = self::code($row['code']);
            $parent = $ids[$row['parent']] ?? null;
            if ($row['total']) {
                $id = $section === 'inflow' ? 66 : 274;
            } elseif ($code !== '') {
                $matches = $this->codes[$section][$code] ?? [];
                if (! $matches) {
                    $id = $this->newId("$section|$code");
                } elseif (count($matches) === 1) {
                    $id = $matches[0];
                } else {
                    $id = $this->unique(array_filter($matches, fn (int $id): bool => $this->names[$id] === $name));
                }
            } elseif ($section === 'outflow' && $name === $this->names[120]) {
                $id = 120;
            } elseif ($parent) {
                $matches = array_keys($this->children[$parent][$name] ?? []);
                $id = $matches ? $this->unique($matches) : $this->newId("$section|$parent|$name");
            } else {
                $id = null;
            }
            if ($id !== null) {
                $seen[$id][] = $n;
            }
            $ids[$n] = $id;
        }
        foreach ($rows as $n => $row) {
            $parent = $ids[$row['parent']] ?? null;
            $child = ! $row['total'] && $row['code'] === '' && $ids[$n] !== 120;
            $possibleRename = $child && ! isset($this->names[$ids[$n]]) && array_diff_key($this->publishedChildren[$parent] ?? [], $seen);
            if (count($seen[$ids[$n]] ?? []) > 1 || ($child && ! $parent) || $possibleRename) {
                $ids[$n] = null;
            }
        }

        return $ids;
    }

    private function unique(array $matches): ?int
    {
        return count($matches) === 1 ? reset($matches) : null;
    }

    private function newId(string $key): ?int
    {
        $id = 1000 + (int) hexdec(substr(hash('sha256', $key), 0, 12));

        return isset($this->names[$id]) ? null : $id;
    }
}
