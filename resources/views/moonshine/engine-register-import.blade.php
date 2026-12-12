<div id="engine-excel-import" class="space-y-4">
    @if($status = session('engine_import_status'))
        <x-moonshine::alert class="import-result" type="success" icon="check-circle" role="status">
            Добавлено {{ $status['added'] }}, обновлено {{ $status['replaced'] }}, в архиве {{ $status['removed'] }}, без изменений {{ $status['skipped'] }}.
            @if ($status['publication_id'] ?? null)
                <a class="underline" href="#engine-import-{{ $status['publication_id'] }}">К записи публикации</a>
            @else
                <a class="underline" href="#engine-import-history">К журналу публикаций</a>
            @endif
        </x-moonshine::alert>
    @endif

    @if($preview)
        <h3 class="font-semibold">Предпросмотр изменений</h3>
        <p>{{ $preview['source'] }} · срез на {{ $preview['date'] }}</p>
        <p>{{ $preview['replace'] ? 'Полная перезапись' : 'Только отсутствующие или изменённые данные' }}</p>
        <p>Будет добавлено {{ $preview['counts']['added'] }}, обновлено {{ $preview['counts']['replaced'] }}, перенесено в архив {{ $preview['counts']['removed'] }}, без изменений {{ $preview['counts']['skipped'] }}.</p>
        @if($changes)
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Двигатель</th><th>Действие</th><th>Изменения</th></tr></thead>
                    <tbody>
                        @foreach($changes as $change)
                            <tr>
                                <td>{{ $change['after']['engine'] }}</td>
                                <td>{{ ['added' => 'Добавить', 'replaced' => 'Обновить', 'removed' => 'Перенести в архив'][$change['status']] }}</td>
                                <td>
                                    @if($change['manual_changes'])
                                        <strong>Есть ручная правка после предыдущего импорта.</strong>
                                    @endif
                                    <details>
                                        <summary>{{ $change['line'] ? 'Строка '.$change['line'] : 'Запись реестра' }}</summary>
                                        <ul>
                                            @foreach($change['changed_fields'] as $field)
                                                @php
                                                    $before = $change['before'][$field] ?? null;
                                                    $after = $change['after'][$field] ?? null;
                                                    if ($field === 'active') {
                                                        $labels = [0 => 'Архив', 1 => 'Текущий парк'];
                                                        $before = $before === null ? null : $labels[$before];
                                                        $after = $labels[$after];
                                                    } elseif ($field === 'area') {
                                                        $before = $areas[$before] ?? null;
                                                        $after = $areas[$after] ?? null;
                                                    }
                                                @endphp
                                                <li>{{ $fields[$field] }} · {{ $before ?? '—' }} → {{ $after ?? '—' }}</li>
                                            @endforeach
                                        </ul>
                                    </details>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($changes->hasPages())
                <nav aria-label="Страницы предпросмотра">
                    {!! \MoonShine\Crud\Components\Paginator::make($changes->onEachSide(1)) !!}
                </nav>
            @endif
            <form method="POST" action="{{ $publishAction }}" class="import-form" data-register-import>
                @csrf
                <input type="hidden" name="preview_id" value="{{ $previewId }}">
                <x-moonshine.import-feedback :messages="$errors->getBag('engineImport')->all()" />
                <div class="import-actions">
                    <button class="btn btn-primary" type="submit">Подтвердить публикацию</button>
                    <a class="btn" href="{{ $url }}">Выбрать другую книгу</a>
                    <a class="btn" href="{{ $listUrl }}">К реестру</a>
                </div>
            </form>
            @vite('resources/js/register-import.js')
        @else
            <p>Текущий реестр уже соответствует книге.</p>
            <a class="btn" href="{{ $url }}">Выбрать другую книгу</a>
        @endif
    @else
        @if($previewId)
            <p role="status">Предпросмотр недоступен. Выберите книгу и проверьте её заново.</p>
        @endif
        <x-moonshine.import-form
            id="map"
            :action="$previewAction"
            :template-url="route('moonshine.map.template')"
            :error-bag="$errors->getBag('engineImport')"
            history-url="#engine-import-history"
            unit="Один срез реестра двигателей"
            submit-label="Проверить изменения"
        >
            Заполните лист «Карта» с заголовками шаблона. После проверки книги откроется предпросмотр с отдельным подтверждением публикации.

            <x-slot:links>
                <a class="btn" href="{{ $listUrl }}"><x-moonshine::icon icon="arrow-left" /> К реестру</a>
            </x-slot:links>
            <x-slot:parameters>
                <div class="import-field">
                    <label class="form-label" for="map-snapshot-date">Дата среза</label>
                    <input class="form-input" id="map-snapshot-date" name="snapshot_date" type="date" value="{{ old('snapshot_date') }}" required>
                </div>
                <div class="import-field">
                    <label class="form-label" for="map-import-mode">Режим загрузки</label>
                    <select class="form-select" id="map-import-mode" name="mode" aria-describedby="map-mode-help" required>
                        <option value="incremental" @selected(old('mode') !== 'full')>Только отсутствующие или изменённые данные</option>
                        <option value="full" @selected(old('mode') === 'full')>Полная перезапись</option>
                    </select>
                    <dl id="map-mode-help" class="import-mode-help">
                        <div><dt>Изменения</dt><dd>Добавляет и обновляет двигатели из книги.</dd></div>
                        <div><dt>Перезапись</dt><dd>Также переносит в архив двигатели, которых нет в книге.</dd></div>
                    </dl>
                    <p class="import-help">Пустые ячейки сохраняют значения известных двигателей.</p>
                </div>
            </x-slot:parameters>
        </x-moonshine.import-form>
    @endif
</div>
