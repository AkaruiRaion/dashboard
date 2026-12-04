<details class="mb-4">
        <summary>Зарегистрированные задания ({{ $tasks->count() }})</summary>
        <ul class="space-elements mt-4">
            @foreach ($tasks as $task)
                <li>
                    <strong>№ {{ $task->number }}</strong> @if ($task->preliminary)<small>предварительно</small>@endif
                    · {{ $task->issue_date }} · {{ $task->summary }}
                    <div>Адресат: {{ $task->recipient }}</div>
                    @if ($user->isSuperUser())
                        <form action="{{ route('moonshine.emergency.map', $task->id) }}" method="post" style="display:flex;gap:8px">
                        @csrf @method('PUT')
                        <select name="division_id" class="form-select" aria-label="Подразделение АЗ № {{ $task->number }}"><option value="">Не сопоставлено</option>
                            @foreach ($divisions as $id => $name)<option value="{{ $id }}" @selected($task->division_id === $id)>{{ $name }}</option>@endforeach
                        </select><button class="btn" type="submit">Сохранить</button>
                    </form>
                    @else
                        <div>Подразделение: {{ $divisions[$task->division_id] ?? 'Не сопоставлено' }}</div>
                    @endif
                </li>
            @endforeach
        </ul>
    </details>
