<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Dashboard\AttendanceHistoryQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceArchiveController extends Controller
{
    public function __invoke(Request $request, AttendanceHistoryQuery $history): JsonResponse
    {
        abort_unless($request->user()->canViewAttendance(), 403);
        $meetings = DB::table('attendance_history_meetings')->orderBy('position')->get(['id', 'date', 'formal_reports']);

        return response()->json(['meetings' => $meetings, 'facts' => $history->facts()])->header('Cache-Control', 'private, no-store');
    }
}
