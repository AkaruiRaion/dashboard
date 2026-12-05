<?php

declare(strict_types=1);
use App\Models\DataEntry\FanFactEntry;
use App\Models\DataEntry\QualityActLink;
use App\Models\DataEntry\SafetyEvent;
use App\Models\DataEntry\SszFactEntry;
use App\Models\DataEntry\SszPlanEntry;
use App\Models\EmergencyTask;
use App\MoonShine\Resources\DataEntry\EmergencyUpdateResource;
use App\MoonShine\Resources\DataEntry\FanFactResource;
use App\MoonShine\Resources\DataEntry\QualityActLinkResource;
use App\MoonShine\Resources\DataEntry\QualityPositionsResource;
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
    'archived_forms' => [
        'ssz_plan' => [
            'number' => '02', 'title' => 'ССЗ · план ПДО', 'group' => 'Производство', 'period' => 'day',
            'description' => 'Укажите общий план и применимые категории для каждого цеха за отчётные сутки.',
            'resource' => SszPlanResource::class, 'fields' => [],
            'tables' => ['shops' => ['title' => 'План по цехам', 'model' => SszPlanEntry::class, 'table' => 'entry_ssz_plans',
                'fields' => ['target_division_id' => ['label' => 'Цех / подразделение', 'type' => 'division', 'required' => true],
                    'plan' => ['label' => 'План', 'type' => 'decimal', 'scale' => 4, 'min' => 0.0001, 'required' => true], ...$sszDetailFields]]],
        ],
        'ssz_fact' => [
            'number' => '03', 'title' => 'ССЗ · факт производства', 'group' => 'Производство', 'period' => 'day',
            'description' => 'Укажите общий факт за отчётные сутки и значения по применимым категориям.',
            'resource' => SszFactResource::class, 'model' => SszFactEntry::class, 'table' => 'entry_ssz_facts',
            'fields' => ['fact' => ['label' => 'Факт', 'type' => 'decimal', 'scale' => 4, 'required' => true], ...$sszDetailFields], 'tables' => [],
        ],
        'quality_act_link' => [
            'number' => '04', 'title' => 'Качество · ссылка на акт', 'group' => 'Качество', 'period' => 'day',
            'resource' => QualityActLinkResource::class,
            'fields' => [], 'tables' => [
                'acts' => [
                    'title' => 'Связанный акт', 'model' => QualityActLink::class,
                    'table' => 'entry_quality_act_links', 'max_rows' => 1,
                    'fields' => ['record_id' => ['label' => 'Строка акта', 'type' => 'quality_act', 'required' => true]],
                ],
            ],
        ],
    ],
    'emergency_execution' => [
        'number' => '02',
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
                'unexcused' => [
                    'label' => 'Отсутствуют без уважительной причины',
                    'type' => 'number',
                    'required' => true,
                ],
                'comment' => ['label' => 'Комментарий', 'type' => 'textarea', 'required' => false],
            ],
            'tables' => [],
            'model' => 'App\\Models\\DataEntry\\AttendanceEntry',
            'table' => 'entry_attendance',
        ],
        'emergency_updates' => [
            'number' => '02', 'title' => 'Аварийные задания', 'group' => 'Задания', 'period' => 'event',
            'description' => 'Добавьте задание при его выдаче. Если за сутки заданий нет, подтверждение не требуется.',
            'resource' => EmergencyUpdateResource::class, 'fields' => [],
            'tables' => ['tasks' => ['title' => 'Карточка аварийного задания', 'max_rows' => 100, 'fields' => [
                'task_id' => ['label' => 'Задание', 'type' => 'hidden_id', 'required' => false],
                'number' => ['label' => 'Номер АЗ', 'type' => 'text', 'required' => true, 'max' => 100],
                'issue_date' => ['label' => 'Дата выдачи', 'type' => 'date', 'required' => true],
                'recipient' => ['label' => 'Адресат как в документе', 'type' => 'text', 'required' => true],
                'division_id' => ['label' => 'Подразделение', 'type' => 'task_division', 'required' => false],
                'owner' => ['label' => 'Ответственный / исполнитель', 'type' => 'text', 'required' => false],
                'summary' => ['label' => 'Краткое поручение', 'type' => 'text', 'required' => true],
                'description' => ['label' => 'Полное поручение', 'type' => 'textarea', 'required' => true, 'max' => 20000],
                'reason' => ['label' => 'Причина', 'type' => 'textarea', 'required' => false],
                'due_date' => ['label' => 'Установленный срок', 'type' => 'date', 'required' => false],
                'due_text' => ['label' => 'Текст срочности', 'type' => 'text', 'required' => false],
                'provided_division' => ['label' => 'Обеспечиваемое подразделение', 'type' => 'text', 'required' => false],
                'object' => ['label' => 'Объект / изделие / оборудование / материал', 'type' => 'text', 'required' => false],
                'source' => ['label' => 'Источник / основание', 'type' => 'textarea', 'required' => true],
                'positions_text' => ['label' => 'Позиции: объект | количество | единица | срок ГГГГ-ММ-ДД, по одной в строке', 'type' => 'textarea', 'required' => false, 'max' => 30000],
                'initial_state' => ['label' => 'Состояние', 'type' => 'select', 'required' => true, 'options' => EmergencyTask::STATES],
                'preliminary' => ['label' => 'Номер / расшифровка требуют проверки', 'type' => 'boolean', 'required' => false],
            ]]],
        ],
        'fan_daily_fact' => [
            'resource' => FanFactResource::class,
            'number' => '04', 'title' => 'Вентиляторы · суточный выпуск', 'group' => 'Производство', 'period' => 'day',
            'description' => 'Выберите строку месячного плана и укажите выпуск за отчётные сутки.',
            'fields' => [], 'tables' => ['releases' => ['title' => 'Фактический выпуск', 'table' => 'entry_fan_facts',
                'model' => FanFactEntry::class, 'fields' => [
                    'release_key' => ['label' => 'Плановая дата и изделие', 'type' => 'fan_release', 'required' => true],
                    'quantity' => ['label' => 'Выпущено за сутки, шт.', 'type' => 'number', 'required' => true],
                ]]],
        ],
        'quality_positions' => [
            'number' => '04', 'title' => 'Позиции актов брака', 'group' => 'Качество', 'period' => 'event',
            'resource' => QualityPositionsResource::class,
            'description' => 'Добавьте строки по мере поступления актов. После публикации исправить отдельную позицию может администратор.',
            'fields' => [], 'tables' => ['positions' => ['title' => 'Позиции брака', 'max_rows' => 50, 'fields' => [
                'act_date' => ['label' => 'Дата акта', 'type' => 'date', 'required' => true],
                'act_number' => ['label' => 'Номер акта', 'type' => 'text', 'required' => true],
                'division_id' => ['label' => 'Подразделение', 'type' => 'division', 'required' => true],
                'part' => ['label' => 'Обозначение детали', 'type' => 'text', 'required' => true],
                'quantity' => ['label' => 'Количество, шт.', 'type' => 'number', 'required' => true],
                'part_name' => ['label' => 'Наименование детали', 'type' => 'text', 'required' => false],
                'product' => ['label' => 'Изделие', 'type' => 'text', 'required' => false],
                'culprit' => ['label' => 'Виновник', 'type' => 'text', 'required' => false],
                'deviation_code' => ['label' => 'Код отклонения', 'type' => 'text', 'required' => false],
                'cause' => ['label' => 'Причина', 'type' => 'textarea', 'required' => false],
                'operation' => ['label' => 'Операция', 'type' => 'text', 'required' => false],
            ]]],
        ],
        'safety_events' => [
            'number' => '03',
            'title' => 'Журнал событий безопасности',
            'group' => 'Охрана труда',
            'description' => 'Добавьте происшествие, когда оно произошло или стало о нём известно.',
            'period' => 'event',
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
                        'severity' => ['label' => 'Вид / тяжесть', 'type' => 'text', 'required' => true],
                        'equipment' => ['label' => 'Оборудование', 'type' => 'text', 'required' => true],
                        'causes' => ['label' => 'Причины из акта (по одной в строке)', 'type' => 'textarea', 'required' => true],
                        'measures' => ['label' => 'Мероприятия из акта (по одному в строке, срок после знака |)', 'type' => 'textarea', 'required' => true],
                        'source_label' => ['label' => 'Источник (название документа или акта)', 'type' => 'text', 'required' => true],
                    ],
                ],
            ],
        ],
    ],
];
