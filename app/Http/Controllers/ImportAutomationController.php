<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\ImportAutomationPage;
use App\Services\Dashboard\ImportSources;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ImportAutomationController extends Controller
{
    public function __invoke(Request $request, ImportSources $sources, string $source, string $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperUser() && $sources->environmentRestriction($source) === null, 403);

        if ($action === 'settings') {
            $data = $request->validate([
                'enabled' => ['required', 'boolean'],
                'interval' => ['required', 'integer', 'between:1,1440'],
            ], ['interval.*' => 'Укажите целое число минут от 1 до 1440.']);
            $sources->configure($source, (bool) $data['enabled'], (int) $data['interval'], $user->id);
            $message = 'Настройки сохранены.';
        } else {
            $queued = $sources->enqueue($source, retry: $action === 'retry', checkOnly: $action === 'check', actorId: $user->id);
            $message = $queued ? 'Проверка поставлена в очередь.' : 'Источник отключён или проверка уже поставлена.';
        }

        return redirect(app(ImportAutomationPage::class)->getUrl())->with('automation_status', $message);
    }
}
