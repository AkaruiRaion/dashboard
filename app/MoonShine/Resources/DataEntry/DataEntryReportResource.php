<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry;

use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Resources\DataEntry\Pages\DataEntryReportFormPage;
use App\MoonShine\Resources\DataEntry\Pages\DataEntryReportIndexPage;
use App\Services\DataEntry\DataEntryService;
use App\Services\DataEntry\FormJournalRecords;
use Illuminate\Contracts\Database\Eloquent\Builder;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Resources\ModelResource;
use MoonShine\Support\Enums\Ability;
use MoonShine\Support\Enums\Action;
use MoonShine\Support\ListOf;

/** @extends ModelResource<DataEntryReport, DataEntryReportIndexPage, DataEntryReportFormPage> */
abstract class DataEntryReportResource extends ModelResource
{
    public const string FORM_KEY = '';

    protected string $model = DataEntryReport::class;

    protected string $column = 'report_date';

    protected array $with = ['assignment.division', 'updater'];

    public function getTitle(): string
    {
        return config('data_entry.forms.'.static::FORM_KEY.'.title');
    }

    protected function pages(): array
    {
        return [DataEntryReportIndexPage::class, DataEntryReportFormPage::class];
    }

    protected function activeActions(): ListOf
    {
        return new ListOf(Action::class, [Action::CREATE, Action::UPDATE]);
    }

    protected function isCan(Ability $ability): bool
    {
        $user = MoonShineAuth::getGuard()->user();
        if (! $user instanceof MoonshineUser || ! request()->isMethod('GET')
            || ! in_array($ability, [Ability::VIEW_ANY, Ability::CREATE, Ability::UPDATE], true)) {
            return false;
        }

        return parent::isCan($ability)
            && (($ability === Ability::VIEW_ANY && $user->isSuperUser() && (isset(FormJournalRecords::TABLES[static::FORM_KEY])
                || in_array(static::FORM_KEY, ['emergency_updates', 'quality_positions'], true)))
                || app(DataEntryService::class)->scopeAssignments($user)->where('form_key', static::FORM_KEY)->exists());
    }

    protected function modifyQueryBuilder(Builder $builder): Builder
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless($user instanceof MoonshineUser, 403);

        if (in_array(static::FORM_KEY, ['quality_positions', 'emergency_updates'], true)) {
            $builder->withExists([
                'revisions as has_publication' => fn (Builder $query) => $query->where('status', DataEntryReport::STATUS_COMPLETED),
            ]);
        }

        return $builder->whereHas('assignment', fn (Builder $assignment) => $assignment
            ->where('form_key', static::FORM_KEY)->where('is_active', true)
            ->when(! $user->isSuperUser(), fn (Builder $query) => $query->where('division_id', $user->division_id ?? 0)));
    }

    protected function modifyItemQueryBuilder(Builder $builder): Builder
    {
        return $this->modifyQueryBuilder($builder);
    }

    protected function search(): array
    {
        return [];
    }
}
