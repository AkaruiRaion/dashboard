@if(session('fans_status'))
    <x-moonshine::alert type="success" role="status" class="mb-4">{{ session('fans_status') }}</x-moonshine::alert>
@endif
@if(($errors = session('errors')) && $errors->any())
    <x-moonshine::alert type="error" role="alert" class="mb-4">
        <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @if($errors->has('revision'))
            <x-moonshine::link-button href="{{ $pageUrl }}?month={{ $month }}" class="btn-sm mt-2">Открыть актуальный план</x-moonshine::link-button>
        @endif
    </x-moonshine::alert>
@endif

<div class="fan-schedule-toolbar mb-4">
    <x-moonshine::heading tag="h2" id="fan-plan-heading">
        План выпуска · {{ $date->locale('ru')->isoFormat('MMMM YYYY') }}
    </x-moonshine::heading>
    <nav class="fan-schedule-controls" aria-label="Навигация по месяцам">
        @if($date->year > 1000 || $date->month > 1)
            <x-moonshine::link-button href="{{ $pageUrl }}?month={{ $date->subMonth()->format('Y-m') }}" aria-label="Предыдущий месяц">
                <x-moonshine::icon icon="chevron-left" />
            </x-moonshine::link-button>
        @endif
        <form method="get" action="{{ $pageUrl }}" class="fan-schedule-controls">
            <x-moonshine::form.input type="month" name="month" aria-label="Месяц плана" min="1000-01" max="9999-12" required :value="$month" />
            <x-moonshine::form.button type="submit">Открыть месяц</x-moonshine::form.button>
        </form>
        @if($date->year < 9999 || $date->month < 12)
            <x-moonshine::link-button href="{{ $pageUrl }}?month={{ $date->addMonth()->format('Y-m') }}" aria-label="Следующий месяц">
                <x-moonshine::icon icon="chevron-right" />
            </x-moonshine::link-button>
        @endif
    </nav>
</div>

<form method="post" action="{{ route('moonshine.fans.save') }}" id="fan-monthly-plan" class="space-y-4">
    @csrf
    <input type="hidden" name="month" value="{{ $month }}">
    <input type="hidden" name="revision" value="{{ $revision }}">
    <div class="fan-schedule-toolbar">
        <div class="fan-schedule-controls" aria-label="Итого за месяц" role="group">
            <x-moonshine::badge color="primary">
                План: <output id="fan-plan-total">{{ collect($rows)->sum(fn ($row) => (int) ($row['plan'] ?? 0)) }}</output> шт.
            </x-moonshine::badge>
            <x-moonshine::badge>
                Факт: {{ $releases->contains(fn ($row) => $row->fact !== null) ? $releases->sum('fact').' шт.' : 'нет данных' }}
            </x-moonshine::badge>
        </div>
        <x-moonshine::form.button type="submit" class="btn-primary">
            Сохранить месячный план
        </x-moonshine::form.button>
    </div>
    @if(!$rows)
        <x-moonshine::alert type="default">На этот месяц пока нет плана. Укажите дату выпуска, изделие и количество.</x-moonshine::alert>
    @endif
    <datalist id="fan-models">
        @foreach($models as $model)<option value="{{ $model }}"></option>@endforeach
    </datalist>
    <x-moonshine::table aria-labelledby="fan-plan-heading" class="fan-schedule-table">
        <x-slot:thead>
            <tr>
                <th scope="col">Дата выпуска</th>
                <th scope="col">Изделие</th>
                <th scope="col">План, шт.</th>
                <th scope="col">Факт, шт.</th>
                <th scope="col">Действия</th>
            </tr>
        </x-slot:thead>
        <x-slot:tbody>
            @foreach($rows ?: [[]] as $index => $row)
                @include('moonshine.fan-plan-row', ['release' => $row['release'] ?? null])
            @endforeach
        </x-slot:tbody>
    </x-moonshine::table>
    <template id="fan-plan-new-row">
        @include('moonshine.fan-plan-row', ['index' => 0, 'row' => [], 'release' => null])
    </template>
    <input type="hidden" name="complete" value="1">
    <div class="fan-schedule-toolbar">
        <div class="fan-schedule-controls">
            <x-moonshine::form.button data-add>
                <x-moonshine::icon icon="plus" />
                Добавить выпуск
            </x-moonshine::form.button>
            <span data-limit hidden>Достигнут лимит в 200 строк на месяц.</span>
        </div>
        @if(count($rows) > 5)
            <x-moonshine::form.button type="submit" class="btn-primary">Сохранить месячный план</x-moonshine::form.button>
        @endif
    </div>
</form>

<script>
    (() => {
        const form = document.getElementById('fan-monthly-plan');
        const body = form.querySelector('tbody');
        const template = form.querySelector('template');
        const total = form.querySelector('output');
        const addButton = form.querySelector('[data-add]');
        const limitMessage = form.querySelector('[data-limit]');

        function warnBeforeLeaving(event) {
            event.preventDefault();
            event.returnValue = true;
        }

        function markUnsaved() {
            window.addEventListener('beforeunload', warnBeforeLeaving);
        }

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
            addButton.disabled = full;
            limitMessage.hidden = !full;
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
            if (button.hasAttribute('data-add') || button.hasAttribute('data-repeat')) {
                addRow(button.hasAttribute('data-repeat') ? button.closest('tr') : null);
                markUnsaved();
            }
            if (button.hasAttribute('data-remove')) {
                const nextRow = button.closest('tr').nextElementSibling;
                button.closest('tr').remove();
                if (body.rows.length === 0) {
                    addRow(null);
                } else {
                    updateRows();
                    (nextRow?.querySelector('[data-repeat]') ?? addButton).focus();
                }
                markUnsaved();
            }
        });
        body.addEventListener('input', () => {
            updateTotal();
            markUnsaved();
        });
        form.addEventListener('submit', () => window.removeEventListener('beforeunload', warnBeforeLeaving));
        updateRows();
    })();
</script>
