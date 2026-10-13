<?php

declare(strict_types=1);

namespace App\MoonShine;

use Carbon\CarbonImmutable;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Collapse;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Flex;

final class StatisticsFilters
{
    public static function make(string $url, array $filters, FormBuilder $form, array $extra = [], bool $daily = false): Box
    {
        $today = CarbonImmutable::today(config('data_entry.timezone', 'Europe/Moscow'));
        $dates = $daily
            ? ['Сегодня' => $today, 'Вчера' => $today->subDay()]
            : ['Сегодня' => $today, 'Текущий месяц' => $today->startOfMonth(), 'Квартал' => $today->startOfQuarter(), 'Год' => $today->startOfYear()];
        $buttons = [];
        $matched = false;
        foreach ($dates as $label => $start) {
            $from = $start->toDateString();
            $to = $daily ? $from : $today->toDateString();
            $query = $daily ? ['date' => $from] : ['period' => 'range', 'from' => $from, 'to' => $to];
            $active = $daily ? $filters['date'] === $from : $filters['from'] === $from && $filters['to'] === $to;
            $button = ActionButton::make($label, $url.'?'.http_build_query($query + $extra));
            if ($active && ! $matched) {
                $button->primary()->customAttributes(['aria-current' => 'true']);
            }
            $matched = $matched || $active;
            $buttons[] = $button;
        }
        $from = CarbonImmutable::parse($daily ? $filters['date'] : $filters['from'])->format('d.m.Y');
        $to = $daily ? $from : CarbonImmutable::parse($filters['to'])->format('d.m.Y');

        return Box::make('Период · '.$from.($from === $to ? '' : ' — '.$to), [
            Flex::make($buttons)->justifyAlign('start')->wrap(),
            Collapse::make('Подробный фильтр', [$form])->open(! $matched || $extra !== [])->persist(false),
        ]);
    }
}
