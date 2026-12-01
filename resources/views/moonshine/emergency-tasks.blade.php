@if (session('emergency_status'))<p role="status" class="alert alert-success mb-4">{{ session('emergency_status') }}</p>@endif
@if ($errors->any())<ul role="alert" class="alert alert-error mb-4">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<p>Здесь регистрируется документ выдачи. Ежедневные сообщения об исполнении сохраняйте в назначенной форме и завершайте дневной отчёт.</p>
<a class="btn mt-2 mb-4" href="{{ $entryUrl }}">Перейти к заполнению отчёта</a>
<details @if ($errors->any()) open @endif class="mb-4">
    <summary>Добавить новое аварийное задание</summary>
    <form method="post" action="{{ route('moonshine.emergency.store') }}" class="mt-4">
        @csrf
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px">
            @foreach (['number' => 'Номер АЗ', 'issue_date' => 'Дата выдачи', 'recipient' => 'Адресат как в документе', 'owner' => 'Ответственный / исполнитель', 'summary' => 'Краткое поручение', 'due_date' => 'Установленный срок', 'due_text' => 'Текст срочности', 'provided_division' => 'Обеспечиваемое подразделение', 'object' => 'Объект / изделие / оборудование / материал'] as $key => $label)
                <label>{{ $label }} @if (in_array($key, ['number', 'issue_date', 'recipient', 'summary'])) * @endif
                    <input class="form-input" name="{{ $key }}" type="{{ in_array($key, ['issue_date', 'due_date']) ? 'date' : 'text' }}"
                        value="{{ old($key, $key === 'issue_date' ? now('Europe/Moscow')->toDateString() : '') }}"
                        @required(in_array($key, ['number', 'issue_date', 'recipient', 'summary'])) maxlength="{{ $key === 'number' ? 100 : 255 }}">
                </label>
            @endforeach
            <label>Подразделение (подтверждённая связь)
                <select class="form-select" name="division_id">
                    @if ($user->isSuperUser())<option value="">Не сопоставлено</option>@endif
                    @foreach ($divisions as $id => $name)<option value="{{ $id }}" @selected((string) old('division_id', $user->division_id) === (string) $id)>{{ $name }}</option>@endforeach
                </select>
            </label>
            <label>Состояние<select class="form-select" name="initial_state">@foreach ($states as $state)<option @selected(old('initial_state', 'Нет сведений') === $state)>{{ $state }}</option>@endforeach</select></label>
        </div>
        @foreach (['description' => 'Полное поручение *', 'reason' => 'Причина', 'source' => 'Источник / основание *', 'positions_text' => 'Позиции: каждая строка — объект | количество | единица | срок ГГГГ-ММ-ДД'] as $key => $label)
            <label class="block mt-4">{{ $label }}<textarea class="form-textarea" name="{{ $key }}" rows="{{ $key === 'description' ? 6 : 3 }}" @required(in_array($key, ['description', 'source']))>{{ old($key) }}</textarea></label>
        @endforeach
        <label class="block mt-4"><input type="checkbox" name="preliminary" value="1" @checked(old('preliminary'))> Номер / расшифровка требуют проверки</label>
        <button class="btn btn-primary mt-4" type="submit">Зарегистрировать документ выдачи</button>
    </form>
</details>
<div style="overflow-x:auto">
    <table class="table"><thead><tr><th>№ АЗ</th><th>Дата выдачи</th><th>Поручение</th><th>Адресат</th><th>Подразделение</th></tr></thead><tbody>
        @forelse ($tasks as $task)
            <tr><td>{{ $task->number }} @if ($task->preliminary)<small>предварительно</small>@endif</td><td>{{ $task->issue_date }}</td><td>{{ $task->summary }}</td><td>{{ $task->recipient }}</td>
                <td>@if ($user->isSuperUser())
                    <form action="{{ route('moonshine.emergency.map', $task->id) }}" method="post" style="display:flex;gap:8px">
                        @csrf @method('PUT')
                        <select name="division_id" class="form-select" aria-label="Подразделение АЗ № {{ $task->number }}"><option value="">Не сопоставлено</option>
                            @foreach ($divisions as $id => $name)<option value="{{ $id }}" @selected($task->division_id === $id)>{{ $name }}</option>@endforeach
                        </select><button class="btn" type="submit">Сохранить</button>
                    </form>
                @else {{ $divisions[$task->division_id] ?? 'Не сопоставлено' }} @endif</td>
            </tr>
        @empty<tr><td colspan="5">Задания пока не зарегистрированы.</td></tr>@endforelse
    </tbody></table>
</div>
{{ $tasks->links() }}
