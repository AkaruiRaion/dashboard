<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class EngineRegisterPage extends Page
{
    public function getTitle(): string
    {
        return 'Реестр двигателей';
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->canEnterEngineRegister(), 403);
        $filter = request()->validate(['edit' => ['sometimes', 'integer', 'exists:engine_register,id'], 'search' => ['nullable', 'string', 'max:255']]);
        $edit = isset($filter['edit']) ? DB::table('engine_register')->find($filter['edit']) : null;
        $query = DB::table('engine_register')->orderBy('id');
        if ($search = $filter['search'] ?? '') {
            $query->where('engine', 'like', '%'.$search.'%')->orWhere('place', 'like', '%'.$search.'%');
        }

        return [Box::make([FlexibleRender::make(view('moonshine.engine-register', [
            'edit' => $edit, 'search' => $search, 'rows' => $query->paginate(30)->withQueryString(), 'url' => $this->getUrl(),
            'regions' => DB::table('engine_register')->whereNotNull('region')->distinct()->orderBy('region')->pluck('region'),
        ]))])];
    }
}
