<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Validation\ValidationException;

class EquipmentImportValidationException extends ValidationException
{
    public array $location = [];

    public static function at(array $messages, array $location): self
    {
        $exception = self::withMessages($messages);
        $exception->location = $location;

        return $exception;
    }
}
