<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\MeetingReportImportPage;
use App\Services\Dashboard\MeetingReportPublications;
use App\Services\Dashboard\MeetingReportWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MeetingReportImportController extends Controller
{
    public function download(Request $request, MeetingReportWorkbook $workbook): BinaryFileResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $path = tempnam(storage_path('framework/cache'), 'reports-template-');
        if ($path === false) {
            throw new \RuntimeException('Не удалось создать временный файл шаблона докладов.');
        }

        try {
            $workbook->write($path, $workbook->template());

            return response()->download($path, 'Доклады.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
        } catch (\Throwable $exception) {
            unlink($path);
            throw $exception;
        }
    }

    public function store(Request $request, MeetingReportWorkbook $workbook, MeetingReportPublications $publications): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperUser(), 403);
        $file = $request->validate(['workbook' => ['required', 'file', 'extensions:xlsx', 'max:8192']])['workbook'];
        $meeting = $workbook->readReports($file->getRealPath());
        $result = $publications->publish($meeting['date'], $meeting['cards'], $file->getClientOriginalName(), $user);

        $url = url()->query(app(MeetingReportImportPage::class)->getUrl(), ['date' => $meeting['date']]);
        $request->session()->flash('meeting_report_status', ['date' => $meeting['date'], ...$result]);

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : redirect($url);
    }
}
