<tr>
    <td>
        @if($release)
            <time datetime="{{ $release->planned_date }}">{{ \Carbon\CarbonImmutable::parse($release->planned_date)->format('d.m.Y') }}</time>
            <input type="hidden" data-field="planned_date" name="rows[{{ $index }}][planned_date]" value="{{ $release->planned_date }}">
        @else
            <input class="form-input" type="date" aria-label="Дата выпуска" data-field="planned_date" name="rows[{{ $index }}][planned_date]"
                   value="{{ $row['planned_date'] ?? '' }}" min="{{ $month }}-01" max="{{ $date->endOfMonth()->toDateString() }}" required>
        @endif
    </td>
    <td>
        @if($release)
            {{ $release->model }}
            <input type="hidden" data-field="model" name="rows[{{ $index }}][model]" value="{{ $release->model }}">
        @else
            <input class="form-input" type="text" list="fan-models" aria-label="Изделие" placeholder="Выберите или введите модель"
                   data-field="model" name="rows[{{ $index }}][model]" value="{{ $row['model'] ?? '' }}" maxlength="255" required>
        @endif
    </td>
    <td><input class="form-input" type="number" aria-label="План, шт." data-field="plan" name="rows[{{ $index }}][plan]"
               value="{{ $row['plan'] ?? '' }}" min="0" max="4294967295" step="1" required></td>
    <td>{{ $release?->fact ?? '—' }}
        @if($release?->actual_date)<small>от {{ \Carbon\CarbonImmutable::parse($release->actual_date)->format('d.m.Y') }}</small>@endif
    </td>
    <td>
        <button type="button" class="btn btn-sm" data-repeat>Ещё дата</button>
        @unless($release)<button type="button" class="btn btn-sm" data-remove>Убрать</button>@endunless
    </td>
</tr>
