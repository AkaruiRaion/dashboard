<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceArchiveController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->canViewAttendance(), 403);
        $meetings = DB::table('selector_meetings as m')
            ->leftJoin('selector_reports as r', function ($join): void {
                $join->on('r.selector_id', '=', 'm.id')->where('r.formal', true);
            })
            ->groupBy('m.id', 'm.selector_date', 'm.position')->orderBy('m.position')
            ->get(['m.id', 'm.selector_date as date', DB::raw('COUNT(r.id) as formal_reports')]);
        $unitTitles = trans('selector_units', locale: 'ru');
        $facts = DB::table('selector_facts as f')
            ->join('selector_reports as r', 'r.id', '=', 'f.report_id')
            ->join('selector_meetings as m', 'm.id', '=', 'r.selector_id')
            ->where('f.topic', 'Явочная численность')
            ->orderBy('m.position')->orderBy('r.position')->orderBy('f.position')
            ->get(['m.selector_date', 'r.payload as report', 'f.payload'])
            ->map(function (object $row) use ($unitTitles): array {
                $report = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
                $fact = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                $name = $report['unit_normalized'] ?: $report['speaker_role_normalized'] ?: $report['unit_raw'] ?: $report['speaker_role_raw'] ?: 'Роль не указана';

                return [
                    ...$fact, 'selector_date' => $row->selector_date,
                    'report_division' => $report['unit_normalized'], 'report_role' => $report['speaker_role_normalized'],
                    'identity' => $report['unit_normalized'] ?: $report['speaker_role_normalized'],
                    'display_name' => $name, 'unit_title' => $unitTitles[$name] ?? 'Полное наименование отсутствует в предоставленном справочнике подразделений',
                    'safe' => ($fact['numeric_use'] ?? false) === true && ($fact['asr_uncertain'] ?? false) !== true,
                    'report_start' => $report['timecode_start'], 'report_flags' => $report['quality_flags'],
                ];
            });

        return response()->json(['meetings' => $meetings, 'facts' => $facts])->header('Cache-Control', 'private, no-store');
    }
}
