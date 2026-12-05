@if(session('fans_status'))
    <p role="status" class="alert alert-success mb-4">{{ session('fans_status') }}</p>
@endif
@if(($errors = session('errors')) && $errors->any())
    <div role="alert" class="alert alert-error mb-4">
        <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @if($errors->has('revision'))<a href="{{ $pageUrl }}?month={{ $month }}">Открыть актуальный план</a>@endif
    </div>
@endif

<form method="get" action="{{ $pageUrl }}" class="mb-4">
    <label>Месяц плана <input class="form-input" type="month" name="month" required value="{{ $month }}"></label>
    <button class="btn" type="submit">Открыть месяц</button>
</form>

<form method="post" action="{{ route('moonshine.fans.save') }}" id="fan-monthly-plan" class="space-y-4">
    @csrf
    <input type="hidden" name="month" value="{{ $month }}">
    <input type="hidden" name="revision" value="{{ $revision }}">
    <h2>План выпуска · {{ $date->locale('ru')->isoFormat('MMMM YYYY') }}</h2>
    <datalist id="fan-models">
        @foreach($models as $model)<option value="{{ $model }}"></option>@endforeach
    </datalist>
    <div class="overflow-auto">
        <table class="table">
            <thead><tr><th scope="col">Дата выпуска</th><th scope="col">Изделие</th><th scope="col">План, шт.</th><th scope="col">Факт, шт.</th><th scope="col">Действия</th></tr></thead>
            <tbody>
                @foreach($rows ?: [[]] as $index => $row)
                    @include('moonshine.fan-plan-row', ['release' => $row['release'] ?? null])
                @endforeach
            </tbody>
            <tfoot><tr><th scope="row" colspan="2">Итого за месяц</th><td><output id="fan-plan-total">{{ collect($rows)->sum(fn ($row) => (int) ($row['plan'] ?? 0)) }}</output></td><td>{{ $releases->contains(fn ($row) => $row->fact !== null) ? $releases->sum('fact') : '—' }}</td><td></td></tr></tfoot>
        </table>
    </div>
    <template id="fan-plan-new-row">
        @include('moonshine.fan-plan-row', ['index' => 0, 'row' => [], 'release' => null])
    </template>
    <input type="hidden" name="complete" value="1">
    <button type="button" class="btn" data-add>Добавить выпуск</button>
    <button type="submit" class="btn btn-primary">Сохранить месячный план</button>
</form>

<script>
    (() => {
        const form = document.getElementById('fan-monthly-plan');
        const body = form.querySelector('tbody');
        const template = form.querySelector('template');
        const total = form.querySelector('output');

        function updateTotal() {
            total.value = Array.from(body.querySelectorAll('[data-field="plan"]'))
                .reduce((sum, input) => sum + (input.valueAsNumber || 0), 0);
        }

        function updateRows() {
            const full = body.rows.length >= 200;
            Array.from(body.rows).forEach((row, index) => {
                for (const input of row.querySelectorAll('[data-field]')) {
                    input.name = 'rows[' + index + '][' + input.dataset.field + ']';
                }
                row.querySelector('[data-repeat]').disabled = full;
            });
            form.querySelector('[data-add]').disabled = full;
            updateTotal();
        }

        function addRow(source) {
            const row = template.content.querySelector('tr').cloneNode(true);
            if (source) {
                row.querySelector('[data-field="model"]').value = source.querySelector('[data-field="model"]').value;
                row.querySelector('[data-field="plan"]').value = source.querySelector('[data-field="plan"]').value;
            }
            body.append(row);
            updateRows();
            row.querySelector('[data-field="planned_date"]').focus();
        }

        form.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) return;
            if (button.hasAttribute('data-add')) addRow(null);
            if (button.hasAttribute('data-repeat')) addRow(button.closest('tr'));
            if (button.hasAttribute('data-remove')) {
                button.closest('tr').remove();
                if (body.rows.length === 0) addRow(null);
                else updateRows();
            }
        });
        body.addEventListener('input', updateTotal);
        updateRows();
    })();
</script>
