<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\OpimWorkbook;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OpimController extends Controller
{
    public function download(Request $request, int $sheet, OpimRegister $register): BinaryFileResponse
    {
        abort_unless($request->user()->canDownloadOpimWorkbook(), 403);
        $record = $register->sheet($sheet);
        $path = tempnam(storage_path('framework/cache'), 'opim-');
        try {
            (new OpimWorkbook($record))->downloadTo($path);

            return response()->download($path, $record['name'].'.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        }
    }
}
