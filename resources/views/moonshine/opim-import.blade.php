@php
    $journal = app(\App\MoonShine\Pages\RegisterImportJournalPage::class)->getUrl();
    $attempt = reset($opimResults) ?: [];
    $format = old('format', $attempt['details']['format'] ?? ($context['selected'] ? 'project' : 'original'));
    $kind = old('kind', count($opimResults) === 2 ? 'both' : ($attempt['details']['kind'] ?? ($context['selected'] ? $sheet['kind'] : 'both')));
    $year = old('year', $attempt['year'] ?? $context['year']);
    $template = fn (int $id) => route('moonshine.register-import.template', ['dataset' => 'opim', 'sheet' => $id]);
@endphp
@if ($opimResults)
    @if (collect($opimResults)->pluck('status')->intersect(['succeeded', 'failed'])->unique()->count() === 2)
        <h3>Одна справка обработана, вторая требует повторной загрузки</h3>
    @endif
    @foreach ($opimResults as $key => $result)
        @php
            $info = $result['details'];
            $name = $info['sheet'] ?? \App\Services\Dashboard\OpimRegister::NAMES[$key] ?? 'ОПиМ';
            $resultLink = url()->query($journal,['run'=>$result['id']]);
        @endphp
        @if (in_array($result['status'], ['queued', 'running', 'retrying'], true))
            <x-moonshine.import-run-status :run="$result['id']" :state="$result['status']" :stage="$result['stage']" :attempts="$result['attempts']">
                <strong>{{ $name }}</strong> · <a class="underline" href="{{ $resultLink }}">Попытка №{{ $result['id'] }}</a> ·
            </x-moonshine.import-run-status>
            @continue
        @endif
        <x-moonshine::alert class="import-result" :type="$result['errors'] ? 'error' : (!empty($info['mixed']) ? 'warning' : 'info')" role="status">
            <strong>{{ $name }}</strong>
            @isset($info['inputDate'])
                · {{ $info['inputDate'] }} @if ($info['blocks']) · {{ implode(' / ', $info['blocks']) }} @endif
            @endisset
            @if ($result['errors'])
                · Не опубликована. Повторите загрузку этой справки. {{ implode(' ', \Illuminate\Support\Arr::flatten($result['errors'])) }}
            @else
                · {{ $info['published'] ? 'Опубликована.' : 'Без новой редакции.' }}
                Добавлено {{ $result['counts']['added'] }}, изменено {{ $result['counts']['replaced'] }}, пропущено {{ $result['counts']['skipped'] }}.
                @if ($info['mixed']) Сохранены прежние позиции и дата {{ $info['actualDate'] }}. Проверьте расхождения. @endif
            @endif
            <a class="underline" href="{{ $resultLink }}">Попытка №{{ $result['id'] }}</a>
        </x-moonshine::alert>
    @endforeach
@endif
<div x-data="{{ \Illuminate\Support\Js::from(compact('format','year','kind')) }}">
    <x-moonshine.import-form
        id="register-import" :action="route('moonshine.register-import.store', ['dataset'=>'opim'])"
        :template-url="$template($sheet['id'])" :history-url="url()->query($journal,['dataset'=>'opim'])"
        :submit-label="$queued ? 'Загрузить в очередь' : 'Загрузить и опубликовать'"
        unit="Одна или обе годовые справки"
    >
        Сохраните оригинал в Excel с пересчитанными формулами и примечаниями. Совпадения определяются по обозначению двигателя внутри справки.
        <x-slot:details>
            <details>
                <summary>Все проектные шаблоны</summary>
                @foreach ($sheets as $item)
                    <p><a class="link" href="{{ $template($item['id']) }}">{{ $item['name'] }}</a></p>
                @endforeach
            </details>
        </x-slot:details>
        <x-slot:template>
            <a class="btn" x-cloak x-show="format === 'project' && kind !== 'both'" x-bind:href="'{{ route('moonshine.register-import.template',['dataset'=>'opim']) }}?kind=' + kind + '&year=' + year">Скачать шаблон XLSX за <span x-text="year">{{ $year }}</span> год</a>
            <noscript><a class="btn" href="{{ $template($sheet['id']) }}">Шаблон {{ $sheet['name'] }}</a></noscript>
            @if (is_file(storage_path('app/excel-templates/ОПиМ.xlsx')))
                <a class="btn" href="{{ route('moonshine.register-import.template',['dataset'=>'opim','format'=>'original']) }}">Скачать оригинал XLSX</a>
            @endif
        </x-slot:template>
        <x-slot:parameters>
            <div class="import-field">
                <label class="form-label" for="opim-format">Формат книги</label>
                <select class="form-select" name="format" id="opim-format" x-model="format" @change="if ($event.target.value === 'project' && kind === 'both') kind = 'gazprom'">
                    <option value="original" @selected($format === 'original')>Оригинальная книга</option>
                    <option value="project" @selected($format === 'project')>Проектный шаблон</option>
                </select>
            </div>
            <div class="import-field">
                <label class="form-label" for="opim-year">Отчётный год</label>
                <input id="opim-year" class="form-input" type="number" x-model="year" name="year" min="1900" max="9998" required value="{{ $year }}">
            </div>
            <div class="import-field">
                <label class="form-label" for="opim-kind">Справка</label>
                <select class="form-select" name="kind" id="opim-kind" x-model="kind">
                    <option value="both" @selected($kind === 'both') x-bind:disabled="format === 'project'">Обе справки</option>
                    <option value="gazprom" @selected($kind === 'gazprom')>Газпром</option>
                    <option value="operators" @selected($kind === 'operators')>Независимые операторы</option>
                </select>
                <p class="import-help" x-show="format === 'original'">Листы оригинала
                    <span x-show="kind !== 'operators'">«ГТД РЭН <span x-text="year">{{ $year }}</span>»</span>
                    <span x-show="kind !== 'gazprom'">«Независимые операторы <span x-text="year">{{ $year }}</span>»</span>
                </p>
            </div>
            <div class="import-field" x-show="format === 'project'">
                <label class="form-label" for="register-import-as-of">Дата состояния справки (только для проектного шаблона одной справки)</label>
                <input class="form-input" id="register-import-as-of" name="as_of" type="date" x-bind:required="format === 'project'" value="{{ old('as_of', $attempt['details']['asOf'] ?? ($context['selected'] ? $sheet['asOf'] : '')) }}">
            </div>
            @include('moonshine.import-mode', [
                'selectedMode' => $attempt['mode'] ?? 'skip',
                'skip'=>'Добавляет новые позиции и сохраняет существующие.',
                'replace'=>'В оригинале обновляет заполненные поля. Отсутствующее примечание Excel очищает прежний комментарий. Проектный шаблон заменяет позицию целиком.',
            ])
        </x-slot:parameters>
    </x-moonshine.import-form>
</div>
