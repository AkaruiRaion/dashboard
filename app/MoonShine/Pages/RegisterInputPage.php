<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\MonthlyRegisterEntry;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Validation\Rule;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class RegisterInputPage extends Page
{
    public function getTitle(): string
    {
        return 'Ручной ввод по разделам';
    }

    protected function components(): iterable
    {
        $requestedDataset = request()->query('dataset');
        abort_if(request()->query('mode') === 'import' || (is_string($requestedDataset) && isset(RegisterWorkbook::NAMES[$requestedDataset])), 404);
        $user = MoonShineAuth::getGuard()->user();
        $allowed = array_intersect_key(RegisterWorkbook::OPTIONS, array_flip($user->registerInputs()));
        abort_if(! $allowed, 403);
        $data = request()->validate(['dataset' => ['sometimes', Rule::in(array_keys($allowed))],
            'year' => ['sometimes', 'integer', 'between:1900,9998'], 'month' => ['sometimes', 'integer', 'between:0,12']]);
        $dataset = $data['dataset'] ?? array_key_first($allowed);
        $year = (int) ($data['year'] ?? now('Europe/Moscow')->year);
        $month = (int) ($data['month'] ?? now('Europe/Moscow')->month);
        if ($dataset !== 'cash_entry') {
            $month = max(1, $month);
        }
        $monthly = in_array($dataset, ['cash_entry', 'kpi_entry'], true);
        $grid = $monthly ? app(MonthlyRegisterEntry::class)->grid($dataset, $year, $month) : null;

        return [Box::make([FlexibleRender::make(view('moonshine.register-input', [
            ...compact('allowed', 'dataset', 'year', 'month', 'grid'), 'url' => $this->getUrl(),
        ]))])];
    }
}
