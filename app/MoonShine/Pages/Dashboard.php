<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;

class Dashboard extends Page
{
    public function getTitle(): string
    {
        return 'Оперативная обстановка';
    }

    protected function components(): iterable
    {
        return [
            FlexibleRender::make(
                view('admin.dashboard', [
                    'dashboard' => $this->dashboardData(),
                ])
            ),
        ];
    }

    /**
     * Временные данные для макета.
     * Позже здесь можно получать данные из БД / API / сервисов.
     */
    private function dashboardData(): array
    {
        return [
            'updated_at' => '17.09.2026 10:00',

            'kpi' => [
                [
                    'key' => 'production',
                    'title' => 'Производство',
                    'value' => 94.7,
                    'unit' => '%',
                    'plan' => '1 240',
                    'fact' => '1 174',
                    'delta' => '-66',
                    'status' => 'warning',
                    'icon' => 'factory',
                ],
                [
                    'key' => 'sales',
                    'title' => 'Реализация',
                    'value' => 98.2,
                    'unit' => '%',
                    'plan' => '410',
                    'fact' => '403',
                    'delta' => '-7',
                    'status' => 'success',
                    'icon' => 'chart',
                ],
                [
                    'key' => 'attendance',
                    'title' => 'Явочная численность',
                    'value' => 97.8,
                    'unit' => '%',
                    'plan' => '4 820',
                    'fact' => '4 714',
                    'delta' => '-106',
                    'status' => 'warning',
                    'icon' => 'users',
                ],
                [
                    'key' => 'quality',
                    'title' => 'Качество',
                    'value' => 98.9,
                    'unit' => '%',
                    'plan' => '—',
                    'fact' => '14',
                    'delta' => '2 проблемы',
                    'status' => 'success',
                    'icon' => 'quality',
                ],
                [
                    'key' => 'emergency',
                    'title' => 'Аварийные задания',
                    'value' => 78.6,
                    'unit' => '%',
                    'plan' => '14',
                    'fact' => '11',
                    'delta' => '2 просрочено',
                    'status' => 'danger',
                    'icon' => 'warning',
                ],
            ],

            'production' => [
                ['id' => 1, 'name' => 'Цех №1', 'plan' => 320, 'fact' => 318],
                ['id' => 2, 'name' => 'Цех №2', 'plan' => 280, 'fact' => 249],
                ['id' => 3, 'name' => 'Цех №3', 'plan' => 190, 'fact' => 192],
                ['id' => 4, 'name' => 'Цех №4', 'plan' => 260, 'fact' => 221],
                ['id' => 5, 'name' => 'Цех №5', 'plan' => 190, 'fact' => 194],
            ],

            'monthly' => [
                'days' => [
                    '01.09',
                    '03.09',
                    '05.09',
                    '07.09',
                    '09.09',
                    '11.09',
                    '13.09',
                    '15.09',
                    '17.09',
                ],
                'plan' => [
                    100,
                    100,
                    100,
                    100,
                    100,
                    100,
                    100,
                    100,
                    100,
                ],
                'fact' => [
                    98,
                    97,
                    96,
                    95,
                    94,
                    96,
                    93,
                    92,
                    91,
                ],
            ],

            'problems' => [
                [
                    'id' => 245,
                    'priority' => 'danger',
                    'title' => 'Недостаток детали 123-456',
                    'department' => 'Цех №2',
                    'responsible' => 'Иванов И.И.',
                    'deadline' => '17.09 14:00',
                    'status' => 'В работе',
                ],
                [
                    'id' => 246,
                    'priority' => 'danger',
                    'title' => 'Невыполнение суточного задания',
                    'department' => 'Цех №4',
                    'responsible' => 'Петров А.А.',
                    'deadline' => '17.09 16:00',
                    'status' => 'Просрочка',
                ],
                [
                    'id' => 247,
                    'priority' => 'warning',
                    'title' => 'Повторное испытание двигателя',
                    'department' => 'ГПА',
                    'responsible' => 'Сидоров П.П.',
                    'deadline' => '18.09 10:00',
                    'status' => 'В работе',
                ],
                [
                    'id' => 248,
                    'priority' => 'warning',
                    'title' => 'Ремонт оборудования',
                    'department' => 'Цех №3',
                    'responsible' => 'Кузнецов В.В.',
                    'deadline' => '18.09 12:00',
                    'status' => 'В работе',
                ],
            ],

            'emergency_statuses' => [
                ['name' => 'Выполнено', 'value' => 11],
                ['name' => 'В работе', 'value' => 1],
                ['name' => 'Просрочено', 'value' => 2],
            ],
        ];
    }
}