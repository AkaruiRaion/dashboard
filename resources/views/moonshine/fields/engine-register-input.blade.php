@php
    $value = old($name, $edit?->{$name});
    $hasError = $errors->has($name);
    $suggestions = match ($name) {
        'place' => $places,
        'region' => $regions,
        default => null,
    };
    $description = trim(($name === 'region' ? 'engine-geography-hint ' : '').($suggestions !== null ? 'engine-'.$name.'-hint ' : '').($hasError ? 'engine-'.$name.'-error' : ''));
@endphp
<div>
    <label class="form-label" for="engine-{{ $name }}">{{ $fields[$name] }}@if(in_array($name, ['engine', 'place'], true)) <span aria-hidden="true">*</span>@endif</label>
    @if($name === 'runtime')
        <x-moonshine::form.input type="number" id="engine-runtime" name="runtime" :value="is_scalar($value) ? $value : null"
            min="0" max="4294967295" step="1" :aria-invalid="$hasError ? 'true' : 'false'" :aria-describedby="$description ?: null" />
    @elseif($suggestions !== null)
        @php($selected = is_string($value) ? $value : '')
        <x-moonshine::form.select :id="'engine-'.$name" :name="$name" searchable :nullable="$name === 'region'"
            :settings="['create' => true]" :required="$name === 'place'"
            :placeholder="$name === 'place' ? 'Найти площадку' : 'Найти страну или регион'"
            :aria-invalid="$hasError ? 'true' : 'false'" :aria-describedby="$description">
            <x-slot:options>
                <option value=""></option>
                @if($selected !== '' && !$suggestions->containsStrict($selected))
                    <option value="{{ $selected }}" selected>{{ $selected }}</option>
                @endif
                @foreach($suggestions as $suggestion)
                    <option value="{{ $suggestion }}" @selected($suggestion === $selected)>{{ $suggestion }}</option>
                @endforeach
            </x-slot:options>
        </x-moonshine::form.select>
        <p id="engine-{{ $name }}-hint" class="text-sm">Выберите из списка или введите новое значение и нажмите «Добавить».</p>
    @else
        <x-moonshine::form.input :id="'engine-'.$name" :name="$name" :value="is_scalar($value) ? $value : null" maxlength="255"
            :required="$name === 'engine'" :aria-invalid="$hasError ? 'true' : 'false'" :aria-describedby="$description ?: null" />
    @endif
    @error($name)<x-moonshine::form.input-error :id="'engine-'.$name.'-error'">{{ $message }}</x-moonshine::form.input-error>@enderror
</div>
