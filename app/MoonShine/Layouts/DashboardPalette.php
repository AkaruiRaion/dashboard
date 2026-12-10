<?php

declare(strict_types=1);

namespace App\MoonShine\Layouts;

use MoonShine\Contracts\ColorManager\PaletteContract;

final class DashboardPalette implements PaletteContract
{
    public function getDescription(): string
    {
        return 'Производственный дашборд';
    }

    public function getColors(): array
    {
        return [
            'body' => '#eef2f6',
            'primary' => '#276eaa',
            'primary-text' => '#ffffff',
            'secondary' => '#e8f2fb',
            'secondary-text' => '#154f7a',
            'success' => '#218965',
            'success-text' => '#12563d',
            'warning' => '#bb8319',
            'warning-text' => '#684005',
            'error' => '#c14646',
            'error-text' => '#852b2b',
            'info' => '#178e83',
            'info-text' => '#07564f',
            'base' => [
                'text' => '#183247',
                'stroke' => '#dce5ed',
                'default' => '#ffffff',
                50 => '#f6f8fb',
                100 => '#eef2f6',
                200 => '#dce5ed',
                300 => '#b8cadb',
                400 => '#849bae',
                500 => '#64798b',
                600 => '#526a80',
                700 => '#405b70',
                800 => '#294559',
                900 => '#183247',
            ],
        ];
    }

    public function getDarkColors(): array
    {
        return [
            'body' => '#0d1724',
            'primary' => '#6ba9e4',
            'primary-text' => '#0d1724',
            'secondary' => '#233b52',
            'secondary-text' => '#e1ebf4',
            'success' => '#62d2a6',
            'success-text' => '#e0faed',
            'warning' => '#f0c261',
            'warning-text' => '#fff5db',
            'error' => '#f08787',
            'error-text' => '#ffe8e8',
            'info' => '#52d0bb',
            'info-text' => '#defaf5',
            'base' => [
                'text' => '#e1ebf4',
                'stroke' => '#2c4054',
                'default' => '#172536',
                50 => '#1d2e42',
                100 => '#233b52',
                200 => '#2c4054',
                300 => '#405871',
                400 => '#627c95',
                500 => '#8097ae',
                600 => '#9cafc2',
                700 => '#b1c4d6',
                800 => '#c9d8e6',
                900 => '#e1ebf4',
            ],
        ];
    }
}
