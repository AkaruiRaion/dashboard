@if(session('cash_flow_status'))<p role="status">{{ session('cash_flow_status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<p>Заполните лист «Данные ДДС» в тысячах рублей. Остатки за месяц указываются на первое число следующего месяца. Пустая ячейка означает отсутствие данных, ноль — подтверждённое нулевое значение. Итоги по статьям пересчитываются при импорте.</p>
<form action="{{ route('moonshine.cash-flow.import') }}" method="POST" enctype="multipart/form-data" class="space-y-4">
    @csrf
    <label>Отчётный год <input class="form-input" type="number" name="year" min="1900" max="9998" required value="{{ old('year', $year) }}"></label>
    <a class="btn" href="{{ route('dashboard.cash-flow.workbook', ['year' => $year]) }}" id="cash-template">Скачать таблицу за выбранный год</a>
    <label>Лист «Данные ДДС» <input class="form-input" type="file" name="workbook" accept=".xlsx" required></label>
    @include('moonshine.import-mode')
    <p>Ежемесячное обновление ФЭО. При пропуске заполняются только пустые суммы. При замене публикуется лист за выбранный год целиком.</p>
    <button class="btn btn-primary" type="submit">Импортировать и опубликовать</button>
</form>
<script>
    (() => {
        const link = document.getElementById('cash-template');
        const year = link.closest('form').elements.year;
        const update = () => { const url = new URL(link.href); url.searchParams.set('year', year.value); link.href = url; };
        year.addEventListener('input', update);
        update();
    })();
</script>
