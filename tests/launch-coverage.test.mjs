import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { catalog, groups } from '../scripts/parity/model.mjs';
import { launchFeatures } from './launch.mjs';

test('every launch setting maps to a distinct issue outside the must-have roadmap', () => {
    const entries = [...catalog(readFileSync(new URL('../FEATURES.md', import.meta.url), 'utf8')).values()];
    const settings = entries.filter(row => row.group === groups[2] && row.launch);
    const features = launchFeatures(() => false);
    assert.deepEqual(features.map(row => row.id).sort(), settings.map(row => row.id).sort());
    assert.ok(features.every(({ issue }) => Number.isSafeInteger(issue) && issue > 76));
    assert.equal(new Set(features.map(row => row.issue)).size, settings.length);
});

test('a launch feature can land independently with all three suites', () => {
    const active = launchFeatures(path => path.includes('launch-347.')).filter(row => row.active);
    assert.deepEqual(active, [{ issue: 347, id: '001', active: true }]);
});

test('a missing unit, browser or ability suite fails coverage for that issue', () => {
    for (const file of ['launch-347.test.mjs', 'e2e/launch-347.spec.mjs', 'abilities/launch-347.php']) {
        assert.throws(() => launchFeatures(path => path !== file),
            error => error instanceof Error && error.message === 'Missing tests for #347: ' + file);
    }
});
