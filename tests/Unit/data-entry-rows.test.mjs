import { afterEach, beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';

const selectEvents = new EventTarget();
globalThis.document = selectEvents;
await import('../../public/assets/js/data-entry-rows.js');
delete globalThis.document;

const editors = new Map();
beforeEach(() => {
    globalThis.document = {getElementById: id => editors.get(id)};
});
afterEach(() => {
    editors.clear();
    delete globalThis.document;
});

function editor(rows = [], limit = 200, inputName = 'entries[10][rows][packages]') {
    const state = globalThis.dataEntryRows({
        rows, limit, inputName, columns: ['_row_id', 'project', 'plan', 'state'],
        labels: {state: {'1': 'В работе'}}, modalName: inputName, editorId: inputName,
    });
    const inputs = ['project', 'plan', 'state'].map(column => ({
        dataset: {entryColumn: column}, value: '', valid: true,
        checkValidity() { return this.valid; },
        validationMessage: 'Некорректное значение',
        reportValidity() { this.reported = true; },
        closest(selector) { return selector === 'details[data-entry-optional]' && optional.contains(this) ? optional : null; },
        focus() {},
    }));
    const optional = {open: false, contains: input => input === inputs[1]};
    editors.set(inputName, {
        querySelectorAll: selector => selector === '[data-entry-column]' ? inputs : [],
        querySelector: selector => selector === 'details[data-entry-optional]' ? optional : null,
    });
    state.$nextTick = callback => callback();
    state.events = [];
    state.$dispatch = event => state.events.push(event);
    return {state, inputs, optional};
}

test('opening and cancelling creation do not insert a row; confirmation inserts once', () => {
    const {state, inputs} = editor();
    state.beginEntryRow();
    inputs[0].value = 'Не подтверждено';
    assert.equal(state.entryRows.length, 0);
    state.beginEntryRow();
    assert.equal(inputs[0].value, '');
    inputs[0].value = 'КС-1';
    inputs[1].value = '0';
    assert.equal(state.confirmEntryRow(), true);
    assert.equal(state.confirmEntryRow(), true);
    assert.equal(state.entryRows.length, 1);
    assert.equal(state.entryRows[0].project, 'КС-1');
    assert.equal(state.entryRows[0].plan, '0');
    assert.equal(state.entryRows[0]._row_id, null);
    assert.equal(state.events[0], 'modal_toggled:entries[10][rows][packages]');
});

test('the form stays protected until the editor and its hidden row inputs have initialized', () => {
    const {state} = editor([{_row_id: 7, project: 'Сохранённый'}]);
    let afterRender;
    state.$nextTick = callback => { afterRender = callback; };
    state.init();
    assert.equal(state.entryReady, false);
    afterRender();
    assert.equal(state.entryReady, true);
});

test('editing is isolated until confirmed and keeps the database row id', () => {
    const {state, inputs} = editor([{_row_id: 17, project: 'Исходный', plan: '12.345'}]);
    state.beginEntryRow(0);
    inputs[0].value = 'Отменённый';
    assert.equal(state.entryRows[0].project, 'Исходный');
    state.beginEntryRow(0);
    assert.equal(inputs[0].value, 'Исходный');
    assert.equal(inputs[1].value, '12.345');
    inputs[0].value = 'Изменённый';
    assert.equal(state.confirmEntryRow(), true);
    assert.equal(state.entryRows.length, 1);
    assert.equal(state.entryRows[0]._row_id, 17);
    assert.equal(state.entryRows[0].project, 'Изменённый');
});

test('empty and invalid input cannot be confirmed', () => {
    const {state, inputs, optional} = editor();
    state.beginEntryRow();
    assert.equal(optional.open, false);
    assert.equal(state.confirmEntryRow(), false);
    assert.equal(state.entryRows.length, 0);
    inputs[1].value = '-1';
    inputs[1].valid = false;
    assert.equal(state.confirmEntryRow(), false);
    assert.equal(state.entryRows.length, 0);
    assert.equal(inputs[1].reported, true);
    assert.equal(optional.open, true);
});

test('the row limit blocks additions but allows editing and adding after deletion', () => {
    const {state, inputs} = editor([{_row_id: 5, project: 'Остаток'}], 1);
    assert.equal(state.beginEntryRow(), false);
    assert.equal(state.beginEntryRow(0), true);
    inputs[0].value = 'Новый остаток';
    assert.equal(state.confirmEntryRow(), true);
    state.removeEntryRow(0);
    assert.equal(state.beginEntryRow(), true);
    inputs[0].value = 'Новая строка';
    assert.equal(state.confirmEntryRow(), true);
    assert.equal(state.entryRows[0]._row_id, null);
});

test('deletion and reordering preserve row identities and submit names for their form only', () => {
    const {state} = editor([{_row_id: 1}, {_row_id: 2}, {_row_id: 3}]);
    state.moveEntryRow(2, -1);
    state.removeEntryRow(0);
    assert.deepEqual(state.entryRows.map(row => row._row_id), [3, 2]);
    assert.equal(new Set(state.entryRows.map(row => row._key)).size, 2);
    assert.equal(state.entryInputName(0, '_row_id'), 'entries[10][rows][packages][0][_row_id]');
    const other = editor([], 200, 'entries[11][rows][engines]').state;
    assert.equal(other.entryRows.length, 0);
    assert.equal(other.entryInputName(0, 'project'), 'entries[11][rows][engines][0][project]');
});

test('selects show labels, preserve zero and populate the MoonShine select widget on editing', () => {
    const {state, inputs} = editor([{state: 1, plan: 0}]);
    inputs[2].tomselect = {setValue(value) { inputs[2].value = value; }};
    state.beginEntryRow(0);
    assert.equal(inputs[2].value, '1');
    assert.equal(state.entryDisplay(state.entryRows[0], 'state'), 'В работе');
    assert.equal(state.entryDisplay(state.entryRows[0], 'plan'), '0');
    assert.equal(state.entryDisplay(state.entryRows[0], 'project'), '—');
});

test('the fan release select renders tags and links the label to the visible search input', async () => {
    const plugins = new Map();
    selectEvents.dispatchEvent(new CustomEvent('moonshine:select_init', {
        detail: {createPlugin: (name, plugin) => plugins.set(name, plugin)},
    }));

    const label = {htmlFor: 'original-select'};
    const searchAttributes = new Map();
    const listAttributes = new Map();
    const widgetEvents = new Map();
    const widget = {
        input: {closest: () => ({querySelector: () => label})},
        focus_node: {id: 'original-select-ts-control', setAttribute: searchAttributes.set.bind(searchAttributes)},
        dropdown_content: {setAttribute: listAttributes.set.bind(listAttributes)},
        settings: {render: {option: data => data.label, item: data => data.label}},
        on: (name, callback) => widgetEvents.set(name, callback),
    };
    plugins.get('fan_release_tags').call(widget);

    const release = {releaseDate: '20.11.2026', releaseModel: 'А<1', releaseSummary: 'План: 5 шт. · Факт: 2 шт.'};
    const escape = value => value.replaceAll('<', '&lt;');
    const option = widget.settings.render.option(release, escape);
    assert.match(option, /class="badge">20\.11\.2026<\/span>/);
    assert.match(option, /class="badge badge-primary">А&lt;1<\/span>/);
    assert.match(option, /План: 5 шт\. · Факт: 2 шт\./);
    assert.equal(widget.settings.render.item(release, escape), option);
    assert.equal(widget.settings.render.option({label: 'Выберите дату и изделие'}, escape), 'Выберите дату и изделие');

    widgetEvents.get('initialize')();
    await Promise.resolve();
    assert.equal(label.htmlFor, widget.focus_node.id);
    assert.equal(searchAttributes.get('aria-labelledby'), label.id);
    assert.equal(listAttributes.get('aria-labelledby'), label.id);
});

test('task preview formats dates without changing stored values or literal zero', () => {
    const {state} = editor();
    const row = {issue_date: '2026-04-03', due_date: '2026-05-01', monthly_plan: 0};
    assert.equal(state.entryDisplay(row, 'issue_date'), '03.04.2026');
    assert.equal(state.entryDisplay(row, 'due_date'), '01.05.2026');
    assert.equal(state.entryDisplay(row, 'monthly_plan'), '0');
    assert.equal(row.issue_date, '2026-04-03');
});
