@php
    $outcomes = ['added' => 'Добавлено', 'unchanged' => 'Без изменений', 'conflict' => 'Конфликты',
        'rejected' => 'Отклонено', 'missing' => 'Исчезли из выгрузки', 'deleted' => 'Ранее удалены'];
    $fields = array_map(fn (array $field): string => $field['label'], config('data_entry.forms.quality_positions.tables.positions.fields')) + ['unit' => 'Цех'];
    $register = app(\App\MoonShine\Resources\DataEntry\QualityPositionsResource::class);
    $totals = $counts->groupBy(fn ($row) => $row->result === 'skipped' || $row->result === 'rejected' ? $row->reason : $row->result)
        ->map(fn ($group) => $group->sum('quantity'));
@endphp
<section id="register-import-details" class="space-y-3">
    <dl class="import-facts">
        @foreach ($outcomes as $key => $label)
            <div><dt>{{ $label }}</dt><dd>{{ $key === 'rejected' ? (isset($totals['quality_invalid']) ? $run->row_count : 0) : ($totals[$key] ?? 0) }}</dd></div>
        @endforeach
        <div><dt>Ошибки получения</dt><dd>{{ $totals['quality_fetch_error'] ?? 0 }}</dd></div>
    </dl>
    @if ($items->isNotEmpty() || isset($filters['result']))
        <form action="{{ $pageUrl }}" method="GET" class="import-actions">
            <input type="hidden" name="run" value="{{ $run->id }}">
            <label>Результат
                <select class="form-select" name="result">
                    <option value="">Все</option>
                    @foreach ($results as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['result'] ?? null) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="btn">Применить</button>
        </form>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Ключ позиции</th><th>Результат сверки</th><th>История позиции</th></tr></thead>
                <tbody>
                    @forelse ($items as $row)
                        <tr>
                            <td class="break-all">{{ $row->item_key ?? ($row->row_number ? 'Строка '.$row->row_number : '—') }}</td>
                            <td>
                                {{ $outcomes[$row->reason] ?? $results[$row->result] }}
                                @if ($row->message)<br>{{ $row->message }}@endif
                                @isset($row->details['incoming'])
                                    <details>
                                        <summary>Сравнить значения</summary>
                                        <dl>
                                            @foreach ($row->details['incoming'] as $field => $value)
                                                <dt>{{ $fields[$field] ?? $field }}</dt>
                                                <dd>Выгрузка · {{ $value ?? '—' }}</dd>
                                                @isset($row->details['current'])
                                                    <dd>Текущее · {{ $row->details['current'][$field] ?? '—' }}</dd>
                                                @endisset
                                            @endforeach
                                        </dl>
                                    </details>
                                @endisset
                            </td>
                            <td>
                                @isset($row->details['position'])
                                    <a class="link" href="{{ $register->getIndexPageUrl(['tab' => 'records', 'action' => 'history', 'position' => $row->details['position']]) }}">
                                        {{ $row->history_revision ? 'Редакция '.$row->history_revision : 'История' }}
                                    </a>
                                @endisset
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3">Нет результатов с выбранным фильтром.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $items->links() }}
    @endif
</section>
