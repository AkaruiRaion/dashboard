<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\QualityQuery;
use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class QualityPositionsPage extends Page
{
    public function getTitle(): string
    {
        return 'Реестр позиций брака';
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);
        $filters = request()->validate(['position' => ['nullable', 'integer', 'min:1'], 'number' => ['nullable', 'string', 'max:255']]);
        $positions = app(QualityQuery::class)->positions();
        $pageUrl = $this->getUrl();

        if (isset($filters['position'])) {
            $position = $positions->where('id', $filters['position'])->firstOrFail();
            $revisions = DB::table('quality_position_revisions')->where('record_id', $position->id)
                ->orderByDesc('version')->get(['version', 'author_name', 'published_at']);

            return [Box::make('Позиция акта', [FlexibleRender::make(view('moonshine.quality-position-edit', [
                'fields' => app(QualityPositionRegister::class)->fields(), ...compact('position', 'revisions', 'pageUrl'),
            ]))])];
        }

        $number = $filters['number'] ?? null;
        $rows = $positions->when($number !== null, fn ($query) => $query->where('act_number', $number))
            ->orderByDesc('act_date')->orderByDesc('id')->simplePaginate(30)->withQueryString();

        return [Box::make('Опубликованные позиции', [FlexibleRender::make(view('moonshine.quality-positions', compact('rows', 'number', 'pageUrl')))])];
    }
}
