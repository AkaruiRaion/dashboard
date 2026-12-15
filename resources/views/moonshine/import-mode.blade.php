<div class="import-field">
    <label class="form-label" for="register-import-mode">При совпадении записей</label>
    <select class="form-select" id="register-import-mode" name="mode" aria-describedby="register-import-mode-help" required>
        <option value="skip" @selected(old('mode', $selectedMode ?? 'skip') === 'skip')>Сохранить прежние данные</option>
        <option value="replace" @selected(old('mode', $selectedMode ?? 'skip') === 'replace')>Обновить совпадения</option>
    </select>
    <dl id="register-import-mode-help" class="import-mode-help">
        <div><dt>Сохранить</dt><dd>{{ $skip }}</dd></div>
        <div><dt>Обновить</dt><dd>{{ $replace }}</dd></div>
    </dl>
</div>
