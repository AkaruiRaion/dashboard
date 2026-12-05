<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry;

use App\Models\DataEntryReport;
use Illuminate\Contracts\Database\Eloquent\Builder;

class QualityPositionsResource extends DataEntryReportResource
{
    public const string FORM_KEY = 'quality_positions';

    protected function modifyQueryBuilder(Builder $builder): Builder
    {
        return parent::modifyQueryBuilder($builder)->withExists([
            'revisions as has_publication' => fn (Builder $query) => $query->where('status', DataEntryReport::STATUS_COMPLETED),
        ]);
    }
}
