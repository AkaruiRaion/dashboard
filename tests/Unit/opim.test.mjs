import { test } from 'node:test';
import assert from 'node:assert/strict';
import { defaultPanel, planParts, timing } from '../../resources/js/Components/Dashboard/opimValues.js';
import { createOpimAnalysis } from '../../resources/js/Components/Dashboard/opimAnalysis.js';

test('Monthly deadlines use the register year and allow the entire month', () => {
    const row = { reportYear: 2028, plan: 'февраль', fact: '29.02.2028' };
    assert.equal(planParts('февраль'), null);
    assert.equal(timing(row).code, 'onTime');
    assert.equal(timing({...row, fact:'01.03.2028'}).code, 'late');
    assert.equal(timing({...row, plan:'март 2028'}).code, 'early');
    assert.equal(timing({...row, plan:'28.02.2028'}).code, 'late');
    assert.equal(timing({...row, fact:''}).label, '—');
});

test('A standalone operator register retains its own analytics and currency filter', () => {
    const rows = ['RUB','USD'].map(currency => ({ currency, reportYear:2028, plan:'февраль', fact:'01.03.2028' }));
    const state = {active:0, panels:[{...defaultPanel(), currency:'USD'}]};
    const analysis = createOpimAnalysis([{kind:'operators', reportYear:2028, rows}], state);
    assert.ok(analysis.dimsFor(0).includes('subject'));
    assert.ok(!analysis.dimsFor(0).includes('principal'));
    assert.deepEqual(analysis.years(0), [2028]);
    assert.deepEqual(analysis.rowsFor(0), [rows[1]]);
    assert.equal(analysis.comparisonModel(0).groups[0].month, '2028-02');
});
