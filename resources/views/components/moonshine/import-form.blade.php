@props([
    'id',
    'action',
    'templateUrl',
    'unit',
    'submitLabel' => 'Загрузить и опубликовать',
    'historyUrl' => null,
    'maxMib' => 8,
    'errorBag' => $errors->getBag('default'),
])

<div {{ $attributes->class('import-workspace') }}>
    <aside class="import-guide" aria-labelledby="{{ $id }}-guide">
        <h3 id="{{ $id }}-guide">Подготовка книги</h3>
        <p>{{ $slot }}</p>
        <dl class="import-facts">
            <div><dt>Единица загрузки</dt><dd>{{ $unit }}</dd></div>
            <div><dt>Формат файла</dt><dd>XLSX · до {{ $maxMib }} МиБ</dd></div>
        </dl>
        @isset($details)
            {{ $details }}
        @endisset
        <div class="import-actions">
            @isset($template)
                {{ $template }}
            @else
                <a class="btn" href="{{ $templateUrl }}">
                    <x-moonshine::icon icon="arrow-down-tray" />
                    Скачать шаблон XLSX
                </a>
            @endisset
            @if ($historyUrl)
                <a class="btn" href="{{ $historyUrl }}">
                    <x-moonshine::icon icon="clipboard-document-list" />
                    История раздела
                </a>
            @endif
            {{ $links ?? '' }}
        </div>
    </aside>

    <div class="import-workflow">
        {{ $context ?? '' }}
        <form action="{{ $action }}" method="POST" enctype="multipart/form-data" class="import-form" data-register-import>
            @csrf
            {{ $hiddenFields ?? '' }}
            @isset($parameters)
                <fieldset class="import-parameters">
                    <legend>Параметры импорта</legend>
                    {{ $parameters }}
                </fieldset>
            @endisset
            @php($fileErrors = $errorBag->get('workbook'))
            <div class="import-file">
                <label class="form-label" for="{{ $id }}-workbook">Книга для загрузки</label>
                <p id="{{ $id }}-file-help" class="import-help">Формат XLSX, до {{ $maxMib }} МиБ.</p>
                <input class="form-input" id="{{ $id }}-workbook" name="workbook" type="file" accept=".xlsx" required
                    aria-describedby="{{ $id }}-file-help {{ $id }}-file-errors" @if ($fileErrors) aria-invalid="true" @endif>
                <ul class="import-errors" id="{{ $id }}-file-errors" data-upload-file-errors role="alert" @if (!$fileErrors) hidden @endif>
                    @foreach ($fileErrors as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
            <x-moonshine.import-feedback :messages="\Illuminate\Support\Arr::flatten(\Illuminate\Support\Arr::except($errorBag->messages(), 'workbook'))" />
            <div class="import-actions">
                <button class="btn btn-primary" type="submit">
                    <x-moonshine::icon icon="document-arrow-up" />
                    {{ $submitLabel }}
                </button>
            </div>
        </form>
    </div>
</div>

@once('register-import-js')
    @vite('resources/js/register-import.js')
@endonce
