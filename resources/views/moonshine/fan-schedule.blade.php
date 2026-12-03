@if(session('fans_status'))<p role="status">{{ session('fans_status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
@if($entry)
    <p>Ежедневное обновление графика · ПДО.</p>
    <h2>{{ $edit ? 'Изменить выпуск' : 'Запланировать выпуск' }}</h2>
    <form action="{{ route('moonshine.fans.save') }}" method="POST" class="space-y-4">
        @csrf
        @if($edit)<input type="hidden" name="revision" value="{{ old('revision', $revision) }}">@endif
        <label>Изделие <input class="form-input" name="model" required maxlength="255" @readonly($edit) value="{{ old('model', $edit?->model) }}"></label>
        <label>Плановая дата <input class="form-input" name="planned_date" type="date" required @readonly($edit) value="{{ old('planned_date', $edit?->planned_date) }}"></label>
        <label>План, шт. <input class="form-input" name="plan" type="number" min="0" step="1" required value="{{ old('plan', $edit?->plan) }}"></label>
        <label>Факт, шт. <input class="form-input" name="fact" type="number" min="0" step="1" value="{{ old('fact', $edit?->fact) }}"></label>
        <label>Фактическая дата <input class="form-input" name="actual_date" type="date" value="{{ old('actual_date', $edit?->actual_date) }}"></label>
        <button type="submit" class="btn btn-primary">Сохранить выпуск</button>
        @if($edit)<a class="btn" href="{{ $pageUrl }}?month={{ $month }}">Отмена</a>@endif
    </form>
@endif
@if($import)
    <h2>Импорт графика из Excel</h2>
    <form action="{{ route('moonshine.fans.import') }}" method="POST" enctype="multipart/form-data" class="space-y-4">
        @csrf
        <p>Заполните лист «Вентиляторы». Столбцы по порядку — изделие, плановая дата, план, факт и фактическая дата. Для будущего выпуска оставьте оба поля факта пустыми.</p>
        @include('moonshine.import-mode')
        <p>Ежедневное обновление ПДО. Записи сопоставляются по изделию и плановой дате.</p>
        <a class="btn" href="{{ route('moonshine.fans.template') }}">Скачать шаблон XLSX</a>
        <label>Книга Excel <input type="file" name="workbook" accept=".xlsx" required></label>
        <button class="btn btn-primary" type="submit">Импортировать график</button>
    </form>
@endif
@if($months->isNotEmpty())
    <h2>Запланированные выпуски</h2>
    <form action="{{ $pageUrl }}" method="GET">
        <label>Месяц <select class="form-select" name="month">@foreach($months as $key)<option value="{{ $key }}" @selected($key===$month)>{{ $key }}</option>@endforeach</select></label>
        <button class="btn" type="submit">Открыть</button>
    </form>
    <div class="overflow-auto"><table class="table"><thead><tr><th>Изделие</th><th>Плановая дата</th><th>План, шт.</th><th>Факт, шт.</th><th>Фактическая дата</th>@if($entry)<th></th>@endif</tr></thead>
        <tbody>@foreach($rows as $row)<tr><td>{{ $row->model }}</td><td>{{ $row->planned_date }}</td><td>{{ $row->plan }}</td><td>{{ $row->fact ?? '—' }}</td><td>{{ $row->actual_date ?? '—' }}</td>
            @if($entry)<td><a href="{{ $pageUrl.'?'.http_build_query(['month'=>$month,'planned_date'=>$row->planned_date,'model'=>$row->model]) }}">Изменить</a></td>@endif
        </tr>@endforeach</tbody>
    </table></div>
@endif
