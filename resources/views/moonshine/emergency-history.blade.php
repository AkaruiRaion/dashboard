@foreach ($batches as $batch)
    <details @if($loop->first) open @endif>
        <summary>Версия {{ $batch->version }} · {{ $batch->status === 'draft' ? 'Черновик' : 'Заполнено' }} · {{ $batch->created_at->format('d.m.Y H:i') }}</summary>
        @foreach ($batch->snapshot['registered_tasks'] as $task)
            <dl class="mb-4">
                @foreach (['number'=>'№ АЗ','issue_date'=>'Дата выдачи','recipient'=>'Адресат','summary'=>'Поручение','description'=>'Полное поручение','owner'=>'Ответственный','reason'=>'Причина','due_date'=>'Срок','due_text'=>'Срочность','provided_division'=>'Обеспечиваемое подразделение','object'=>'Объект','source'=>'Основание','initial_state'=>'Состояние','positions_text'=>'Позиции','preliminary'=>'Предварительно'] as $key => $label)
                    @if (filled($task[$key] ?? null))<dt>{{ $label }}</dt><dd>{{ $task[$key] }}</dd>@endif
                @endforeach
            </dl>
        @endforeach
    </details>
@endforeach
