<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Validation\ValidationException;

class RegisterImportValidationException extends ValidationException
{
    public array $location = [];

    public static function onSheet(string $sheet, string $message, ?int $row, ?string $cell): self
    {
        return self::at(['workbook' => 'Лист «'.$sheet.'». '.$message], [
            'sheet' => $sheet, 'row_number' => $row >= 1 && $row <= 1048576 ? $row : null,
            'cell' => $cell !== null && preg_match('/\A[A-Z]{1,3}[1-9][0-9]{0,6}\z/', $cell) ? $cell : null,
        ]);
    }

    public static function at(array $messages, array $location): self
    {
        $exception = self::withMessages($messages);
        $exception->location = $location;

        return $exception;
    }
}
