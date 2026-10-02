<?php

declare(strict_types=1);

namespace App\Models\DataEntry;

use App\Models\ProductDivision;
use App\Models\ProductType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionPlanItem extends ReportEntry
{
    protected $table = 'entry_production_plan_items';

    protected $fillable = [
        'report_id',
        'position',
        'product_division_id',
        'product_type_id',
        'identifier',
        'kind',
        'plan',
        'fact',
        'assembly_start',
        'assembly_end',
        'testing_start',
        'testing_end',
        'shipment_date',
        'actual_shipment_date',
    ];

    public function productDivision(): BelongsTo
    {
        return $this->belongsTo(ProductDivision::class);
    }

    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class);
    }

    protected function casts(): array
    {
        return [
            'product_division_id' => 'integer',
            'product_type_id' => 'integer',
            'plan' => 'integer',
            'fact' => 'integer',
            'assembly_start' => 'date:Y-m-d',
            'assembly_end' => 'date:Y-m-d',
            'testing_start' => 'date:Y-m-d',
            'testing_end' => 'date:Y-m-d',
            'shipment_date' => 'date:Y-m-d',
            'actual_shipment_date' => 'date:Y-m-d',
        ];
    }
}
