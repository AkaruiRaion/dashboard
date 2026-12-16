<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

class CashFlowWorkbook extends XlsxWorksheet
{
    public const string SHEET = 'Данные ДДС';

    protected const bool WRITE_DECIMAL_AMOUNTS = true;
}
