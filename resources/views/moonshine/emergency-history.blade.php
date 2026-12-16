@foreach ($batches as $batch)
    <details @if($loop->first) open @endif>
        <summary>Версия {{ $batch->version }} · {{ $batch->status === 'draft' ? 'Черновик' : 'Заполнено' }} · {{ $batch->created_at->format('d.m.Y H:i') }} · {{ $batch->user?->name ?? '—' }}</summary>
        @foreach ($batch->snapshot['registered_tasks'] as $task)
            <dl class="mb-4">
                @foreach ($fields as $key => $field)
                    @continue($key === 'task_id')
                    <dt>{{ $field['label'] }}</dt>
                    <dd class="whitespace-pre-wrap break-words">
                        @if ($key === 'division_id')
                            {{ $task['recipient'] ?? $divisions[$task[$key] ?? ''] ?? '—' }}
                        @elseif ($field['type'] === 'date' && filled($task[$key] ?? null))
                            {{ \Carbon\CarbonImmutable::parse($task[$key])->format('d.m.Y') }}
                        @else
                            {{ $task[$key] ?? '—' }}
                        @endif
                    </dd>
                @endforeach
                @foreach (['summary'=>'Поручение','due_text'=>'Срочность','provided_division'=>'Обеспечиваемое подразделение','object'=>'Объект','source'=>'Основание','initial_state'=>'Состояние','positions_text'=>'Позиции','preliminary'=>'Предварительно'] as $key => $label)
                    @if (filled($task[$key] ?? null))<dt>{{ $label }}</dt><dd>{{ $task[$key] }}</dd>@endif
                @endforeach
            </dl>
        @endforeach
    </details>
@endforeach
