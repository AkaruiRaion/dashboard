<tr>
    <td>
        @if($release)
            <time datetime="{{ $release->planned_date }}">{{ \Carbon\CarbonImmutable::parse($release->planned_date)->format('d.m.Y') }}</time>
            <input type="hidden" data-field="planned_date" name="rows[{{ $index }}][planned_date]" value="{{ $release->planned_date }}">
        @else
            <x-moonshine::form.input type="date" aria-label="Дата выпуска" data-field="planned_date" name="rows[{{ $index }}][planned_date]"
                :value="$row['planned_date'] ?? ''" min="{{ $month }}-01" :max="$date->endOfMonth()->toDateString()" required />
        @endif
    </td>
    <td>
        @if($release)
            {{ $release->model }}
            <input type="hidden" data-field="model" name="rows[{{ $index }}][model]" value="{{ $release->model }}">
        @else
            <x-moonshine::form.input type="text" list="fan-models" aria-label="Изделие" placeholder="Введите модель"
                data-field="model" name="rows[{{ $index }}][model]" :value="$row['model'] ?? ''" maxlength="255" required />
        @endif
    </td>
    <td>
        <x-moonshine::form.input type="number" aria-label="План, шт." data-field="plan" name="rows[{{ $index }}][plan]"
            :value="$row['plan'] ?? ''" min="0" max="4294967295" step="1" required />
    </td>
    <td>
        {{ $release?->fact ?? '—' }}
        @if($release?->actual_date)
            <small class="block">от <time datetime="{{ $release->actual_date }}">{{ \Carbon\CarbonImmutable::parse($release->actual_date)->format('d.m.Y') }}</time></small>
        @endif
    </td>
    <td>
        <div class="fan-schedule-controls">
            @if ($release && request()->user()?->isSuperUser())
                <a class="btn btn-sm" href="{{ app(\App\MoonShine\Pages\FanSchedulePage::class)->baselineUrl($release->planned_date, $release->model, 'edit', ['from_schedule' => 1]) }}">Исходный факт</a>
            @endif
            <x-moonshine::form.button class="btn-sm" data-repeat title="Скопировать изделие и план на другую дату">Ещё дата</x-moonshine::form.button>
            @unless($release)
                <x-moonshine::form.button class="btn-sm" data-remove>Убрать</x-moonshine::form.button>
            @endunless
        </div>
    </td>
</tr>
