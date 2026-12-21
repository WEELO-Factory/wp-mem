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
let blocks = [
    { id: 'note', kind: 'p', label: 'Paragraph', text: 'Plan with bold word', formatted: true, formats: ['bold'] },
    { id: 'list/item-0', kind: 'li', label: 'List item 1', text: 'First item', formatted: false, formats: [] },
    { id: 'list/item-1', kind: 'li', label: 'List item 2', text: 'Second item', formatted: false, formats: [] },
];
const unsupportedBlocks = [{ index: 2, blockName: 'core/table', label: 'Table', reason: 'Tables stay unchanged here.' }];
let loseReply = false;
let revoked = false;
let revokedNotified = 0;
const saved = new Set();

async function editor(id) {
    const app = {
        config: { userId: id },
        async api(path, { data } = {}) {
            assert.equal(path, '/sharing/pages/17/live');
            if (revoked) throw { data: { status: 403 } };
            if (data && !saved.has(data.operation) && data.version === version) {
                saved.add(data.operation);
                blocks = blocks.map((b) => (Object.hasOwn(data.changes, b.id) ? { ...b, text: data.changes[b.id] } : b));
                version++;
                if (loseReply) {
                    loseReply = false;
                    throw new Error('Dropped reply');
                }
            }
            return {
                version,
                revision: version,
                blocks: blocks.map((b) => ({ ...b })),
                unsupportedBlocks,
                accepted: Boolean(data && saved.has(data.operation)),
            };
        },
    };
    let snapshot;
    const session = openLiveSession(
        app,
        17,
        (data) => {
            snapshot = data;
        },
        {
            onRevoked() {
                revokedNotified += 1;
            },
        }
    );
    await session.ready;
    return {
        edit(blockId, nextText) {
            session.edit(blockId, nextText);
        },
        text(blockId) {
            return snapshot.blocks.find((b) => b.id === blockId)?.text;
        },
        get snapshot() {
            return snapshot;
        },
        close() {
            session.close();
        },
    };
}

try {
    const first = await editor(1);
    const second = await editor(2);
    assert.equal(first.snapshot.unsupportedBlocks.length, 1);
    assert.equal(first.snapshot.unsupportedBlocks[0].label, 'Table');

    // Concurrent edits on opposite sides of a formatted paragraph + independent list items.
    first.edit('note', 'Team Plan with bold word');
    first.edit('list/item-0', 'First item by Maya');
    second.edit('note', 'Plan with bold word 2027');
    second.edit('list/item-1', 'Second item by Devon');

    await ticks.shift()(); // First editor commits.
    await ticks.shift()(); // Second receives new snapshot and merges around bold word + list items.
    assert.equal(second.text('note'), 'Team Plan with bold word 2027');
    assert.equal(second.text('list/item-0'), 'First item by Maya');
    assert.equal(second.text('list/item-1'), 'Second item by Devon');

    await ticks.shift()();
    loseReply = true;
    await ticks.shift()(); // A response gets lost after the save.
    await ticks.shift()();
    await ticks.shift()(); // The second editor retries the same operation idempotently.
    assert.equal(first.text('note'), 'Team Plan with bold word 2027');
    assert.equal(second.text('note'), 'Team Plan with bold word 2027');
    assert.equal(first.text('list/item-0'), 'First item by Maya');
    assert.equal(first.text('list/item-1'), 'Second item by Devon');
    assert.equal(saved.size, 2);

    assert.equal(reconcileText('A', 'AC', 'AB'), 'ABC');
    assert.equal(reconcileText('Draft', 'Blue', 'Red'), null);

    revoked = true;
    await ticks.shift()();
    assert.equal(first.text('note'), undefined);
    assert.equal(revokedNotified, 1);
    first.close();
    second.close();
    console.log('Passed concurrent typing, structured list items, retry, conflict and revocation checks.');
} finally {
    window.close();
}
