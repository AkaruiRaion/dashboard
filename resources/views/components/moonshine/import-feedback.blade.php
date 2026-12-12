@props(['messages' => []])

<div class="import-progress" data-upload-progress hidden>
    <div class="import-progress-heading">
        <span class="import-spinner" data-upload-spinner aria-hidden="true"></span>
        <p data-upload-status role="status"></p>
        <span class="import-percent" data-upload-percent aria-hidden="true"></span>
    </div>
    <progress aria-label="Передача книги" max="100" hidden></progress>
</div>
<div class="import-error-summary alert alert-error" data-upload-errors role="alert" tabindex="-1" @if (!$messages) hidden @endif>
    <ul>
        @foreach ($messages as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
</div>
