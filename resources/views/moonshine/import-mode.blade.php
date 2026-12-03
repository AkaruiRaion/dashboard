<label>При совпадении записей
    <select class="form-select" name="mode" required>
        <option value="skip" @selected(old('mode', 'skip') === 'skip')>Пропускать существующие</option>
        <option value="replace" @selected(old('mode') === 'replace')>Заменять существующие</option>
    </select>
</label>
