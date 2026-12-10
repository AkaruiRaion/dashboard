@if ($reportUrl ?? null)
    <a class="btn mb-4" href="{{ $reportUrl }}">Журнал редакций отчёта</a>
@endif
@if ($history->isEmpty())
    <p>Исправлений в журнале записей пока нет.</p>
@else
    <ul class="space-y-3">
        @foreach ($history as $revision)
            <li>
                <details>
                    <summary>{{ $revision->action === 'delete' ? 'Удаление' : 'Исправление' }} · {{ $revision->author_name }} · {{ $revision->recorded_at }}</summary>
                    <x-moonshine::table>
                        <x-slot:thead><tr><th>Поле</th><th>До</th><th>После</th></tr></x-slot:thead>
                        <x-slot:tbody>
                            @foreach (array_replace($revision->after ?? [], $revision->before) as $field => $value)
                                @php($value = $revision->before[$field] ?? null)
                                @if ($revision->after === null || $value !== ($revision->after[$field] ?? null))
                                    <tr>
                                        <th>{{ $labels[$field] ?? $field }}</th>
                                        <td class="whitespace-pre-wrap">{{ is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : ($value ?? '—') }}</td>
                                        <td class="whitespace-pre-wrap">{{ is_array($revision->after[$field] ?? null) ? json_encode($revision->after[$field], JSON_UNESCAPED_UNICODE) : ($revision->after[$field] ?? '—') }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        </x-slot:tbody>
                    </x-moonshine::table>
                </details>
            </li>
        @endforeach
    </ul>
@endif
