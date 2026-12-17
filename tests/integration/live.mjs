import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { openLiveSession, reconcileText } from '../../src/admin/sharing-live.mjs';

// Run on the combined tree with #61. Drive each editor separately without a wall clock.
const { window } = new JSDOM('<body></body>', { pretendToBeVisual: true });
globalThis.window = window;
globalThis.document = window.document;
const ticks = [];
window.setTimeout = (callback) => ticks.push(callback);
window.clearTimeout = () => {};
let version = 1;
let text = 'Plan';
let loseReply = false;
let revoked = false;
const saved = new Set();

async function editor(id) {
    const app = {
        config: { userId: id },
        async api(path, { data } = {}) {
            assert.equal(path, '/sharing/pages/17/live');
            if (revoked) throw { data: { status: 403 } };
            if (data && !saved.has(data.operation) && data.version === version) {
                saved.add(data.operation);
                text = data.changes.note;
                version++;
                if (loseReply) {
                    loseReply = false;
                    throw new Error('Dropped reply');
                }
            }
            return { version, blocks: [{ id: 'note', text }], accepted: data && saved.has(data.operation) };
        },
    };
    let snapshot;
    const session = openLiveSession(app, 17, (data) => {
        snapshot = data;
    });
    await session.ready;
    return {
        set text(text) {
            session.edit('note', text);
        },
        get text() {
            return snapshot.blocks[0]?.text;
        },
    };
}

try {
    const first = await editor(1);
    const second = await editor(2);
    first.text = 'Team Plan';
    second.text = 'Plan 2027';
    await ticks.shift()(); // First editor commits.
    await ticks.shift()(); // Second receives the new snapshot and merges.
    assert.equal(second.text, 'Team Plan 2027');
    await ticks.shift()();
    loseReply = true;
    await ticks.shift()(); // A response gets lost after the save.
    await ticks.shift()();
    await ticks.shift()(); // The second editor retries the same operation.
    assert.equal(first.text, 'Team Plan 2027');
    assert.equal(second.text, 'Team Plan 2027');
    assert.equal(saved.size, 2);
    assert.equal(reconcileText('A', 'AC', 'AB'), 'ABC');
    assert.equal(reconcileText('Draft', 'Blue', 'Red'), null);
    revoked = true;
    await ticks.shift()();
    assert.equal(first.text, undefined);
    console.log('Passed concurrent typing, retry, conflict and revocation checks.');
} finally {
    window.close();
}
