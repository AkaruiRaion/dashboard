<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ReportWindowLock
{
    public function __construct(private ReportingCalendar $calendar) {}

    public function prepare(int $division, string $date, CarbonImmutable $cutoff): string
    {
        $scope = $division.'.'.$date.'.'.$cutoff->timestamp;
        fclose($this->open($scope));

        return $scope;
    }

    public function write(int $division, string $date, Closure $save): mixed
    {
        $cutoff = $this->calendar->assertOpen($date, $this->calendar->receivedAt());
        $scope = $division.'.'.$date.'.'.$cutoff->timestamp;
        $ingress = request()->server('DASHBOARD_REPORT_WINDOW');
        if ($ingress !== null || PHP_SAPI === 'fpm-fcgi') {
            abort_unless($ingress === $scope && is_numeric(request()->server('DASHBOARD_RECEIVED_AT')), 503,
                'Не удалось подтвердить время приёма запроса на сервере.');
        }
        $handle = $this->open($scope);
        try {
            if (! flock($handle, LOCK_SH)) {
                throw new RuntimeException('Не удалось зарегистрировать сохранение отчёта.');
            }
            if ($ingress !== null || PHP_SAPI === 'fpm-fcgi') {
                $this->verifyPendingRequest($scope);
            }
            if (DB::table('daily_reports')->where(['division_id' => $division, 'report_date' => $date])->whereNotNull('closed_at')->exists()) {
                throw ValidationException::withMessages(['report_date' => 'Отчёт уже закрыт.']);
            }

            return $save();
        } finally {
            fclose($handle);
        }
    }

    public function closeIfIdle(int $division, string $date, CarbonImmutable $cutoff, Closure $close): bool
    {
        $handle = $this->open($division.'.'.$date.'.'.$cutoff->timestamp);
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB, $busy)) {
                if (! $busy) {
                    throw new RuntimeException('Не удалось проверить ожидающие сохранения отчёта.');
                }

                return false;
            }

            $closed = $close();
            if ($closed) {
                // A killed ingress worker can leave a ticket file, but cannot retain its kernel lock.
                foreach (glob(storage_path('framework/report-windows/'.$division.'.'.$date.'.'.$cutoff->timestamp.'.*.pending')) ?: [] as $ticket) {
                    File::delete($ticket);
                }
            }

            return $closed;
        } finally {
            fclose($handle);
        }
    }

    private function verifyPendingRequest(string $scope): void
    {
        $id = request()->server('DASHBOARD_REQUEST_ID');
        abort_unless(is_string($id) && preg_match('/\A[a-f0-9]{32}\z/', $id), 503);
        $path = storage_path('framework/report-windows/'.$scope.'.'.$id.'.pending');
        $ticket = @fopen($path, 'rb');
        abort_if($ticket === false, 503, 'Запрос на сохранение прерван.');
        try {
            $abandoned = flock($ticket, LOCK_SH | LOCK_NB, $busy);
            abort_if($abandoned || ! $busy, 503, 'Запрос на сохранение прерван.');
        } finally {
            fclose($ticket);
        }
    }

    /** @return resource */
    private function open(string $scope): mixed
    {
        $directory = storage_path('framework/report-windows');
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.$scope;
        $handle = fopen($path, is_file($path) ? 'rb' : 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Недоступен каталог регистрации отчётов.');
        }

        return $handle;
    }
}
