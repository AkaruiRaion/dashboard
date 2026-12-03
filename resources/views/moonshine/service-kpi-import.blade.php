@if(session('kpi_status'))<p role="status">{{ session('kpi_status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<p>На листе «Лист1» укажите месяцы в первой строке с колонки C. Можно загрузить один месяц или несколько. Запишите название службы отдельной строкой, затем её показатели: номер в колонке A, наименование в B. Пустая ячейка означает отсутствие значения. Для подтверждённого нуля укажите 0.</p>
<p>Значения принимаются в процентах от 0 до 100. В ячейке процентного формата Excel введите, например, 98%, в числовой — 98. Перед загрузкой книги с формулами пересчитайте и сохраните её.</p>
<form action="{{ route('moonshine.kpi.import') }}" method="POST" enctype="multipart/form-data" class="space-y-4">
    @csrf
    <label>Отчётный год <input name="year" type="number" min="1900" max="9998" required class="form-input" value="{{ old('year', $year) }}"></label>
    <a class="btn" id="kpi-template" href="{{ route('moonshine.kpi.template', ['year'=>$year]) }}">Скачать шаблон для выбранного года</a>
    <label>Книга KPI <input type="file" name="workbook" accept=".xlsx" class="form-input" required></label>
    @include('moonshine.import-mode')
    <p>Ежемесячное обновление УТК. Единица замены — заполненный месяц выбранного года. Полностью пустые месяцы пропускаются.</p>
    <button class="btn btn-primary" type="submit">Импортировать и опубликовать</button>
</form>
<script>
    (() => {
        const link = document.getElementById('kpi-template');
        const year = link.closest('form').elements.year;
        const mode = link.closest('form').elements.mode;
        const update = () => { const url = new URL(link.href); url.searchParams.set('year', year.value); url.searchParams.set('mode', mode.value); link.href = url; };
        year.addEventListener('input', update);
        mode.addEventListener('change', update);
        update();
    })();
</script>
