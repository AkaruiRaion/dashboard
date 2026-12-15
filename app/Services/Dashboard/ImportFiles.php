<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

class ImportFiles
{
    public const int MAX_BYTES = 8 * 1024 * 1024;

    public const int SSZ_MAX_BYTES = 16 * 1024 * 1024;

    public static function maxBytes(string $dataset): int
    {
        return $dataset === 'ssz' ? self::SSZ_MAX_BYTES : self::MAX_BYTES;
    }

    public static function sizeError(string $dataset): string
    {
        $limit = intdiv(self::maxBytes($dataset), 1024 * 1024);

        return "Размер книги превышает $limit МиБ.";
    }

    /** @param resource $input */
    public function stage(string $path, $input, int $limit): int
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('imports');
        $local = $disk->path($path);
        $output = @fopen($local, 'xb');
        if ($output === false) {
            throw new RuntimeException('Не удалось создать приватную копию книги.');
        }

        try {
            $size = @chmod($local, 0600) ? @stream_copy_to_stream($input, $output, $limit + 1) : false;
            if ($size === false || ! @fflush($output)) {
                throw new RuntimeException('Не удалось сохранить приватную копию книги.');
            }

            return $size;
        } finally {
            fclose($output);
        }
    }

    public function prepare(string $source, stdClass $run, ?string $inputPath): string
    {
        if ($inputPath === null) {
            return $this->copy($source, $run);
        }

        $run->input_path = $inputPath;
        $this->verifiedPath($run);

        return $inputPath;
    }

    public function copy(string $source, stdClass $run): string
    {
        $path = 'imports/'.$run->operation_id.'.xlsx';
        $run->input_path = $path;
        DB::afterRollBack(fn () => rescue(fn () => $this->release($path)));
        $stream = fopen($source, 'rb');
        try {
            if (! Storage::disk('local')->put($path, $stream, 'private')) {
                throw ValidationException::withMessages(['workbook' => 'Не удалось сохранить копию книги.']);
            }
        } finally {
            fclose($stream);
        }

        $this->verifiedPath($run);

        return $path;
    }

    public function verifiedPath(stdClass $run): string
    {
        if (! $run->input_path || ! $this->isWorkbook($run->input_path)) {
            throw ValidationException::withMessages(['workbook' => 'Нет копии книги. Загрузите файл заново.']);
        }
        $path = Storage::disk('local')->path($run->input_path);
        clearstatcache(true, $path);
        if (! is_file($path) || ! is_readable($path) || filesize($path) !== $run->file_size
            || ! hash_equals($run->sha256, hash_file('sha256', $path))) {
            throw ValidationException::withMessages(['workbook' => 'Копия книги отсутствует или повреждена. Загрузите файл заново.']);
        }

        return $path;
    }

    private function isWorkbook(string $path): bool
    {
        $uuid = pathinfo($path, PATHINFO_FILENAME);

        return Str::isUuid($uuid) && $path === 'imports/'.$uuid.'.xlsx';
    }

    public function release(string $path): void
    {
        if (! $this->isWorkbook($path)) {
            return;
        }

        $references = DB::table('register_import_runs')->where('input_path', $path);
        if ((clone $references)->whereNull('finished_at')->exists()) {
            return;
        }
        if (Storage::disk('local')->delete($path)) {
            $references->whereNotNull('finished_at')->update(['input_path' => null]);
        }
    }

    public function prune(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files('imports') as $path) {
            if ($disk->lastModified($path) < now()->subDay()->timestamp) {
                $this->release($path);
            }
        }
    }
}
