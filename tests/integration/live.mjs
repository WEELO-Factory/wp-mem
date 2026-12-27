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

    // #472 Regression: composing becoming true while a POST is in flight must not
    // discard the server acknowledgement or orphan `pending` across ack rollover.
    {
        let releaseFirstPost;
        let holdNext = false;
        let composePosts = 0;
        const ackWindow = [];
        let cBlocks = [{ id: 'note', kind: 'p', label: 'Paragraph', text: 'Plan' }];
        let cVersion = 'v0';
        const cTicks = [];
        const origSetTimeout = window.setTimeout;
        window.setTimeout = (cb) => cTicks.push(cb);
        try {
            let cSnap;
            const cSession = openLiveSession(
                {
                    config: { userId: 7 },
                    api(_path, { method, data } = {}) {
                        if (method === 'POST') {
                            composePosts += 1;
                            const op = data.operation;
                            if (!ackWindow.includes(op) && data.version === cVersion) {
                                cBlocks = cBlocks.map((b) =>
                                    Object.hasOwn(data.changes, b.id) ? { ...b, text: data.changes[b.id] } : b
                                );
                                cVersion = `v${composePosts}`;
                                ackWindow.push(op);
                                if (ackWindow.length > 1) ackWindow.shift();
                            }
                            const res = {
                                version: cVersion,
                                revision: composePosts,
                                blocks: cBlocks.map((b) => ({ ...b })),
                                unsupportedBlocks: [],
                                accepted: ackWindow.includes(op),
                            };
                            if (holdNext) {
                                holdNext = false;
                                return new Promise((resolve) => {
                                    releaseFirstPost = () => resolve(res);
                                });
                            }
                            return Promise.resolve(res);
                        }
                        return Promise.resolve({
                            version: cVersion,
                            revision: composePosts,
                            blocks: cBlocks.map((b) => ({ ...b })),
                            unsupportedBlocks: [],
                            accepted: false,
                        });
                    },
                },
                17,
                (snap) => {
                    cSnap = snap;
                }
            );
            await cSession.ready;
            cSession.edit('note', 'Team Plan');
            holdNext = true;
            const inFlight = cTicks.shift()();
            cSession.compose(true);
            cSession.edit('note', 'Team Plan!');
            releaseFirstPost();
            await inFlight;
            // Roll over the 1-entry ack window before composition ends.
            ackWindow.splice(0, ackWindow.length, 'other-user-op');
            cSession.compose(false);
            await cTicks.shift()();
            assert.equal(cBlocks[0].text, 'Team Plan!');
            assert.equal(cSnap.blocks[0].text, 'Team Plan!');
            assert.equal(cSession.dirty(), false);
            cSession.close();
        } finally {
            window.setTimeout = origSetTimeout;
        }
    }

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
