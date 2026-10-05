<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductDivision extends Model
{
    protected $guarded = [];

    public function productTypes()
    {
        return $this->hasMany(ProductType::class, 'division_id');
    }

}
