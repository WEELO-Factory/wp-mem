import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

test('#66 Gutenberg receives one distinct class name for each mention format', () => {
    const formats = new Map();
    const wp = {
        element: {}, components: {}, blockEditor: {},
        richText: { registerFormatType: (name, format) => formats.set(name, format.className) },
    };
    const script = readFileSync(new URL('../assets/features/66.js', import.meta.url), 'utf8');
    runInNewContext(script, { window: { wp } });
    for (const kind of ['person', 'page', 'date']) {
        assert.match(formats.get(`wp-mem/mention-${kind}`), /^[a-zA-Z0-9_-]+$/);
    }
    assert.equal(new Set(formats.values()).size, 3);
});

test('#65 core Notes anchor preservation script subscribes cleanly in editor context', () => {
    let subscribed = 0;
    const wp = {
        data: {
            select: () => null,
            dispatch: () => null,
            subscribe: () => {
                subscribed += 1;
                return () => {};
            },
        },
        richText: { create: () => ({ text: '', formats: [] }) },
    };
    const script = readFileSync(new URL('../assets/features/65.js', import.meta.url), 'utf8');
    runInNewContext(script, { window: { wp, setTimeout, clearTimeout } });
    assert.equal(subscribed, 1);
});
