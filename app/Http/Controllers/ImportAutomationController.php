<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Pages\ImportAutomationPage;
use App\Services\Dashboard\ImportSources;
use App\Services\Dashboard\QualityMssqlSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ImportAutomationController extends Controller
{
    public function __invoke(Request $request, ImportSources $sources, QualityMssqlSync $quality, string $source, string $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperUser(), 403);

        if ($source === QualityMssqlSync::SOURCE) {
            abort_if($quality->environmentRestriction() !== null, 403);
            if ($action === 'settings') {
                $data = $request->validate([
                    'enabled' => ['required', 'boolean'],
                    'daily_time' => ['required', 'date_format:H:i'],
                ], ['daily_time.*' => 'Укажите время по Москве в формате ЧЧ:ММ.']);
                $quality->configure((bool) $data['enabled'], $data['daily_time'], $user->id);
                $message = 'Настройки сохранены.';
            } else {
                $period = $request->validate(['from' => ['nullable', 'string', 'max:10'], 'to' => ['nullable', 'string', 'max:10']]);
                $queued = $quality->enqueue($action, $period['from'] ?? null, $period['to'] ?? null, $user);
                $message = $queued ? 'Задание качества поставлено в очередь.' : 'Запуск недоступен. Проверьте состояние источника и последней попытки.';
            }

            return redirect(app(ImportAutomationPage::class)->getUrl())->with('automation_status', $message);
        }
        abort_if($sources->environmentRestriction($source) !== null, 403);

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
