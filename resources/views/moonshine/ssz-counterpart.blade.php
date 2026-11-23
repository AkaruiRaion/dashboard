@if ($isPlanner)
    <details>
        <summary>Свод ПДО · опубликованные данные цехов</summary>
        @if ($rows->isEmpty())
            <p>За отчётные сутки пока нет опубликованных строк ССЗ.</p>
        @else
            <table class="table"><thead><tr><th>Цех</th><th>План</th><th>Факт</th></tr></thead>
                <tbody>@foreach ($rows as $row)
                    <tr><th>{{ $row['unit'] }}</th><td>{{ $row['plan'] ?? '—' }}</td><td>{{ $row['fact'] ?? '—' }}</td></tr>
                @endforeach</tbody>
            </table>
        @endif
    </details>
@else
    @php
        $plans = $rows->whereNotNull('plan');
        $plan = $plans->pluck('plan')->unique()->count() === 1 ? $plans->first()['plan'] : null;
    @endphp
    <div x-data="{ plan: @js($plan), fact: @js($fact), field: @js('entries['.$assignment->id.'][values][fact]'),
            percentage() {
                if (!(this.plan > 0) || this.fact === '' || this.fact == null) return '—';
                const value = Number(this.fact);
                if (value === this.plan) return '100%';
                const ratio = value / this.plan * 100;
                let digits = 2;
                while (digits < 12 && Number(ratio.toFixed(digits)) === 100) digits++;
                if (Number(ratio.toFixed(digits)) === 100) return value < this.plan ? '<100%' : '>100%';
                return ratio.toLocaleString('ru-RU', {maximumFractionDigits: digits}) + '%';
            } }"
         x-on:input.window="if ($event.target.name === field) fact = $event.target.value">
        <p><b>План ПДО</b> {{ $plan ?? '—' }} · <b>Отклонение (факт − план)</b>
            <output x-text="plan != null && fact != null && fact !== '' ? (Number(fact) - plan).toLocaleString('ru-RU',{maximumFractionDigits:4}) : '—'"></output>
            · <b>Выполнение</b> <output x-text="percentage()"></output></p>
        @if ($plans->isEmpty())
            <p>План ПДО за эти сутки ещё не опубликован.</p>
        @else
            <details><summary>План по категориям</summary>
            @foreach ($plans as $source)
                <table class="table"><caption>{{ $source['planAuthor'] }}</caption><thead><tr><th>Категория</th><th>План</th></tr></thead><tbody>
                    @foreach ($source['categories'] as [$label, $value])
                        <tr><th>{{ $label }}</th><td>{{ $value ?? '—' }}</td></tr>
                    @endforeach
                </tbody></table>
            @endforeach
            </details>
        @endif
    </div>
@endif
