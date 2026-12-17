import assert from 'node:assert/strict';
import test from 'node:test';
import { heat, percent, ratioColor, sszHeat, sszPercent, sszRatioColor } from '../../resources/js/Components/Dashboard/attendanceNumbers.js';
import { linkSources, matrixGroups, ratio } from '../../resources/js/Components/Dashboard/sszMatrix.js';

test('ССЗ distinguishes explicit zero from undefined completion', () => {
    for (const [plan, fact, expectedRatio, expectedText] of [
        [0, 0, 1, '100%'],
        ['0', '0', 1, '100%'],
        [5, 5, 1, '100%'],
        [5, 4, 0.8, '80%'],
        [5, 6, 1.2, '120%'],
        [5, 0, 0, '0%'],
        [0, 5, null, '—'],
        [0, null, null, '—'],
        [null, 0, null, '—'],
        [null, null, null, '—'],
    ]) {
        assert.equal(ratio({ plan, fact }), expectedRatio);
        assert.equal(sszPercent(fact, plan), expectedText);
    }

    assert.equal(sszHeat(0, 0), 'var(--ssz-green-soft)');
    assert.equal(sszRatioColor(0, 0), 'var(--ssz-green)');
    assert.equal(sszHeat(5, 0), 'var(--panel-soft)');
    assert.equal(sszRatioColor(5, 0), 'var(--muted)');
    assert.equal(percent(0, 0), '—');
    assert.equal(heat(0, 0), 'var(--panel-soft)');
    assert.equal(ratioColor(0, 0), 'var(--muted)');
});

test('category and unit matrices keep explicit zero pairs', () => {
    const row = { date: '2027-01-07', unit: 'Цех 1', plan: 0, fact: 0 };
    const cells = linkSources([row], [{ ...row, categories: [['Изготовление', 0, 0]] }]);

    for (const byCategory of [false, true]) {
        const [group] = matrixGroups(cells, byCategory);
        assert.equal(ratio(group), 1);
        assert.equal(ratio(group.dates.get(row.date)), 1);
        assert.equal(group.dates.get(row.date).below, false);
    }
});
