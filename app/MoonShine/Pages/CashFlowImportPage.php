<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class CashFlowImportPage extends Page
{
    public function getTitle(): string
    {
        return 'Импорт ДДС';
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->canImportCashFlow(), 403);
        $year = request()->validate(['year' => ['sometimes', 'integer', 'between:1900,9998']])['year'] ?? DB::table('cash_flow_statements')->max('year');

        return [Box::make([FlexibleRender::make(view('moonshine.cash-flow-import', ['year' => $year]))])];
    }
}
