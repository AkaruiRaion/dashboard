<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MoonShine\Laravel\MoonShineAuth;

class DataEntryController extends Controller
{
    public function store(Request $request, DataEntryAssignment $assignment, DataEntryService $service): JsonResponse|RedirectResponse
    {
        $input = $request->input('entries.'.$assignment->id, $request->all());
        abort_unless(is_array($input), 422);
        $report = $service->save($this->user(), $assignment, $input);
        $message = $report->status === 'completed' ? 'Форма заполнена.' : 'Черновик сохранён.';

        if ($request->expectsJson()) {
            return response()->json(['id' => $report->id, 'status' => $report->status, 'version' => $report->version, 'message' => $message])
                ->header('X-Report-Saved', $report->id.':'.$report->version);
        }

        return redirect()->to(app(DataEntryPage::class)->entryUrl([
            'date' => $input['report_date'], 'division_id' => $assignment->division_id,
        ]).'#entry-'.$assignment->id)->with('data_entry_success', $message)->header('X-Report-Saved', $report->id.':'.$report->version);
    }

    public function assignments(Request $request, DataEntryService $service): JsonResponse|RedirectResponse
    {
        $divisionId = $service->updateAssignments($this->user(), $request->all());
        $message = 'Назначения форм сохранены.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->to(app(DivisionFormAssignmentsPage::class)->divisionUrl($divisionId))
            ->with('data_entry_success', $message);
    }

    private function user(): MoonshineUser
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless($user instanceof MoonshineUser, 403);

        return $user;
    }
}
