<?php

declare(strict_types=1);

$field = static fn (string $label, string $type = 'text', bool $required = true, array $options = []): array => [
    'label' => $label,
    'type' => $type,
    'required' => $required,
    'options' => $options,
];
$workshops = ['ц.18', 'ц.10', 'ц.5', 'ц.17', 'ц.11', 'ц.6', 'ц.2', 'ц.9', 'ц.1', 'уч.4', 'ИЦ'];
$technicalOwner = 'Главный инженер — Главный конструктор';
$planFields = [
    'item' => $field('Изделие / работа'),
    'plan' => $field('План, шт.', 'number'),
    'fact' => $field('Факт, шт.', 'number'),
    'reason' => $field('Причина отклонения', 'textarea', false),
    'deadline' => $field('Срок устранения', 'date', false),
];

return [
    'replacements' => [
        'attendance' => ['attendance_daily'],
        'production' => ['production_plan', 'daily_output', 'shift_output'],
        'availability' => ['shift_output'],
        'trials' => ['engine_tests', 'packaging'],
        'quality' => ['quality_daily'],
        'nomenclature' => ['labor_monthly', 'labor_daily'],
        'equipment' => ['equipment_daily'],
        'emergency' => ['emergency_daily'],
    ],
    'forms' => [
        ...require __DIR__.'/data_entry_approved.php',
        'attendance' => [
            'number' => '01',
            'title' => 'Явочная численность',
            'group' => 'Персонал',
            'description' => 'Контроль явки персонала за отчётные сутки',
            'owners' => [...$workshops, 'УТК', 'ОПиМ', 'ФЭО', 'ГПА', 'ПДО', 'Главный технолог', 'Главный металлург', 'Главный механик', $technicalOwner, 'Директор по закупкам', 'ц.137'],
            'fields' => [
                'plan' => $field('Плановая численность, чел.', 'number'),
                'actual' => $field('Фактическая численность, чел.', 'number'),
                'unexcused' => $field('Неявка без уважительной причины, чел.', 'number'),
            ],
            'tables' => [],
        ],
        'quality' => [
            'number' => '02',
            'title' => 'Отчёт по качеству',
            'group' => 'Качество',
            'description' => 'Брак, съёмы и рекламации · одна запись на дату',
            'owners' => ['УТК'],
            'fields' => [
                'responsible' => $field('Ответственный'),
                'shift' => $field('Смена', 'select', true, ['За сутки', '1-я смена', '2-я смена', '3-я смена']),
            ],
            'tables' => [
                'defects' => [
                    'title' => 'Детали брака',
                    'fields' => [
                        'product' => $field('Продукт / деталь'),
                        'defect' => $field('Дефект'),
                        'department' => $field('Подразделение', 'division'),
                        'culprit' => $field('Виновник'),
                        'qty' => $field('Количество, шт.', 'number'),
                    ],
                ],
                'removals' => [
                    'title' => 'Съёмы',
                    'fields' => [
                        'product' => $field('Изделие / заводской №'),
                        'defect' => $field('Причина съёма'),
                        'department' => $field('Подразделение', 'division'),
                        'qty' => $field('Количество, шт.', 'number'),
                    ],
                ],
                'claims' => [
                    'title' => 'Рекламации',
                    'fields' => [
                        'number' => $field('Номер рекламации'),
                        'product' => $field('Продукт / деталь'),
                        'department' => $field('Подразделение', 'division'),
                        'status' => $field('Статус', 'select', true, ['Новая', 'На рассмотрении', 'Закрыта']),
                        'qty' => $field('Количество, шт.', 'number'),
                    ],
                ],
            ],
        ],
        'production' => [
            'number' => '03.1',
            'title' => 'Производство · план и факт',
            'group' => 'Производство',
            'description' => 'Выполнение графика производства и суточных заданий',
            'owners' => ['ПДО', 'ГПА', ...$workshops],
            'fields' => [
                'responsible' => $field('Ответственный'),
                'shift' => $field('Смена', 'select', true, ['За сутки', '1-я смена', '2-я смена']),
            ],
            'tables' => ['plan' => ['title' => 'Производственные задания', 'fields' => $planFields]],
        ],
        'availability' => [
            'number' => '03.2',
            'title' => 'Доступность оборудования, СТО, ТМЦ',
            'group' => 'Производство',
            'description' => 'Оборудование в ремонте и простое, дефицит ТМЦ',
            'owners' => [...$workshops, 'ц.415', 'ц.420'],
            'fields' => [],
            'tables' => [
                'resources' => [
                    'title' => 'Ограничения производства',
                    'fields' => [
                        'item' => $field('Оборудование / ресурс'),
                        'type' => $field('Тип', 'select', true, ['Оборудование', 'СТО', 'ТМЦ']),
                        'plan' => $field('План доступности, ед.', 'number'),
                        'fact' => $field('Факт доступности, ед.', 'number'),
                        'status' => $field('Состояние', 'select', true, ['В работе', 'Ремонт', 'Простой', 'Дефицит']),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                        'deadline' => $field('Срок восстановления', 'date', false),
                    ],
                ],
            ],
        ],
        'trials' => [
            'number' => '04',
            'title' => 'Испытания двигателей',
            'group' => 'Испытания',
            'description' => 'Состояние двигателей на испытании и результаты',
            'owners' => ['ГПА', 'ц.420'],
            'fields' => [],
            'tables' => [
                'engines' => [
                    'title' => 'Двигатели на испытаниях',
                    'fields' => [
                        'engine' => $field('Двигатель / заводской №'),
                        'date' => $field('Дата испытания', 'date'),
                        'state' => $field('Состояние', 'select', true, ['Запланировано', 'На испытании', 'Завершено', 'Приостановлено']),
                        'duration' => $field('Длительность, ч', 'decimal'),
                        'result' => $field('Результат'),
                        'reason' => $field('Причина невыполнения', 'textarea', false),
                    ],
                ],
            ],
        ],
        'emergency' => [
            'number' => '05',
            'title' => 'Аварийные задания',
            'group' => 'Задания',
            'description' => 'Выполнение аварийных работ, исполнители и сроки',
            'owners' => ['ПДО'],
            'fields' => [],
            'tables' => [
                'tasks' => [
                    'title' => 'Аварийные задания',
                    'fields' => [
                        'number' => $field('Номер задания'),
                        'department' => $field('Подразделение', 'division'),
                        'date' => $field('Дата задания', 'date'),
                        'executor' => $field('Исполнитель'),
                        'deadline' => $field('Срок выполнения', 'date'),
                        'status' => $field('Статус', 'select', true, ['Новое', 'В работе', 'Выполнено', 'Просрочено']),
                    ],
                ],
            ],
        ],
        'technical' => [
            'number' => '06',
            'title' => 'Технические вопросы',
            'group' => 'Технические отчёты',
            'description' => 'Решение технических вопросов по НК-86 и другим изделиям',
            'owners' => [$technicalOwner],
            'fields' => [],
            'tables' => [
                'issues' => [
                    'title' => 'Технические вопросы',
                    'fields' => [
                        'number' => $field('Номер'),
                        'topic' => $field('Тема'),
                        'date' => $field('Дата регистрации', 'date'),
                        'status' => $field('Статус', 'select', true, ['Открыт', 'В работе', 'Решён']),
                        'deadline' => $field('Срок решения', 'date'),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                    ],
                ],
            ],
        ],
        'schedules' => [
            'number' => '07',
            'title' => 'Графики АО «Самара-Металлист»',
            'group' => 'Технические отчёты',
            'description' => 'Выполнение графиков работ, сроки и отклонения',
            'owners' => [$technicalOwner],
            'fields' => [],
            'tables' => [
                'schedule' => [
                    'title' => 'Этапы графика',
                    'fields' => [
                        'item' => $field('Этап / работа'),
                        'plan' => $field('План, %', 'percent'),
                        'fact' => $field('Факт, %', 'percent'),
                        'deadline' => $field('Срок', 'date'),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                    ],
                ],
            ],
        ],
        'research' => [
            'number' => '08',
            'title' => 'Двигатели на исследовании ЛНиК',
            'group' => 'Технические отчёты',
            'description' => 'Состояние исследования, результаты и сроки окончания',
            'owners' => [$technicalOwner],
            'fields' => [],
            'tables' => [
                'research' => [
                    'title' => 'Изделия на исследовании',
                    'fields' => [
                        'engine' => $field('Двигатель'),
                        'serial' => $field('Заводской номер'),
                        'state' => $field('Состояние', 'select', true, ['Поступил', 'Исследование', 'Завершено']),
                        'start' => $field('Дата начала', 'date'),
                        'deadline' => $field('Срок окончания испытаний', 'date'),
                        'result' => $field('Результаты', 'textarea', false),
                        'returns' => $field('Количество возвратов, шт.', 'number'),
                    ],
                ],
            ],
        ],
        'equipment' => [
            'number' => '09',
            'title' => 'Отчёт по оборудованию',
            'group' => 'Обеспечение',
            'description' => 'План и факт оборудования в ремонте по подразделениям',
            'owners' => ['Главный механик'],
            'fields' => [],
            'tables' => [
                'repairs' => [
                    'title' => 'Оборудование в ремонте',
                    'fields' => [
                        'department' => $field('Подразделение', 'division'),
                        'item' => $field('Группа оборудования'),
                        'plan' => $field('План ремонта, ед.', 'number'),
                        'fact' => $field('Факт ремонта, ед.', 'number'),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                        'deadline' => $field('Срок', 'date', false),
                    ],
                ],
            ],
        ],
        'purchases' => [
            'number' => '10',
            'title' => 'Закупки ТМЦ',
            'group' => 'Обеспечение',
            'description' => 'Обеспеченность ТМЦ на план производства',
            'owners' => ['Директор по закупкам'],
            'fields' => [],
            'tables' => [
                'supplies' => [
                    'title' => 'Обеспечение материалами',
                    'fields' => [
                        'item' => $field('ТМЦ / номенклатура'),
                        'unit' => $field('Единица измерения', 'select', true, ['шт.', 'кг', 'компл.', 'м']),
                        'plan' => $field('План', 'decimal'),
                        'fact' => $field('Факт', 'decimal'),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                        'deadline' => $field('Срок поставки', 'date', false),
                    ],
                ],
            ],
        ],
        'nomenclature' => [
            'number' => '11',
            'title' => 'Номенклатурный план',
            'group' => 'Экономика',
            'description' => 'Выполнение номенклатурного плана и просрочки',
            'owners' => ['ФЭО'],
            'fields' => [],
            'tables' => [
                'nomenclature' => [
                    'title' => 'Позиции плана',
                    'fields' => [
                        'item' => $field('Номенклатура / изделие'),
                        'plan' => $field('План, шт.', 'number'),
                        'fact' => $field('Факт, шт.', 'number'),
                        'deadline' => $field('Плановый срок', 'date'),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                    ],
                ],
            ],
        ],
        'sales' => [
            'number' => '12',
            'title' => 'Реализация продукции',
            'group' => 'Экономика',
            'description' => 'План реализации, отгрузка, остаток и сроки',
            'owners' => ['ОПиМ'],
            'fields' => [],
            'tables' => [
                'sales' => [
                    'title' => 'Реализация и отгрузка',
                    'fields' => [
                        'item' => $field('Продукт'),
                        'plan' => $field('План, шт.', 'number'),
                        'fact' => $field('Факт реализации, шт.', 'number'),
                        'shipment' => $field('Отгружено, шт.', 'number'),
                        'balance' => $field('Остаток к отгрузке, шт.', 'number'),
                        'deadline' => $field('Срок отгрузки', 'date'),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                    ],
                ],
            ],
        ],
        'service' => [
            'number' => '13',
            'title' => 'Изделия в эксплуатации',
            'group' => 'Эксплуатация',
            'description' => 'График работ по обслуживанию изделий',
            'owners' => ['ОСО'],
            'fields' => [],
            'tables' => [
                'service' => [
                    'title' => 'Работы по обслуживанию',
                    'fields' => [
                        'item' => $field('Изделие / работа'),
                        'plan' => $field('План, ед.', 'number'),
                        'fact' => $field('Факт, ед.', 'number'),
                        'deadline' => $field('Срок выполнения', 'date'),
                        'reason' => $field('Причина отклонения', 'textarea', false),
                    ],
                ],
            ],
        ],
    ],
];
