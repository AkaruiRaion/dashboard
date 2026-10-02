<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryAttachment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use MoonShine\Laravel\MoonShineAuth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataEntryController extends Controller
{
    public function store(Request $request, DataEntryAssignment $assignment, DataEntryService $service): JsonResponse|RedirectResponse
    {
        $input = $request->input('entries.'.$assignment->id, $request->all());
        abort_unless(is_array($input), 422);
        $report = $service->save($this->user(), $assignment, $input);
        $message = $report->status === 'completed' ? 'Форма заполнена.' : 'Черновик сохранён.';

        if ($request->expectsJson()) {
            return response()->json(['id' => $report->id, 'status' => $report->status, 'version' => $report->version, 'message' => $message]);
        }

        return redirect()->to(app(DataEntryPage::class)->entryUrl([
            'date' => $input['report_date'], 'division_id' => $assignment->division_id,
        ]).'#entry-'.$assignment->id)->with('data_entry_success', $message);
    }

    public function assignments(Request $request, DataEntryService $service): JsonResponse|RedirectResponse
    {
        $divisionId = $service->updateAssignments($this->user(), $request->all());
        $message = 'Назначения форм сохранены.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->to(app(DataEntryPage::class)->entryUrl(['division_id' => $divisionId]))
            ->with('data_entry_success', $message);
    }

    public function attachment(DataEntryAttachment $attachment, DataEntryService $service): StreamedResponse
    {
        $attachment->load('report.assignment');
        abort_unless($service->canAccessDivision($this->user(), (int) $attachment->report->assignment->division_id), 403);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);

        /** @var FilesystemAdapter $disk */
        return $disk->download($attachment->path, $attachment->original_name, ['X-Content-Type-Options' => 'nosniff']);
    }

    private function user(): MoonshineUser
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless($user instanceof MoonshineUser, 403);

        return $user;
    }
}
