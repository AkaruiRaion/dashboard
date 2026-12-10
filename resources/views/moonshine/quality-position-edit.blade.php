<div class="space-y-4">
    <p>Акт № {{ $position->act_number }} от {{ $position->act_date }} · {{ $position->unit }} · {{ $position->part }} · {{ $position->quantity ?? '—' }} шт.</p>
    <p>Позиция № {{ $position->id }} · редакция {{ $position->version }} · {{ \App\Services\DataEntry\QualityPositionRegister::sourceLabel($position) }}</p>
    @if ($errors->any())
        @foreach ($errors->all() as $error)
            <x-moonshine::alert type="error" role="alert">{{ $error }}</x-moonshine::alert>
        @endforeach
    @endif
    @if ($action === 'show')
        @include('moonshine.form-journal-summary', ['summary' => array_intersect_key((array) $position, $fields), 'context' => []])
    @elseif ($action === 'edit')
    <form action="{{ route('moonshine.quality-positions.update', ['position' => $position->id, ...$params]) }}" method="post" class="space-y-4">
        @csrf
        @method('PUT')
        <input type="hidden" name="version" value="{{ old('version', $position->version) }}">
        <div class="grid gap-3 md:grid-cols-2">
            @foreach ($fields as $key => $field)
                <label class="form-label">
                    {{ $field['label'] }}
                    @if ($field['type'] === 'textarea')
                        <x-moonshine::form.textarea name="{{ $key }}" maxlength="5000" :value="old($key, $position->$key)" />
                    @else
                        <input class="form-input" type="{{ $field['type'] }}" name="{{ $key }}" value="{{ old($key, $position->$key) }}"
                            @required($field['required'])
                            @if ($field['type'] === 'number') min="0" max="1000000000" step="1" @endif
                            @if ($field['type'] === 'text') maxlength="255" @endif>
                    @endif
                </label>
            @endforeach
        </div>
        <x-moonshine::form.button class="btn-primary" type="submit">Опубликовать исправление</x-moonshine::form.button>
    </form>
    @endif
    @if (in_array($action, ['edit', 'delete'], true))
    @if ($action === 'edit')
        <details><summary>Удалить позицию</summary>
    @endif
        <p>Позиция будет исключена из журнала и показателей. Остальные позиции акта сохранятся.</p>
        <form action="{{ route('moonshine.quality-positions.destroy', ['position' => $position->id, ...$params]) }}" method="post">
            @csrf
            @method('DELETE')
            <input type="hidden" name="version" value="{{ $position->version }}">
            <x-moonshine::form.button type="submit" class="btn-error">Подтвердить удаление</x-moonshine::form.button>
        </form>
    @if ($action === 'edit')
        </details>
    @endif
    @endif
    @if ($action === 'history' && $revisions->isNotEmpty())
        <h3>Редакции позиции</h3>
        <ul>
            @foreach ($revisions as $revision)
                @php($snapshot = json_decode($revision->snapshot, true))
                <li><details><summary>№ {{ $revision->version }} · {{ $revision->author_name ?? 'Архив' }}
                    @if ($revision->published_at)
                        · {{ \Carbon\CarbonImmutable::parse($revision->published_at)->timezone('Europe/Moscow')->format('d.m.Y H:i') }} МСК
                    @endif
                    · {{ filled($snapshot['deleted_at'] ?? null) ? 'Удаление' : ($revision->version > 1 ? 'Исправление' : 'Регистрация') }}</summary>
                    <dl>
                        @foreach ($fields as $key => $field)
                            @if (isset($snapshot[$key]))
                                <dt>{{ $field['label'] }}</dt><dd class="whitespace-pre-wrap">{{ $snapshot[$key] }}</dd>
                            @endif
                        @endforeach
                    </dl>
                </details></li>
            @endforeach
        </ul>
    @endif
</div>
