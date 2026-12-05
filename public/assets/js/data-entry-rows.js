(function (scope) {
    scope.dataEntryRows = function (config) {
        let nextKey = 0;
        const columns = config.columns;
        const copyValues = (row) => Object.fromEntries(columns.map(column => [column, row[column] ?? null]));

        return {
            entryRows: config.rows.map(row => ({ ...copyValues(row), _key: ++nextKey })),
            entryLimit: config.limit,
            entryDraft: {},
            entryEditing: null,
            entryError: '',
            entryReady: false,

            init() {
                this.$nextTick(() => { this.entryReady = true; });
            },

            onChangeField(event) {
                const form = event.target.closest('form');
                if (form) this.showWhenChange(event.target.getAttribute('name'), form.id);
            },

            entryInputs() {
                return [...document.getElementById(config.editorId).querySelectorAll('[data-entry-column]')];
            },

            beginEntryRow(index = null) {
                if (index === null && this.entryRows.length >= this.entryLimit) return false;
                const row = index === null ? (config.defaults ?? {}) : this.entryRows[index];
                if (!row) return false;
                this.entryDraft = copyValues(row);
                this.entryEditing = row._key ?? null;
                this.entryError = '';
                this.$nextTick(() => {
                    const inputs = this.entryInputs();
                    const optional = document.getElementById(config.editorId).querySelector('details[data-entry-optional]');
                    if (optional) {
                        optional.open = inputs.some(input => optional.contains(input)
                            && String(this.entryDraft[input.dataset.entryColumn] ?? '').trim() !== '');
                    }
                    for (const input of inputs) {
                        const value = this.entryDraft[input.dataset.entryColumn] ?? '';
                        if (input.tomselect) {
                            input.tomselect.setValue(String(value), true);
                        } else {
                            input.value = value;
                        }
                    }
                    this.$dispatch('modal_toggled:' + config.modalName);
                    this.$nextTick(() => {
                        const input = this.entryInputs()[0];
                        if (input?.tomselect) input.tomselect.focus();
                        else input?.focus();
                    });
                });
                return true;
            },

            confirmEntryRow() {
                this.entryError = '';
                const values = { ...this.entryDraft };
                for (const input of this.entryInputs()) {
                    if (!input.checkValidity()) {
                        const optional = input.closest('details[data-entry-optional]');
                        if (optional) optional.open = true;
                        this.entryError = input.validationMessage;
                        input.reportValidity();
                        return false;
                    }
                    values[input.dataset.entryColumn] = input.value === '' ? null : input.value;
                }
                if (!columns.some(column => column !== '_row_id' && String(values[column] ?? '').trim() !== '')) {
                    this.entryError = 'Заполните хотя бы одно поле строки.';
                    return false;
                }
                if (this.entryEditing === null) {
                    if (this.entryRows.length >= this.entryLimit) {
                        this.entryError = 'Достигнуто максимальное количество строк.';
                        return false;
                    }
                    const row = { ...copyValues(values), _key: ++nextKey };
                    this.entryRows.push(row);
                    this.entryEditing = row._key;
                } else {
                    const index = this.entryRows.findIndex(row => row._key === this.entryEditing);
                    if (index === -1) return false;
                    this.entryRows.splice(index, 1, { ...copyValues(values), _key: this.entryEditing });
                }
                this.entryDraft = copyValues(values);
                return true;
            },

            removeEntryRow(index) {
                if (index >= 0 && index < this.entryRows.length) this.entryRows.splice(index, 1);
            },

            moveEntryRow(index, offset) {
                const target = index + offset;
                if (index < 0 || index >= this.entryRows.length || target < 0 || target >= this.entryRows.length) return;
                const [row] = this.entryRows.splice(index, 1);
                this.entryRows.splice(target, 0, row);
            },

            entryDisplay(row, column) {
                const value = row[column];
                if (value === null || value === undefined || value === '') return '—';
                return Object.hasOwn(config.labels[column] ?? {}, value) ? config.labels[column][value] : String(value);
            },

            entryInputName(index, column) {
                return config.inputName + '[' + index + '][' + column + ']';
            },
        };
    };
})(globalThis);
