@php
    $input = 'entries['.$assignment->id.']';
    $previous = old($prefix.'.rows.acts.0', $values['rows']['acts'][0] ?? []);
    $selected = old($prefix.'.no_events.acts', $values['no_events']['acts'] ?? false)
        ? 'none' : (string) ($previous['record_id'] ?? '');
@endphp
<div x-data="{ selected: @js($selected), records: @js($records->keyBy('id')), get record() { return this.records[this.selected] } }">
    <label for="quality-act-{{ $assignment->id }}">Связать существующую запись по акту</label>
    <select id="quality-act-{{ $assignment->id }}" class="form-select" x-model="selected">
        <option value="">Выберите действие</option>
        <option value="none" @selected($selected === 'none')>Не связывать акт за эти сутки</option>
        @foreach ($records as $record)
            <option value="{{ $record->id }}" @selected($selected === (string) $record->id)>№ {{ $record->act_number }} · {{ date('d.m.Y', strtotime($record->act_date)) }} · {{ $record->part }} · {{ $record->sheet }}!{{ $record->source_row }}</option>
        @endforeach
    </select>
    <input type="hidden" name="{{ $input }}[row_editors][acts]" value="1">
    <input type="hidden" name="{{ $input }}[no_events][acts]" :value="selected === 'none' ? 1 : 0">
    <template x-if="record">
        <div>
            <input type="hidden" name="{{ $input }}[rows][acts][0][record_id]" :value="record.id">
            @if (isset($previous['_row_id']))
                <input type="hidden" name="{{ $input }}[rows][acts][0][_row_id]" value="{{ $previous['_row_id'] }}">
            @endif
            <dl class="mt-2">
                <dt>Цех / цех-виновник</dt><dd x-text="record.unit + ' / ' + (record.culprit ?? '—')"></dd>
                <dt>Обозначение / наименование ПП</dt><dd x-text="record.part + ' · ' + (record.part_name ?? '—')"></dd>
                <dt>Тип изделия</dt><dd x-text="record.product ?? '—'"></dd>
                <dt>Кол-во</dt><dd x-text="record.quantity ?? '—'"></dd>
                <dt>Код / причина отклонения</dt><dd x-text="(record.deviation_code ?? '—') + ' · ' + (record.cause ?? '—')"></dd>
                <dt>Операция обнаружения</dt><dd x-text="record.operation ?? '—'"></dd>
            </dl>
        </div>
    </template>
</div>
