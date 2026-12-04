<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Division extends Model
{
    use HasFactory;

    protected $guarded = [];

    public static function dashboardName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if (preg_match('/^(?:цех\s*№?\s*)?(\d+)$/iu', $name, $matches)) {
            return 'Цех '.(int) $matches[1];
        }
        if (preg_match('/^(уч\.|участок)\s*№?\s*(\d+)$/iu', $name, $matches)) {
            return 'Участок '.(int) $matches[2];
        }

        return mb_strtolower($name) === 'змз' ? 'ЗМЗ' : $name;
    }
}
