<div id="engine-excel-import" class="space-y-4">
    <div class="flex flex-wrap gap-3">
        <a class="btn" href="{{ $listUrl }}"><x-moonshine::icon icon="arrow-left" /> К реестру</a>
        <a class="btn" href="{{ route('moonshine.map.template') }}"><x-moonshine::icon icon="arrow-down-tray" /> Скачать проектный шаблон XLSX</a>
    </div>
    @if($messages = $errors->getBag('engineImport')->all())
        <x-moonshine::alert type="error" role="alert">
            <ul>@foreach($messages as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-moonshine::alert>
    @endif

    @if($status = session('engine_import_status'))
        <x-moonshine::alert type="success" role="status">
            Добавлено {{ $status['added'] }}, обновлено {{ $status['replaced'] }}, в архиве {{ $status['removed'] }}, без изменений {{ $status['skipped'] }}.
        </x-moonshine::alert>
    @endif

    @if($preview)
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
            <form method="post" action="{{ $publishAction }}" class="flex flex-wrap gap-3">
                @csrf
                <input type="hidden" name="preview_id" value="{{ $previewId }}">
                <button class="btn btn-primary" type="submit">Подтвердить публикацию</button>
                <a class="btn" href="{{ $url }}">Выбрать другую книгу</a>
            </form>
        @else
            <p>Текущий реестр уже соответствует книге.</p>
            <a class="btn" href="{{ $url }}">Выбрать другую книгу</a>
        @endif
    @else
        @if($previewId)
            <p role="status">Предпросмотр недоступен. Выберите книгу и проверьте её заново.</p>
        @endif
        <form method="post" action="{{ $previewAction }}" enctype="multipart/form-data" class="space-y-3">
            @csrf
            <label class="form-label" for="map-workbook">Книга Excel</label>
            <input class="form-input" id="map-workbook" name="workbook" type="file" accept=".xlsx" aria-describedby="map-workbook-help" required>
            <p id="map-workbook-help">Лист «Карта» с заголовками шаблона, до 8 МБ.</p>
            <label class="form-label" for="map-snapshot-date">Дата среза</label>
            <input class="form-input" id="map-snapshot-date" name="snapshot_date" type="date" value="{{ old('snapshot_date') }}" required>
            <label class="form-label" for="map-import-mode">Режим загрузки</label>
            <select class="form-select" id="map-import-mode" name="mode" aria-describedby="map-mode-help" required>
                <option value="incremental" @selected(old('mode') !== 'full')>Только отсутствующие или изменённые данные</option>
                <option value="full" @selected(old('mode') === 'full')>Полная перезапись</option>
            </select>
            <p id="map-mode-help">При полной перезаписи двигатели, которых нет в книге, перейдут в архив. Пустые ячейки сохранят значения известных двигателей.</p>
            <button class="btn btn-primary" type="submit">Проверить изменения</button>
        </form>
    @endif
</div>
