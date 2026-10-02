<div x-data="dataEntryRows(JSON.parse($el.dataset.entryRows))"
     role="group" aria-label="{{ $groupLabel }}"
     data-entry-rows="{{ json_encode($rowConfig, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}">
    <input type="hidden" name="{{ $readyName }}" value="0" :value="entryReady ? 1 : 0">
    <div class="space-elements">
        {!! $table !!}

        <div>
            {!! $addButton !!}
        </div>
    </div>

    @if($hint !== '')
        <x-moonshine::form.hint>{{ $hint }}</x-moonshine::form.hint>
    @endif

    <template x-for="(entryRow, entryIndex) in entryRows" :key="entryRow._key">
        <div>
            @foreach($columns as $column)
                <input type="hidden"
                       :name="entryInputName(entryIndex, @js($column))"
                       :value="entryRow[@js($column)] ?? ''">
            @endforeach
        </div>
    </template>

    {!! $modal !!}

    <noscript>Для добавления и редактирования строк включите JavaScript.</noscript>
</div>
