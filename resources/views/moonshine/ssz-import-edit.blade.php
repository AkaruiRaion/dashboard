<div class="space-y-4">
    <a class="btn" href="{{ url()->query($pageUrl, ['date' => $row->report_date]) }}">К строкам за день</a>
    <p>{{ $row->canonical_unit }} · {{ $row->report_date }} · {{ $raw['file'] ?? '' }} · лист {{ $row->sheet }}, строка {{ $row->row_number }}</p>
    @if($status = session('ssz_correction_status'))
        <x-moonshine::alert type="success" role="status">{{ $status }}</x-moonshine::alert>
    @endif
    @foreach($errors->all() as $error)
        <x-moonshine::alert type="error" role="alert">{{ $error }}</x-moonshine::alert>
    @endforeach
    <form method="post" action="{{ route('moonshine.ssz-import.update', ['row' => $row->id]) }}" class="space-y-3">
        @csrf
        @method('PUT')
        <input type="hidden" name="revision" value="{{ $row->revision }}">
        <label class="form-label" for="ssz-field">Показатель и текущее значение</label>
        <select class="form-select" id="ssz-field" name="field" required>
            @foreach($fields as $field => $label)
                <option value="{{ $field }}" @selected(old('field') === $field)>{{ $label }} · {{ \Illuminate\Support\Str::limit($values[$field] ?? '—', 100) }}</option>
            @endforeach
        </select>
        <label class="form-label" for="ssz-value">Новое значение</label>
        <textarea class="form-textarea" id="ssz-value" name="value" rows="3" maxlength="5000" aria-describedby="ssz-value-help">{{ old('value') }}</textarea>
        <p id="ssz-value-help">За одно сохранение меняется один показатель. Пустое поле очищает значение, числовой ноль сохраняется как 0.</p>
        <button class="btn btn-primary" type="submit">Сохранить исправление</button>
    </form>
    @if($history->isNotEmpty())
        <section class="space-y-3">
            <h3 class="font-semibold">История исправлений</h3>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Редакция</th><th>Показатель</th><th>Было</th><th>Стало</th><th>Автор</th><th>Время (UTC)</th></tr></thead>
                    <tbody>@foreach($history as $item)
                        <tr><td>{{ $item->revision }}</td><td>{{ $fields[$item->field] }}</td><td>{{ $item->previous_value ?? '—' }}</td><td>{{ $item->value ?? '—' }}</td><td>{{ $item->operator_name }}</td><td>{{ $item->published_at }}</td></tr>
                    @endforeach</tbody>
                </table>
            </div>
        </section>
    @endif
</div>
