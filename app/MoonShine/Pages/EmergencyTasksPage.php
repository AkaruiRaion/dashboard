<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\Division;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Database\Eloquent\Builder;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class EmergencyTasksPage extends Page
{
    public function getTitle(): string
    {
        return 'Аварийные задания';
    }

    public static function canRegister(?MoonshineUser $user): bool
    {
        return $user?->canAccessAdmin() && ($user->isSuperUser()
            || app(DataEntryService::class)->scopeAssignments($user)->where('form_key', 'emergency_updates')->exists());
    }

    protected function components(): iterable
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless(self::canRegister($user), 403);

        return [Box::make([FlexibleRender::make(view('moonshine.emergency-tasks', [
            'tasks' => EmergencyTask::query()->when(! $user->isSuperUser(), fn (Builder $query): Builder => $query->where('division_id', $user->division_id))
                ->orderByDesc('issue_date')->orderByDesc('id')->paginate(50),
            'divisions' => Division::query()->when(! $user->isSuperUser(), fn (Builder $query): Builder => $query->whereKey($user->division_id))
                ->orderBy('name')->pluck('name', 'id'),
            'states' => EmergencyTask::STATES, 'user' => $user,
            'entryUrl' => app(DataEntryPage::class)->entryUrl(),
        ]))])];
    }
}
