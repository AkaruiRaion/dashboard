<div id="engine-import-history" class="space-y-4">
    @if($imports->isEmpty())
        <p>Пока нет опубликованных загрузок.</p>
    @else
        <x-moonshine::table>
            <x-slot:thead>
                <tr>
                    <th scope="col">Публикация</th><th scope="col">Файл и дата среза</th><th scope="col">Режим</th>
                    <th scope="col">Добавлено</th><th scope="col">Обновлено</th><th scope="col">В архив</th><th scope="col">Без изменений</th>
                </tr>
            </x-slot:thead>
            <x-slot:tbody>
                @foreach($imports as $publication)
                    <tr id="engine-import-{{ $publication->id }}" class="import-publication">
                        <td>{{ $publication->published_at }}
                            <span class="block text-sm">{{ $publication->operator_name ?? '—' }} · редакция реестра {{ $publication->register_revision }}</span>
                        </td>
                        <td>{{ $publication->source_file }}<span class="block text-sm">{{ $publication->snapshot_date ?? '—' }}</span></td>
                        <td>{{ $publication->full ? 'Полная перезапись' : 'Добавление и обновление' }}</td>
                        <td>{{ $publication->counts['added'] }}</td><td>{{ $publication->counts['replaced'] }}</td>
                        <td>{{ $publication->counts['removed'] }}</td><td>{{ $publication->counts['skipped'] }}</td>
                    </tr>
                @endforeach
            </x-slot:tbody>
        </x-moonshine::table>
        @if($imports->hasPages())
            <nav aria-label="Страницы журнала публикаций">
                {!! \MoonShine\Crud\Components\Paginator::make($imports) !!}
            </nav>
        @endif
    @endif
</div>
