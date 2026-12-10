<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EquipmentDivisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EquipmentDivision extends Model
{
    /** @use HasFactory<EquipmentDivisionFactory> */
    use HasFactory;

    protected $fillable = ['number', 'short_name'];
}
