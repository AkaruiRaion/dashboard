<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductDivision extends Model
{
    protected $guarded = [];

    /** @return HasMany<ProductType, $this> */
    public function productTypes(): HasMany
    {
        return $this->hasMany(ProductType::class, 'product_division_id');
    }
}
