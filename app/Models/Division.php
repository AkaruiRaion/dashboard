<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Division extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $attributes = ['shift_has_repair' => true];

    protected function casts(): array
    {
        return ['shift_has_repair' => 'boolean'];
    }
}
