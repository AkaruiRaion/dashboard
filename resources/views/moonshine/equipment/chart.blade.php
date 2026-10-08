<div data-equipment-statistics>
    <p class="text-sm opacity-70">Только подразделения с заполненными данными с обеих сторон: {{ $charts['compared'] }}. Расхождения разных подразделений могут компенсироваться в итогах — проверяйте таблицу сверки.</p>
    <div data-equipment-chart role="img" aria-label="Сравнение общего количества, ремонта и простоя по двум источникам" style="min-height: 320px"></div>
    <div data-equipment-chart-error hidden><x-moonshine::alert>График недоступен. Показатели приведены в таблицах выше.</x-moonshine::alert></div>
    <script type="application/json" data-equipment-data>{!! \Illuminate\Support\Js::encode($charts) !!}</script>
</div>
