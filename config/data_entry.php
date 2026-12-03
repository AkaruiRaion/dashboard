<?php

declare(strict_types=1);
use App\Models\DataEntry\QualityActLink;
use App\Models\DataEntry\SafetyEvent;
use App\Models\DataEntry\SszFactEntry;
use App\Models\DataEntry\SszPlanEntry;
use App\MoonShine\Resources\DataEntry\QualityActLinkResource;
use App\MoonShine\Resources\DataEntry\SafetyEventsResource;
use App\MoonShine\Resources\DataEntry\SszFactResource;
use App\MoonShine\Resources\DataEntry\SszPlanResource;

$sszCategories = [
    'manufacture' => 'Изготовление', 'new_parts' => 'Нов. детали — НК-16-18СТ', 'repair' => 'Рем. ПП — НК-16-18СТ',
    'nk38' => 'НК-38СТ', 'fan' => 'Вентилятор', 'nk86' => 'НК-86', 'otp_make' => 'О.Т.П. — Изгот.', 'otp_delivery' => 'О.Т.П. — Сдача',
];
$sszDetailFields = array_map(static fn (string $label): array => ['label' => $label, 'type' => 'decimal', 'scale' => 4, 'required' => false], $sszCategories);
$sszDetailFields += [
    'correction' => ['label' => 'Корректировка', 'type' => 'decimal', 'min' => -1000000000, 'scale' => 4, 'required' => false],
    'correction_reason' => ['label' => 'Причина корректировки', 'type' => 'textarea', 'required' => false],
    'deviation' => ['label' => 'Отклонение от ССЗ', 'type' => 'textarea', 'required' => false],
    'oun' => ['label' => 'ОУН', 'type' => 'textarea', 'required' => false],
];

