@if(session('fans_status'))<p role="status">{{ session('fans_status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<form method="get" action="{{ $pageUrl }}" class="mb-4">
    <label>Месяц плана <input class="form-input" type="month" name="month" required value="{{ $month }}"></label>
    <button class="btn">Открыть месяц</button>
</form>
@if($entry)
    <h2>План выпуска на {{ $month }}</h2>
    @php
        $planned = $rows->map(fn ($row) => ['model' => $row->model, 'planned_date' => $row->planned_date, 'plan' => $row->plan])->values()->all();
        $blank = ['model' => '', 'planned_date' => $month.'-01', 'plan' => ''];
    @endphp
    <form method="post" action="{{ route('moonshine.fans.save') }}" x-data="{rows: @js(old('rows', $planned ?: [$blank])), blank: @js($blank)}">
        @csrf
        <input type="hidden" name="month" value="{{ $month }}">
        <input type="hidden" name="revision" value="{{ old('revision', $revision) }}">
        <template x-for="(row,i) in rows" :key="i">
            <fieldset class="mb-4">
                <label>Изделие <input class="form-input" :name="'rows['+i+'][model]'" x-model="row.model" required maxlength="255" :readonly="i < {{ count($planned) }}"></label>
                <label>Плановая дата <input class="form-input" type="date" :name="'rows['+i+'][planned_date]'" x-model="row.planned_date" required :readonly="i < {{ count($planned) }}"></label>
                <label>План, шт. <input class="form-input" type="number" min="0" step="1" :name="'rows['+i+'][plan]'" x-model="row.plan" required></label>
                <button class="btn" type="button" x-show="i >= {{ count($planned) }}" @click="rows.splice(i,1)">Убрать</button>
            </fieldset>
        </template>
        <input type="hidden" name="complete" value="1">
        <button type="button" class="btn" @click="rows.push({...blank})">Добавить выпуск</button>
        <button class="btn btn-primary">Сохранить месячный план</button>
    </form>
@endif
@if($import)
    <h2>Импорт графика из Excel</h2>
    <form action="{{ route('moonshine.fans.import') }}" method="POST" enctype="multipart/form-data" class="space-y-4">
        @csrf
        <p>Заполните лист «Вентиляторы». Столбцы по порядку — изделие, плановая дата, план, факт и фактическая дата. Для будущего выпуска оставьте оба поля факта пустыми.</p>
        @include('moonshine.import-mode')
        <p>Факт из книги учитывается по фактическую дату включительно. После неё добавляется выпуск из суточных форм. Записи сопоставляются по изделию и плановой дате.</p>
        <a class="btn" href="{{ route('moonshine.fans.template') }}">Скачать шаблон XLSX</a>
        <label>Книга Excel <input type="file" name="workbook" accept=".xlsx" required></label>
        <button class="btn btn-primary" type="submit">Импортировать график</button>
    </form>
@endif
@if($rows->isNotEmpty())
    <h2>Запланированные выпуски</h2>

    <div class="overflow-auto"><table class="table"><thead><tr><th>Изделие</th><th>Плановая дата</th><th>План, шт.</th><th>Факт, шт.</th><th>Фактическая дата</th></tr></thead>
        <tbody>@foreach($rows as $row)<tr><td>{{ $row->model }}</td><td>{{ $row->planned_date }}</td><td>{{ $row->plan }}</td><td>{{ $row->fact ?? '—' }}</td><td>{{ $row->actual_date ?? '—' }}</td>

        </tr>@endforeach</tbody>
    </table></div>
@endif
