<div class="space-y-4">
    <div class="flex flex-wrap items-center gap-3">
        <a class="btn" href="{{ $listUrl }}"><x-moonshine::icon icon="arrow-left" /> К реестру</a>
        @if($edit)
            <x-moonshine::badge :color="$edit->active ? 'success' : 'secondary'">{{ $edit->active ? 'В эксплуатации' : 'Архив' }}</x-moonshine::badge>
            <span class="text-sm">Запись № {{ $edit->id }} · редакция {{ $edit->revision }}</span>
            <a class="btn" href="#engine-history">История изменений</a>
        @endif
    </div>

    @if(session('engine_status'))
        <x-moonshine::alert type="success" role="status">{{ session('engine_status') }}</x-moonshine::alert>
    @endif
    @if($errors->getBag('default')->any())
        <x-moonshine::alert type="error" role="alert">
            @if($errors->has('revision')){{ $errors->first('revision') }}@else Проверьте поля с ошибками перед сохранением. @endif
        </x-moonshine::alert>
    @endif

    <form method="post" action="{{ $action }}" class="space-y-4">
        @csrf
        @if($edit)
            @method('PUT')
            <input type="hidden" name="revision" value="{{ $errors->has('revision') ? $edit->revision : old('revision', $edit->revision) }}">
        @endif

        <fieldset class="engine-register-fieldset space-y-3">
            <legend>Основные данные</legend>
            <p class="text-sm">Двигатель и место обязательны. Наработку укажите целым числом от нуля или оставьте поле пустым.</p>
            <div class="grid gap-3 md:grid-cols-3">
                @foreach(['engine', 'place', 'runtime'] as $name)
                    @include('moonshine.fields.engine-register-input', ['name' => $name])
                @endforeach
            </div>
        </fieldset>

        <fieldset class="engine-register-fieldset space-y-3">
            <legend>География и оператор</legend>
            <p id="engine-geography-hint" class="text-sm">Область просмотра и страну или регион заполните вместе либо оставьте оба поля пустыми.</p>
            <div class="grid gap-3 md:grid-cols-2">
                <div>
                    <label class="form-label" for="engine-area">{{ $fields['area'] }}</label>
                    <select class="form-select" id="engine-area" name="area" aria-invalid="{{ $errors->has('area') ? 'true' : 'false' }}"
                        aria-describedby="engine-geography-hint{{ $errors->has('area') ? ' engine-area-error' : '' }}">
                        <option value="">Выберите область</option>
                        @foreach($areas as $key => $label)
                            <option value="{{ $key }}" @selected(old('area', $edit?->area) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('area')<x-moonshine::form.input-error id="engine-area-error">{{ $message }}</x-moonshine::form.input-error>@enderror
                </div>
                @foreach(['region', 'city', 'address', 'operator'] as $name)
                    @include('moonshine.fields.engine-register-input', ['name' => $name])
                @endforeach
            </div>
        </fieldset>

        <div class="flex flex-wrap gap-3">
            <button class="btn btn-primary" type="submit">{{ $edit ? 'Сохранить изменения' : 'Сохранить двигатель' }}</button>
            @if(session('engine_status'))
                <a class="btn" href="{{ url()->query($listUrl, ['create' => 1]) }}">Добавить ещё двигатель</a>
            @else
                <a class="btn" href="{{ $listUrl }}">Отмена</a>
            @endif
        </div>
    </form>

    @if($edit)
        <section id="engine-history" class="space-y-3">
            <h2 class="text-base font-semibold">История изменений</h2>
            @foreach($versions as $version)
                <details class="space-y-2">
                    <summary class="cursor-pointer">
                        Редакция {{ $version['revision'] }} · {{ ['baseline' => 'Исходная запись', 'manual' => 'Ручной ввод', 'xlsx' => 'Excel'][$version['channel']] }}
                        @if($version['recorded_at']) · {{ $version['recorded_at'] }} @endif
                    </summary>
                    @if($version['snapshot_date'])<p>Дата среза {{ $version['snapshot_date'] }}</p>@endif
                    @if($version['source_file'])<p>{{ $version['source_file'] }}@if($version['source_row']), строка {{ $version['source_row'] }}@endif</p>@endif
                    <dl class="engine-register-snapshot grid gap-2 sm:grid-cols-2">
                        @foreach($fields as $key => $label)
                            @php($value = $version['snapshot'][$key])
                            <div><dt class="text-sm font-semibold">{{ $label }}</dt><dd>{{ $key === 'area' ? ($areas[$value] ?? '—') : ($value ?? '—') }}</dd></div>
                        @endforeach
                        <div><dt class="text-sm font-semibold">Состав парка</dt><dd>{{ $version['snapshot']['active'] ? 'В эксплуатации' : 'Архив' }}</dd></div>
                    </dl>
                </details>
            @endforeach
        </section>
    @endif
</div>
