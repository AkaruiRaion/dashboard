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
    <p class="import-help">Время по Москве. Пустая очередь не подтверждает работу воркера. После отключения SMB-источника уже зарегистрированные попытки импорта завершатся.</p>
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
        @php
            $code = \App\Services\Dashboard\QualityMssqlSync::SOURCE;
            $sync = $quality['sync'];
            $snapshot = $quality['snapshot'];
            $run = $quality['run'];
            $blocked = ! $quality['enabled'] || $quality['busy'];
            [$label, $color] = match (true) {
                ! $quality['enabled'] => ['Отключён', 'gray'],
                $quality['busy'] => ['В работе', 'info'],
                $run?->status === 'failed' => ['Ошибка', 'error'],
                $run?->status === 'partial' => ['Требует сверки', 'warning'],
                $run?->status === 'succeeded' => ['Завершено', 'success'],
                default => ['Ожидает запуска', 'info'],
            };
        @endphp
        <section class="import-guide" aria-labelledby="source-{{ $code }}">
            <div class="import-actions">
                <h3 id="source-{{ $code }}">Качество — MSSQL</h3>
                <x-moonshine::badge :color="$color">{{ $label }}</x-moonshine::badge>
                <a class="underline" href="{{ url()->query($journalUrl, ['dataset' => 'quality']) }}">Журнал</a>
            </div>
            @unless ($quality['enabled'])
                <strong>{{ $quality['restriction'] ?? 'Отключён администратором' }}</strong>
            @endunless
            <p>{{ $quality['message'] }}
                @if ($run)
                    <a class="underline" href="{{ url()->query($journalUrl, ['run' => $run->id]) }}">Попытка №{{ $run->id }}</a>
                @endif
            </p>
            <dl class="import-facts">
                <div><dt>Проверка</dt><dd>{{ $time($quality['last_checked_at']) }}</dd></div>
                <div><dt>Успешная синхронизация</dt><dd>{{ $time($quality['last_synchronized_at']) }}</dd></div>
                <div><dt>Период последней выгрузки</dt><dd>{{ $snapshot ? $snapshot->period_from.' – '.$snapshot->period_to : '—' }}</dd></div>
            </dl>
            @if ($sync && $sync->id !== $run?->id)
                <a class="underline" href="{{ url()->query($journalUrl, ['run' => $sync->id]) }}">Последняя синхронизация №{{ $sync->id }}</a>
            @endif
            <form method="POST" class="import-actions" action="{{ route('moonshine.import-automation', [$code, 'settings']) }}">
                @csrf
                <x-moonshine::form.switcher name="enabled" value="1" :checked="$quality['enabled']"
                    :disabled="$quality['restriction'] !== null" aria-label="Включить качество MSSQL" />
                <label>Ежедневно, МСК
                    <input class="form-input" type="time" name="daily_time" required value="{{ $quality['time'] }}" @disabled($quality['restriction'])>
                </label>
                <button class="btn" @disabled($quality['restriction'])>Сохранить</button>
            </form>
            <form method="POST" class="import-actions" action="{{ route('moonshine.import-automation', [$code, 'import']) }}">
                @csrf
                <label>С <input class="form-input" type="date" name="from" required value="{{ old('from', $quality['from']) }}" @disabled($blocked)></label>
                <label>По <input class="form-input" type="date" name="to" required value="{{ old('to', $quality['to']) }}" @disabled($blocked)></label>
                <button class="btn btn-primary" @disabled($blocked)>Синхронизировать</button>
                <button class="btn" formaction="{{ route('moonshine.import-automation', [$code, 'check']) }}" @disabled($blocked)>Проверить подключение</button>
            </form>
            @if (in_array($sync?->status, ['failed', 'partial'], true))
                <form method="POST" action="{{ route('moonshine.import-automation', [$code, 'retry']) }}">
                    @csrf
                    <button class="btn" @disabled($blocked)>Повторить за тот же период</button>
                </form>
            @endif
        </section>
    </div>
</div>
