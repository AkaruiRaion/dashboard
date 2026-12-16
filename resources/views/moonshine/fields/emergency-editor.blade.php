<div data-task-editor class="space-elements">
    <h3>Основная информация</h3>
    <div class="grid gap-3 sm:grid-cols-2">
        @foreach ($required as $name => $field)
            <div @class(['sm:col-span-2' => in_array($name, ['reason', 'description'], true)])>{!! $field !!}</div>
        @endforeach
    </div>
    <x-moonshine::form.hint>Поля со звёздочкой нужны для публикации. Черновик можно сохранить с незаполненными полями.</x-moonshine::form.hint>
    <details data-entry-optional>
        <summary class="cursor-pointer font-semibold">Дополнительная информация</summary>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            @foreach ($optional as $name => $field)
                <div @class(['sm:col-span-2' => in_array($name, ['alternative_review', 'completion_report'], true)])>
                    {!! $field !!}
                    @if ($name === 'executor_name')
                        {!! $copyOwner !!}
                    @endif
                </div>
            @endforeach
        </div>
    </details>
</div>
