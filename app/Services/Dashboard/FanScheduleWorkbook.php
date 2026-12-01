<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

class FanScheduleWorkbook extends XlsxWorksheet
{
    public const string SHEET = 'Вентиляторы';

    public const HEADERS = ['model', 'planned_date', 'plan', 'fact', 'actual_date'];

    protected const DATE_COLUMNS = [1, 4];
}
