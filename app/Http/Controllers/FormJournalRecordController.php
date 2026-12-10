<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MoonshineUser;
use App\Services\DataEntry\FormJournalCorrections;
use App\Services\DataEntry\FormJournalRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class FormJournalRecordController extends Controller
{
    public function update(Request $request, string $form, string $kind, string $record, FormJournalCorrections $corrections): JsonResponse|RedirectResponse
    {
        return $this->save($request, $form, $kind, $record, $corrections, false);
    }

    public function destroy(Request $request, string $form, string $kind, string $record, FormJournalCorrections $corrections): JsonResponse|RedirectResponse
    {
        return $this->save($request, $form, $kind, $record, $corrections, true);
    }

    private function save(Request $request, string $form, string $kind, string $record, FormJournalCorrections $corrections, bool $delete): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof MoonshineUser && $user->isSuperUser(), 403);
        FormJournalRecords::assertKind($form, $kind);
        $filters = app(FormJournalRecords::class)->filters($request->query());
        $version = $request->validate(['version' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']])['version'];
        $corrections->correct($form, $kind, $record, $version, $user, $delete ? null : $request->all());
        $message = $delete ? 'Запись исключена из учёта.' : 'Исправление сохранено.';

        return $request->expectsJson() ? response()->json(['message' => $message])
            : redirect(app(config('data_entry.forms.'.$form.'.resource'))->getIndexPageUrl(['tab' => 'records', ...$filters]))
                ->with('journal_status', $message);
    }
}
