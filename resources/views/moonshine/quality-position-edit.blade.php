<div class="space-y-4">
    <a class="btn" href="{{ $pageUrl }}">К журналу</a>
    <p>Позиция № {{ $position->id }} · редакция {{ $position->version }} · {{ $position->source_file ?? (str_starts_with($position->source_key, \App\Services\DataEntry\QualityPositionRegister::MANUAL_SOURCE_PREFIX) ? 'Ручной ввод' : 'Внешний источник') }}</p>
    @if ($errors->any())
        @foreach ($errors->all() as $error)
            <x-moonshine::alert type="error" role="alert">{{ $error }}</x-moonshine::alert>
        @endforeach
    @endif
    <form action="{{ route('moonshine.quality-positions.update', $position->id) }}" method="post" class="space-y-4">
        @csrf
        @method('PUT')
        <input type="hidden" name="version" value="{{ $position->version }}">
        <div class="grid gap-3 md:grid-cols-2">
            @foreach ($fields as $key => $field)
                <label class="form-label">
                    {{ $field['label'] }}
                    @if ($field['type'] === 'textarea')
                        <textarea class="form-input" name="{{ $key }}" maxlength="5000">{{ old($key, $position->$key) }}</textarea>
                    @else
                        <input class="form-input" type="{{ $field['type'] }}" name="{{ $key }}" value="{{ old($key, $position->$key) }}"
                            @required($field['required'])
                            @if ($field['type'] === 'number') min="0" max="1000000000" step="1" @endif
                            @if ($field['type'] === 'text') maxlength="255" @endif>
                    @endif
                </label>
            @endforeach
        </div>
        <button class="btn btn-primary" type="submit">Опубликовать исправление</button>
    </form>
    <details>
        <summary>Удалить позицию</summary>
        <p>Позиция будет исключена из журнала и показателей. Остальные позиции акта сохранятся.</p>
        <form action="{{ route('moonshine.quality-positions.destroy', $position->id) }}" method="post">
            @csrf
            @method('DELETE')
            <input type="hidden" name="version" value="{{ $position->version }}">
            <button type="submit" class="btn btn-error">Подтвердить удаление</button>
        </form>
    </details>
    @if ($revisions->isNotEmpty())
        <h3>Редакции позиции</h3>
        <ul>
            @foreach ($revisions as $revision)
                <li>№ {{ $revision->version }} · {{ $revision->author_name ?? 'Архив' }}
                    @if ($revision->published_at)
                        · {{ \Carbon\CarbonImmutable::parse($revision->published_at)->timezone('Europe/Moscow')->format('d.m.Y H:i') }} МСК
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
