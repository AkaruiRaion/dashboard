<div class="quality-position-fields">
    @foreach ($required as $name => $field)
        <div @class(['quality-position-part' => $name === 'part'])>{!! $field !!}</div>
    @endforeach
</div>
<x-moonshine::form.hint>Поля со звёздочкой нужны для публикации. Черновик можно сохранить с незаполненными полями.</x-moonshine::form.hint>
<details class="quality-position-more" data-entry-optional>
    <summary>Дополнительные сведения</summary>
    <div class="quality-position-fields">
        @foreach ($optional as $name => $field)
            <div @class(['quality-position-cause' => $name === 'cause'])>{!! $field !!}</div>
        @endforeach
    </div>
</details>
