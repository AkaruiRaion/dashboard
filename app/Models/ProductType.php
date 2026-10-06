<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductType extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<ProductDivision, $this> */
    public function productDivision(): BelongsTo
    {
        return $this->belongsTo(ProductDivision::class, 'product_division_id');
    }
}
