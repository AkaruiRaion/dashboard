<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\OpimRegister;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class OpimRegistersPage extends Page
{
    public function getTitle(): string
    {
        return 'Справки ОПиМ';
    }

    protected function components(): iterable
    {
        $user = MoonShineAuth::getGuard()->user();
        $entry = $user?->canEnterOpim();
        $import = $user?->canImportOpim();
        abort_unless($entry || $import, 403);
        $data = request()->validate(['sheet' => ['sometimes', 'integer'], 'position' => ['sometimes', 'string', 'max:100']]);
        $sheets = app(OpimRegister::class)->sheets();
        $sheet = $sheets->firstWhere('id', (int) ($data['sheet'] ?? 1));
        abort_if(! $sheet, 404);
        $edit = isset($data['position']) ? collect($sheet['rows'])->firstWhere('id', $data['position']) : null;
        abort_if(isset($data['position']) && ! $edit, 404);

        return [Box::make([FlexibleRender::make(view('moonshine.opim-registers', [
            ...compact('entry', 'import', 'sheets', 'sheet', 'edit'), 'pageUrl' => $this->getUrl(),
        ]))])];
    }
}