return [
    'timezone' => env('DATA_ENTRY_TIMEZONE', 'Europe/Moscow'),
    'launch_date' => env('REPORTING_LAUNCH_DATE'),
    'ssz_categories' => $sszCategories,
    'emergency_updates_enabled' => false,
    'forms' => [
        'attendance_daily' => [
            'number' => '01',
            'title' => 'Явочная численность',
            'group' => 'Персонал',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\AttendanceResource',
            'fields' => [
                'plan' => [
                    'label' => 'Плановая численность',
                    'min' => 1,
                    'type' => 'number',
                    'required' => true,
                ],
                'actual' => [
                    'label' => 'Фактическая численность',
                    'type' => 'number',
                    'required' => true,
                ],
                'absent' => [
                    'label' => 'Отсутствуют',
                    'type' => 'number',
                    'required' => true,
                ],
                'unexcused' => [
                    'label' => 'Отсутствуют без уважительной причины',
                    'type' => 'number',
                    'required' => true,
                ],
            ],
            'tables' => [],
            'model' => 'App\\Models\\DataEntry\\AttendanceEntry',
            'table' => 'entry_attendance',
        ],
        'ssz_plan' => [
            'number' => 'ССЗ.П', 'title' => 'ССЗ · план ПДО', 'group' => 'Производство', 'period' => 'day',
            'description' => 'Укажите общий план и применимые категории для каждого цеха за отчётные сутки.',
            'resource' => SszPlanResource::class, 'fields' => [],
            'tables' => ['shops' => ['title' => 'План по цехам', 'model' => SszPlanEntry::class, 'table' => 'entry_ssz_plans',
                'fields' => ['target_division_id' => ['label' => 'Цех / подразделение', 'type' => 'division', 'required' => true],
                    'plan' => ['label' => 'План', 'type' => 'decimal', 'scale' => 4, 'min' => 0.0001, 'required' => true], ...$sszDetailFields]]],
        ],
        'ssz_fact' => [
            'number' => 'ССЗ.Ф', 'title' => 'ССЗ · факт производства', 'group' => 'Производство', 'period' => 'day',
            'description' => 'Укажите общий факт за отчётные сутки и значения по применимым категориям.',
            'resource' => SszFactResource::class, 'model' => SszFactEntry::class, 'table' => 'entry_ssz_facts',
            'fields' => ['fact' => ['label' => 'Факт', 'type' => 'decimal', 'scale' => 4, 'required' => true], ...$sszDetailFields], 'tables' => [],
        ],
        'production_plan' => [
            'number' => '02',
            'title' => 'План-график производства',
            'group' => 'Производство',
            'description' => 'План-график на месяц. Укажите даты применимых к изделию этапов: сборка, ПСИ, отгрузка.',
            'period' => 'month',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\ProductionPlanResource',
            'fields' => [],
            'tables' => [
                'items' => [
                    'model' => 'App\\Models\\DataEntry\\ProductionPlanItem',
                    'table' => 'entry_production_plan_items',
                    'title' => 'Изделия и этапы',
                    'fields' => [
                        'product_division_id' => [
                            'label' => 'Направление изделий',
                            'type' => 'product_division',
                            'required' => true,
                        ],
                        'product_type_id' => [
                            'label' => 'Продукция',
                            'type' => 'product_type',
                            'required' => true,
                        ],
                        'identifier' => [
                            'label' => 'Изделие / индивидуальный номер / партия',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'kind' => [
                            'label' => 'Тип производства',
                            'type' => 'select',
                            'required' => true,
                            'options' => [
                                'Новое',
                                'Ремонт',
                            ],
                        ],
                        'plan' => [
                            'label' => 'План',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'fact' => [
                            'label' => 'Факт',
                            'type' => 'number',
                            'required' => false,
                        ],
                        'assembly_start' => [
                            'label' => 'Начало сборки',
                            'type' => 'date',
                            'required' => false,
                        ],
                        'assembly_end' => [
                            'label' => 'Окончание сборки',
                            'type' => 'date',
                            'required' => false,
                        ],
                        'testing_start' => [
                            'label' => 'Начало ПСИ',
                            'type' => 'date',
                            'required' => false,
                        ],
                        'testing_end' => [
                            'label' => 'Окончание ПСИ',
                            'type' => 'date',
                            'required' => false,
                        ],
                        'shipment_date' => [
                            'label' => 'Начало отгрузки',
                            'type' => 'date',
                            'required' => false,
                        ],
                        'actual_shipment_date' => [
                            'label' => 'Окончание отгрузки',
                            'type' => 'date',
                            'required' => false,
                        ],
                    ],
                ],
            ],
        ],
        'daily_output_plan' => [
            'number' => '03.1',
            'title' => 'Сдача товарной продукции',
            'group' => 'Производство',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\DailyOutputPlanResource',
            'fields' => [
                'positions_plan' => [
                    'label' => 'План, позиций',
                    'type' => 'number',
                    'required' => true,
                ],
                'hours_plan' => [
                    'label' => 'План, нормо-часов',
                    'type' => 'hours',
                    'required' => true,
                ],
            ],
            'tables' => [],
            'model' => 'App\\Models\\DataEntry\\DailyOutputPlan',
            'table' => 'entry_daily_output_plans',
        ],
        'daily_output' => [
            'number' => '03.2',
            'title' => 'Сдача товарной продукции',
            'group' => 'Производство',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\DailyOutputResource',
            'fields' => [
                'positions_fact' => [
                    'label' => 'Факт, позиций',
                    'type' => 'number',
                    'required' => true,
                ],
                'hours_fact' => [
                    'label' => 'Факт, нормо-часов',
                    'type' => 'hours',
                    'required' => true,
                ],
            ],
            'tables' => [],
            'model' => 'App\\Models\\DataEntry\\DailyOutputEntry',
            'table' => 'entry_daily_outputs',
        ],
        'shift_output' => [
            'number' => '04.1',
            'title' => 'Выполнение суточного задания по сменам',
            'group' => 'Производство',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\ShiftOutputResource',
            'fields' => [],
            'tables' => [
                'shifts' => [
                    'model' => 'App\\Models\\DataEntry\\ShiftOutputEntry',
                    'table' => 'entry_shift_outputs',
                    'title' => 'Смены',
                    'fields' => [
                        'shift' => [
                            'label' => 'Смена',
                            'type' => 'select',
                            'required' => true,
                            'options' => [
                                '1',
                                '2',
                            ],
                        ],
                        'new_plan' => [
                            'label' => 'Новые: план, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'new_fact' => [
                            'label' => 'Новые: факт, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'repair_plan' => [
                            'label' => 'Ремонт: план, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'repair_fact' => [
                            'label' => 'Ремонт: факт, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'deviations' => [
                            'label' => 'Количество отклонений',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'reason' => [
                            'label' => 'Причины невыполнения',
                            'type' => 'textarea',
                            'required' => false,
                        ],
                        'responsible' => [
                            'label' => 'Виновные',
                            'type' => 'text',
                            'required' => false,
                        ],
                    ],
                ],
            ],
        ],
        'shift_output_pdo' => [
            'number' => '04.2',
            'title' => 'Выполнение суточного задания по сменам',
            'group' => 'Производство',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\ShiftOutputPdoResource',
            'fields' => [],
            'tables' => [
                'shifts' => [
                    'model' => 'App\\Models\\DataEntry\\ShiftOutputPdoEntry',
                    'table' => 'entry_shift_outputs_pdo',
                    'title' => 'Смены',
                    'fields' => [
                        'shift' => [
                            'label' => 'Смена',
                            'type' => 'select',
                            'required' => true,
                            'options' => [
                                '1',
                                '2',
                            ],
                        ],
                        'plan' => [
                            'label' => 'План, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'fact' => [
                            'label' => 'Факт, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'deviation' => [
                            'label' => 'Отклонение, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'correction' => [
                            'label' => 'Корректировка, позиций',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'reason' => [
                            'label' => 'Причины корректировок',
                            'type' => 'textarea',
                            'required' => false,
                        ],
                        'correction_deadline' => [
                            'label' => 'Сроки по скорректированным позициям',
                            'type' => 'date',
                            'required' => false,
                        ],
                        'problematic_questions' => [
                            'label' => 'Проблемные вопросы',
                            'type' => 'textarea',
                            'required' => false,
                        ],
                        'work_date' => [
                            'label' => 'Дата проработки',
                            'type' => 'date',
                            'required' => false,
                        ],
                        'with_whom_discussed' => [
                            'label' => 'С кем прорабатывался вопрос',
                            'type' => 'textarea',
                            'required' => false,
                        ],
                    ],
                ],
            ],
        ],
        'engine_tests' => [
            'number' => '05',
            'title' => 'Двигатели на испытании',
            'group' => 'Производство',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\EngineTestResource',
            'fields' => [],
            'tables' => [
                'engines' => [
                    'model' => 'App\\Models\\DataEntry\\EngineTestEntry',
                    'table' => 'entry_engine_tests',
                    'title' => 'Испытания двигателей',
                    'fields' => [
                        'engine_number' => [
                            'label' => '№ двигателя',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'plan' => [
                            'label' => 'План',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'fact' => [
                            'label' => 'Факт',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'state' => [
                            'label' => 'Состояние',
                            'type' => 'select',
                            'required' => true,
                            'options' => [
                                'На испытании',
                                'Снят с испытания',
                                'Прошел испытания',
                                'Направлен на испытание',
                            ],
                        ],
                        'removal_reason' => [
                            'label' => 'Причины снятия',
                            'type' => 'textarea',
                            'required' => false,
                        ],
                        'responsible' => [
                            'label' => 'Виновные',
                            'type' => 'text',
                            'required' => false,
                        ],
                        'measures' => [
                            'label' => 'Принятые меры',
                            'type' => 'textarea',
                            'required' => false,
                        ],
                        'deadline' => [
                            'label' => 'Срок выполнения',
                            'type' => 'date',
                            'required' => false,
                        ],
                    ],
                ],
            ],
        ],
        'packaging' => [
            'number' => '06',
            'title' => 'Упаковка транспортных мест',
            'group' => 'Производство',
            'description' => 'План и факт — за выбранный день. Всего и осталось — состояние заказа на конец дня.',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\PackagingResource',
            'fields' => [],
            'tables' => [
                'packages' => [
                    'model' => 'App\\Models\\DataEntry\\PackagingEntry',
                    'table' => 'entry_packaging',
                    'title' => 'Упаковка по заказам',
                    'fields' => [
                        'station' => [
                            'label' => 'Компрессорная станция',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'plan' => [
                            'label' => 'План за день, ТМ',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'fact' => [
                            'label' => 'Факт за день, ТМ',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'total' => [
                            'label' => 'Всего ТМ по заказу',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'remaining' => [
                            'label' => 'Осталось транспортных мест по заказу',
                            'type' => 'number',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        ],
        'quality_act_link' => [
            'number' => '07.А', 'title' => 'Качество · ссылка на акт', 'group' => 'Качество', 'period' => 'day',
            'resource' => QualityActLinkResource::class,
            'fields' => [], 'tables' => [
                'acts' => [
                    'title' => 'Связанный акт', 'model' => QualityActLink::class,
                    'table' => 'entry_quality_act_links', 'max_rows' => 1,
                    'fields' => ['record_id' => ['label' => 'Строка акта', 'type' => 'quality_act', 'required' => true]],
                ],
            ],
        ],
        'quality_daily' => [
            'number' => '07',
            'title' => 'Отчёт по качеству',
            'group' => 'Качество',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\QualityReportResource',
            'fields' => [],
            'tables' => [
                'defects' => [
                    'model' => 'App\\Models\\DataEntry\\QualityDefect',
                    'table' => 'entry_quality_defects',
                    'title' => 'Брак',
                    'fields' => [
                        'nomen_division_id' => [
                            'label' => 'Подразделение',
                            'type' => 'nomen_division',
                            'required' => true,
                        ],
                        'designation' => [
                            'label' => 'Обозначение',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'name' => [
                            'label' => 'Наименование',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'quantity' => [
                            'label' => 'Количество',
                            'type' => 'number',
                            'required' => true,
                        ],
                    ],
                ],
                'removals' => [
                    'model' => 'App\\Models\\DataEntry\\QualityRemoval',
                    'table' => 'entry_quality_removals',
                    'title' => 'Съём с ПСИ',
                    'fields' => [
                        'engine_number' => [
                            'label' => 'Индивидуальный номер изделия',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'removed_at' => [
                            'label' => 'Дата снятия',
                            'type' => 'date',
                            'required' => true,
                        ],
                        'reason' => [
                            'label' => 'Причина съёма',
                            'type' => 'textarea',
                            'required' => true,
                        ],
                    ],
                ],
                'stoppages' => [
                    'model' => 'App\\Models\\DataEntry\\AcceptanceStoppage',
                    'table' => 'entry_acceptance_stoppages',
                    'title' => 'Остановка приёмки',
                    'fields' => [
                        'nomen_division_id' => [
                            'label' => 'Подразделение',
                            'type' => 'nomen_division',
                            'required' => true,
                        ],
                        'reason' => [
                            'label' => 'Причина',
                            'type' => 'textarea',
                            'required' => true,
                        ],
                        'initiator' => [
                            'label' => 'Инициатор',
                            'type' => 'select',
                            'required' => true,
                            'options' => [
                                'Военный заказчик',
                                'УТК',
                                'Газнадзор',
                            ],
                        ],
                    ],
                ],
                'withdrawals' => [
                    'model' => 'App\\Models\\DataEntry\\EngineWithdrawal',
                    'table' => 'entry_engine_withdrawals',
                    'title' => 'Двигатели, снятые с эксплуатации',
                    'fields' => [
                        'engine_number' => [
                            'label' => 'Номер изделия',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'stopped_at' => [
                            'label' => 'Дата остановки',
                            'type' => 'date',
                            'required' => true,
                        ],
                        'operating_hours' => [
                            'label' => 'Наработка, часов',
                            'type' => 'hours',
                            'required' => true,
                        ],
                        'reason' => [
                            'label' => 'Причина',
                            'type' => 'textarea',
                            'required' => true,
                        ],
                    ],
                ],
                'measures' => [
                    'model' => 'App\\Models\\DataEntry\\QualityMeasureBalance',
                    'table' => 'entry_quality_measures',
                    'title' => 'Мероприятия на контроле УТК',
                    'fields' => [
                        'nomen_division_id' => [
                            'label' => 'Подразделение',
                            'type' => 'nomen_division',
                            'required' => true,
                        ],
                        'unfulfilled' => [
                            'label' => 'Количество невыполненных пунктов',
                            'type' => 'number',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        ],
        'labor_monthly' => [
            'number' => '08',
            'title' => 'Месячный план производства в нормо-часах',
            'group' => 'Номенклатурный план',
            'description' => 'Укажите месячный план в нормо-часах напротив каждого подразделения. При отсутствии плана укажите 0.',
            'period' => 'month',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\LaborPlanResource',
            'fields' => [],
            'tables' => [
                'divisions' => [
                    'model' => 'App\\Models\\DataEntry\\LaborMonthlyPlan',
                    'table' => 'entry_labor_monthly_plans',
                    'title' => 'Подразделения номенклатурного плана',
                    'fields' => [
                        'nomen_division_id' => [
                            'label' => 'Подразделение номенклатурного плана',
                            'type' => 'nomen_division',
                            'required' => true,
                        ],
                        'planned_hours' => [
                            'label' => 'План месяца, нормо-часов',
                            'type' => 'hours',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        ],
        'labor_daily' => [
            'number' => '09',
            'title' => 'Выполнение объёма производства в нормо-часах',
            'group' => 'Номенклатурный план',
            'description' => 'Укажите план и факт за выбранные сутки в нормо-часах напротив каждого подразделения. При отсутствии объёма укажите 0.',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\LaborOutputResource',
            'fields' => [],
            'tables' => [
                'divisions' => [
                    'model' => 'App\\Models\\DataEntry\\LaborDailyEntry',
                    'table' => 'entry_labor_daily',
                    'title' => 'Подразделения номенклатурного плана',
                    'fields' => [
                        'nomen_division_id' => [
                            'label' => 'Подразделение номенклатурного плана',
                            'type' => 'nomen_division',
                            'required' => true,
                        ],
                        'planned_hours' => [
                            'label' => 'План за сутки, нормо-часов',
                            'type' => 'hours',
                            'required' => true,
                        ],
                        'actual_hours' => [
                            'label' => 'Факт за сутки, нормо-часов',
                            'type' => 'hours',
                            'required' => true,
                        ],
                        'reason' => [
                            'label' => 'Причина отклонения',
                            'type' => 'textarea',
                            'required' => false,
                        ],
                    ],
                ],
            ],
        ],
        'equipment_daily' => [
            'number' => '10.1',
            'title' => 'Состояние оборудования — ответственный',
            'group' => 'Оборудование',
            'description' => 'Одна строка на подразделение. Заполняйте только при изменении состояния: данные действуют с выбранной даты до следующего заполненного отчёта. Простой в форме подразделения соответствует внеплановому ремонту.',
            'reporting_description' => 'Для каждого подразделения укажите одну строку. Простой в форме подразделения соответствует внеплановому ремонту.',
            'period' => 'state',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\EquipmentReportResource',
            'fields' => [],
            'tables' => [
                'equipment' => [
                    'model' => 'App\\Models\\DataEntry\\EquipmentDailyState',
                    'table' => 'entry_equipment_daily',
                    'title' => 'Оборудование по подразделениям',
                    'fields' => [
                        'nomen_division_id' => ['label' => 'Номенклатурное подразделение', 'type' => 'nomen_division', 'required' => true],
                        'total' => ['label' => 'Всего оборудования', 'type' => 'number', 'required' => true],
                        'planned_repair' => ['label' => 'В плановом ремонте', 'type' => 'number', 'required' => true],
                        'unplanned_repair' => ['label' => 'Во внеплановом ремонте / простое', 'type' => 'number', 'required' => true],
                    ],
                ],
            ],
        ],
        'equipment_daily_division' => [
            'number' => '10.2',
            'title' => 'Состояние оборудования — подразделение',
            'group' => 'Оборудование',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\EquipmentDivisionResource',
            'fields' => [
                'nomen_division_id' => ['label' => 'Номенклатурное подразделение', 'type' => 'nomen_division', 'required' => true],
                'total' => [
                    'label' => 'Всего оборудования в цехе',
                    'type' => 'number',
                    'required' => true,
                ],
                'repair' => [
                    'label' => 'В ремонте',
                    'type' => 'number',
                    'required' => true,
                ],
                'idle' => [
                    'label' => 'В простое',
                    'type' => 'number',
                    'required' => true,
                ],
            ],
            'tables' => [],
            'model' => 'App\\Models\\DataEntry\\EquipmentDivisionState',
            'table' => 'entry_equipment_divisions',
        ],
        'emergency_updates' => [
            'number' => '11.1',
            'title' => 'Аварийные задания — ежедневные сообщения',
            'group' => 'Задания',
            'description' => 'Доклад по заданию или отдельной позиции. Накопленный факт указывается на отчётную дату, а не за сутки.',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\EmergencyUpdateResource',
            'fields' => [],
            'tables' => [
                'updates' => [
                    'model' => 'App\\Models\\DataEntry\\EmergencyUpdate',
                    'table' => 'entry_emergency_updates',
                    'title' => 'Ежедневные сообщения об исполнении АЗ',
                    'fields' => [
                        'task_id' => ['label' => 'Аварийное задание', 'type' => 'emergency_task', 'required' => true],
                        'position_number' => ['label' => 'Номер позиции (пусто — задание целиком)', 'type' => 'number', 'min' => 1, 'required' => false],
                        'state' => ['label' => 'Состояние / тип сообщения', 'type' => 'select', 'required' => true,
                            'options' => ['Без изменений', 'Нет сведений', 'В работе', 'Выполнено частично', 'Выполнено', 'Доклад не представлен', 'Новых АЗ не было']],
                        'done' => ['label' => 'Что сделано', 'type' => 'textarea', 'required' => false],
                        'cumulative' => ['label' => 'Выполнено всего на отчётную дату', 'type' => 'decimal', 'scale' => 3, 'required' => false],
                        'actual_date' => ['label' => 'Дата фактического действия', 'type' => 'date', 'required' => false],
                        'expected_date' => ['label' => 'Ожидаемая дата (прогноз)', 'type' => 'date', 'required' => false],
                        'remaining' => ['label' => 'Оставшаяся работа / препятствие', 'type' => 'textarea', 'required' => false],
                        'new_due_date' => ['label' => 'Новый установленный срок', 'type' => 'date', 'required' => false],
                        'due_basis' => ['label' => 'Основание изменения срока', 'type' => 'textarea', 'required' => false],
                        'basis' => ['label' => 'Основание сообщения', 'type' => 'textarea', 'required' => true],
                    ],
                ],
            ],
        ],
        'emergency_daily' => [
            'number' => '11',
            'title' => 'Исполнение аварийных заданий (прежняя сводная форма)',
            'group' => 'Задания',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\EmergencyReportResource',
            'fields' => [],
            'tables' => [
                'tasks' => [
                    'model' => 'App\\Models\\DataEntry\\EmergencySummary',
                    'table' => 'entry_emergency_summaries',
                    'title' => 'Аварийные задания, выданные подразделению',
                    'fields' => [
                        'issuer_division_id' => [
                            'label' => 'Кем выданы АЗ',
                            'type' => 'division',
                            'required' => true,
                        ],
                        'quantity' => [
                            'label' => 'Количество АЗ',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'state' => [
                            'label' => 'Состояние',
                            'type' => 'select',
                            'required' => true,
                            'options' => [
                                'Новое',
                                'В работе',
                                'Выполнено',
                                'Просрочено',
                            ],
                        ],
                        'deadline' => [
                            'label' => 'Срок выполнения',
                            'type' => 'date',
                            'required' => true,
                        ],
                        'manager' => [
                            'label' => 'Руководитель, не выполнивший АЗ',
                            'type' => 'text',
                            'required' => false,
                        ],
                    ],
                ],
            ],
        ],
        'material_resource' => [
            'number' => '12',
            'title' => 'Дефицит материальных ресурсов',
            'group' => 'Производство',
            'description' => '',
            'period' => 'day',
            'resource' => 'App\\MoonShine\\Resources\\DataEntry\\MaterialResourceResource',
            'fields' => [],
            'tables' => [
                'materials' => [
                    'model' => 'App\\Models\\DataEntry\\MaterialResourceEntry',
                    'table' => 'entry_material_resources',
                    'title' => 'Материальные ресурсы',
                    'fields' => [
                        'nomen_division_id' => [
                            'label' => 'Подразделение',
                            'type' => 'nomen_division',
                            'required' => true,
                        ],
                        'designation' => [
                            'label' => 'Обозначение детали',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'quantity' => [
                            'label' => 'Кол-во деталей по плану',
                            'type' => 'number',
                            'required' => true,
                        ],
                        'material' => [
                            'label' => 'Материал',
                            'type' => 'text',
                            'required' => true,
                        ],
                        'deficit' => [
                            'label' => 'Дефицит материала, ед.',
                            'type' => 'number',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        ],

        'safety_events' => [
            'number' => '14',
            'title' => 'Журнал событий безопасности',
            'group' => 'Охрана труда',
            'description' => 'Ежедневно подтвердите отсутствие происшествий или внесите событие по мере необходимости. Чтобы дополнить ранее опубликованное событие актом, укажите тот же номер и заполните актуальную карточку целиком.',
            'period' => 'day',
            'resource' => SafetyEventsResource::class,
            'fields' => [],
            'tables' => [
                'events' => [
                    'title' => 'События безопасности',
                    'table' => 'entry_safety_events',
                    'model' => SafetyEvent::class,
                    'fields' => [
                        'event_number' => ['label' => 'Номер события в журнале подразделения', 'type' => 'text', 'required' => true],
                        'event_date' => ['label' => 'Дата происшествия', 'type' => 'date', 'required' => true],
                        'description' => ['label' => 'Обстоятельства', 'type' => 'textarea', 'required' => true],
                        'severity' => ['label' => 'Вид / тяжесть', 'type' => 'text', 'required' => false],
                        'equipment' => ['label' => 'Оборудование', 'type' => 'text', 'required' => false],
                        'causes' => ['label' => 'Причины из акта (по одной в строке)', 'type' => 'textarea', 'required' => false],
                        'measures' => ['label' => 'Мероприятия из акта (по одному в строке, срок после знака |)', 'type' => 'textarea', 'required' => false],
                        'document_number' => ['label' => 'Номер акта', 'type' => 'text', 'required' => false],
                        'document_date' => ['label' => 'Дата акта', 'type' => 'date', 'required' => false],
                        'document_form' => ['label' => 'Форма акта', 'type' => 'text', 'required' => false],
                        'source_label' => ['label' => 'Источник', 'type' => 'text', 'required' => false],
                    ],
                ],
            ],
        ],
    ],
];
