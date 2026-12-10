<div class="space-y-4">
    <p>{{ $row->model }} · плановая дата {{ $row->planned_date }} · план {{ $row->plan }} шт.</p>
    <p>Исходный факт {{ $row->fact ?? '—' }} шт. @if ($row->actual_date) · на {{ $row->actual_date }} @endif</p>
    <a class="btn" href="{{ url()->query(app(\App\MoonShine\Pages\FanSchedulePage::class)->getUrl(), ['month' => $row->month]) }}">Месячный график</a>
    @foreach ($errors->all() as $error)
        <x-moonshine::alert type="error" role="alert">{{ $error }}</x-moonshine::alert>
    @endforeach
    @if ($action !== 'show')
    <form action="{{ $saveUrl }}" method="post" class="space-y-4">
        @csrf
        @method($action === 'delete' ? 'DELETE' : 'PUT')
        <input type="hidden" name="version" value="{{ old('version', $version) }}">
        <input type="hidden" name="planned_date" value="{{ $row->planned_date }}">
        <input type="hidden" name="model" value="{{ $row->model }}">
        @if ($action === 'delete')
            <p>Из итога будет исключён исходный факт этого изделия. План и граница учёта суточного выпуска сохранятся.</p>
            <button type="submit" class="btn btn-error">Подтвердить удаление</button>
        @else
            <label class="form-label">Исходный факт, шт.
                <x-moonshine::form.input type="number" name="fact" min="0" max="4294967295" required :value="old('fact', $row->fact)" />
            </label>
            <label class="form-label">Дата исходного факта
                <x-moonshine::form.input type="date" name="actual_date" :value="old('actual_date', $row->actual_date)" />
            </label>
            <p>В итог добавляется суточный выпуск за даты после указанной. При пустой дате учитывается весь суточный выпуск.</p>
            <button type="submit" class="btn btn-primary">Сохранить исходный факт</button>
        @endif
    </form>
    @endif
</div>
