<div class="mb-4">
    <p>Документ выдачи регистрируется отдельно. Сообщения об исполнении попадут на дашборд после завершения дневного отчёта.</p>
    <a class="btn btn-primary mt-2" href="{{ $registerUrl }}">Добавить новое АЗ / открыть реестр</a>
    @if ($tasks->isEmpty())
        <p class="mt-2">Для подразделения пока нет сопоставленных заданий на эту дату. Для архивного задания администратор должен указать подразделение в реестре.</p>
    @endif
    @foreach ($tasks->filter(fn ($task) => count($task->positions ?? []) > 0) as $task)
        <details class="mt-2"><summary>Позиции АЗ № {{ $task->number }} от {{ $task->issue_date }}</summary>
            <ol>@foreach ($task->positions as $position)<li>{{ $loop->iteration }}. {{ $position['object'] }}</li>@endforeach</ol>
        </details>
    @endforeach
</div>
