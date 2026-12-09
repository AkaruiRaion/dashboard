<div class="space-y-4">
    @if (session('quality_status'))
        <x-moonshine::alert type="success" role="status">{{ session('quality_status') }}</x-moonshine::alert>
    @endif
    <form method="get" action="{{ $pageUrl }}" class="flex flex-wrap items-end gap-3">
        <div>
            <label for="quality-act-number" class="form-label">Номер акта</label>
            <x-moonshine::form.input id="quality-act-number" name="number" :value="$number" maxlength="255" />
        </div>
        <button class="btn" type="submit">Найти позиции</button>
        @if ($number !== null)<a class="btn" href="{{ $pageUrl }}">Все акты</a>@endif
    </form>
    @if ($rows->isEmpty())
        <p>{{ $number === null ? 'Нет зарегистрированных актов.' : 'По этому номеру позиции не найдены.' }}</p>
    @else
        <div class="overflow-x-auto">
            <table class="table">
                <thead><tr><th>Дата акта</th><th>Номер</th><th>Подразделение</th><th>Деталь</th><th>Количество</th><th>Источник</th><th>Редакция</th><th>Позиция</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td>{{ \Carbon\CarbonImmutable::parse($row->act_date)->format('d.m.Y') }}</td>
                            <td>{{ $row->act_number }}</td><td>{{ $row->unit }}</td><td>{{ $row->part }}</td>
                            <td>{{ $row->quantity ?? '—' }}</td>
                            <td>{{ $row->source_file ?? (str_starts_with($row->source_key, \App\Services\DataEntry\QualityPositionRegister::MANUAL_SOURCE_PREFIX) ? 'Ручной ввод' : 'Внешний источник') }}</td>
                            <td>{{ $row->version }}</td>
                            <td><a class="btn" href="{{ url()->query($pageUrl, ['position' => $row->id]) }}">Открыть</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
    @endif
</div>
