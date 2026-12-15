@php
    $time = static fn (?string $value): string => $value ? \Illuminate\Support\Carbon::parse($value, 'UTC')->timezone('Europe/Moscow')->format('d.m.Y H:i:s') : '—';
@endphp

<div class="import-workflow">
    @if (session('automation_status'))
        <x-moonshine::alert type="success">{{ session('automation_status') }}</x-moonshine::alert>
    @endif
    @if ($errors->any())
        <x-moonshine::alert type="error">{{ $errors->first() }}</x-moonshine::alert>
    @endif
    <div class="automation-summary">
        <div class="automation-queues">
            <table class="table">
                <thead>
                    <tr><th>Очередь</th><th>Ожидают</th><th>Зарезервировано</th><th>Окончательные ошибки</th><th>Макс. ожидание</th></tr>
                </thead>
                <tbody>
                    @foreach ($queues as $queue)
                        <tr>
                            <th scope="row">{{ $queue }}</th>
                            <td>{{ $jobs[$queue]->waiting ?? 0 }}</td>
                            <td>{{ $jobs[$queue]->reserved_count ?? 0 }}</td>
                            <td>{{ $failed[$queue] ?? 0 }}</td>
                            <td>{{ isset($jobs[$queue]->oldest) ? max(0, now()->timestamp - $jobs[$queue]->oldest).' с' : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <a class="btn btn-primary" href="{{ $pageUrl }}">Обновить статусы</a>
    </div>
    <p class="import-help">Время по Москве. Пустая очередь не подтверждает работу воркера. После отключения источника уже зарегистрированные попытки завершатся.</p>
    <div class="automation-grid">
        @foreach ($rows as $code => $row)
            <section class="import-guide" aria-labelledby="source-{{ $code }}">
                <div class="import-actions">
                    <h3 id="source-{{ $code }}">{{ $row['name'] }} · SMB</h3>
                    <x-moonshine::badge :color="$row['color']">{{ $row['label'] }}</x-moonshine::badge>
                    <a class="underline" aria-label="Журнал загрузок · {{ $row['name'] }}" href="{{ url()->query($journalUrl, ['dataset' => $code, 'trigger' => 'automatic']) }}">Журнал</a>
                </div>
                <div>
                    @unless ($row['enabled'])
                        <strong>{{ $row['restriction'] ?? 'Отключён администратором' }}</strong>
                    @endunless
                    <p>{{ $row['message'] }}</p>
                    <p>Последний импорт · {{ $row['publication'] }}
                        @foreach ($row['runs'] as $kind => $id)
                            <a class="underline" href="{{ url()->query($journalUrl, ['run' => $id]) }}">{{ ['gazprom' => 'ГТД', 'operators' => 'Операторы'][$kind] ?? 'Попытка' }} №{{ $id }}</a>
                        @endforeach
                    </p>
                    @if ($row['conflict'])
                        <p>Есть расхождения. Сохранены прежние значения.</p>
                    @endif
                </div>
                <dl class="import-facts">
                    @foreach (['last_checked_at' => 'Проверка', 'last_received_at' => 'Проверенная копия', 'last_synchronized_at' => 'Синхронизация'] as $key => $title)
                        <div><dt>{{ $title }}</dt><dd>{{ $time($row[$key]) }}</dd></div>
                    @endforeach
                </dl>
                <details>
                    <summary>{{ $row['filename'] }} · {{ $row['mode'] }}</summary>
                    <p>Каталог · {{ $row['directory'] }}<br>Период · {{ $row['year'] }}<br>Готовность · {{ $row['ready'] }}</p>
                </details>
                <form method="POST" class="import-actions" action="{{ route('moonshine.import-automation', [$code, 'settings']) }}">
                    @csrf
                    <x-moonshine::form.switcher name="enabled" value="1" :checked="$row['enabled']"
                        :disabled="$row['restriction'] !== null" aria-label="Включить {{ $row['name'] }}" />
                    <label>Интервал, мин
                        <input class="form-input" type="number" name="interval" min="1" max="1440" required value="{{ $row['interval'] }}" @disabled($row['restriction'])>
                    </label>
                    <button class="btn" @disabled($row['restriction'])>Сохранить</button>
                </form>
                <form method="POST" class="import-actions" action="{{ route('moonshine.import-automation', [$code, 'check']) }}">
                    @csrf
                    <button class="btn" @disabled(! $row['enabled'] || $row['busy'])>Проверить источник</button>
                    <button class="btn btn-primary" formaction="{{ route('moonshine.import-automation', [$code, 'import']) }}"
                            @disabled(! $row['enabled'] || $row['busy'] || $row['result'] === 'pending')>Запустить импорт</button>
                    @if (in_array($row['result'], ['failed', 'partial'], true))
                        <button class="btn" formaction="{{ route('moonshine.import-automation', [$code, 'retry']) }}"
                                @disabled(! $row['enabled'] || $row['busy'])>Повторить неуспешный импорт</button>
                    @endif
                </form>
            </section>
        @endforeach
    </div>
</div>
