@props(['run', 'state', 'stage', 'attempts'])

<div class="import-progress" data-import-status="{{ route('moonshine.register-import.status', $run) }}"
    data-state="{{ $state }}" data-stage="{{ $stage }}" data-attempts="{{ $attempts }}">
    <div class="import-progress-heading" role="status">
        <span class="import-spinner" aria-hidden="true"></span>
        <span>{{ $slot }} {{ \App\MoonShine\Pages\RegisterImportJournalPage::STATUSES[$state] }}.
            @if ($state === 'retrying') После технической ошибки сервер повторит обработку автоматически. @endif
        </span>
        <a class="link" href="{{ request()->fullUrl() }}">Обновить статус</a>
    </div>
</div>

@once('register-import-js')
    @vite('resources/js/register-import.js')
@endonce
