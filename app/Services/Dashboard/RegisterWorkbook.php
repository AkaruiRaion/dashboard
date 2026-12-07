<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

class RegisterWorkbook extends XlsxWorksheet
{
    public const NAMES = ['emergency' => 'Аварийные задания', 'equipment' => 'Оборудование', 'map' => 'Карта'];

    public const OPTIONS = ['cash_entry' => 'ДДС · ручной ввод', 'kpi_entry' => 'KPI служб · ручной ввод',
        'equipment_entry' => 'Оборудование · ручной ввод'];

    public const FIELDS = [
        'emergency' => ['number' => 'Номер АЗ', 'issue_date' => 'Дата выдачи', 'recipient' => 'Адресат', 'summary' => 'Краткое поручение', 'description' => 'Полное поручение', 'owner' => 'Ответственный', 'due_date' => 'Срок', 'source' => 'Основание', 'initial_state' => 'Исходное состояние',
            'reason' => 'Причина', 'due_text' => 'Текст срочности', 'provided_division' => 'Обеспечиваемое подразделение', 'object' => 'Объект', 'preliminary' => 'Предварительное (0/1)', 'positions_text' => 'Позиции задания'],
        'equipment' => ['year' => 'Год', 'month' => 'Месяц', 'unit' => 'Код цеха', 'unit_label' => 'Название цеха', 'park' => 'Парк', 'plan' => 'План ППР', 'fact' => 'Факт ППР', 'unplanned' => 'Внеплановые ремонты', 'snapshot' => 'Дата среза'],
        'map' => ['engine' => 'Двигатель', 'place' => 'Место', 'runtime' => 'Наработка', 'area' => 'Область просмотра', 'region' => 'Страна / регион', 'city' => 'Город', 'address' => 'Адрес', 'operator' => 'Организация'],
    ];

    protected const bool PRESERVE_ROW_NUMBERS = true;

    protected const LAST_COLUMN = 'Z';

    public static function fields(string $dataset): array
    {
        return self::FIELDS[$dataset];
    }

    public function __construct(private readonly string $dataset) {}

    protected function sheetName(): string
    {
        return self::NAMES[$this->dataset];
    }

    protected function lastColumn(): string
    {
        return $this->dataset === 'map' ? chr(64 + count(self::fields('map'))) : parent::lastColumn();
    }

    protected function dateColumns(): array
    {
        return match ($this->dataset) {
            'emergency' => [1, 6], 'equipment' => [8], default => [],
        };
    }
}
