import { mergeCollaborativeEdits } from '../collaboration/61.mjs';
import { formatPresenceParticipant } from './sharing.mjs';

// A textarea edit replaces the interval between a shared prefix and suffix.
// Compare Unicode code points to avoid splitting a surrogate pair at a boundary.
function change(before, after, id) {
    const a = Array.from(before);
    const b = Array.from(after);
    let start = 0;
    let end = 0;
    while (start < a.length && start < b.length && a[start] === b[start]) start++;
    while (end < Math.min(a.length, b.length) - start && a.at(-1 - end) === b.at(-1 - end)) end++;
    return {
        id,
        sessionId: id,
        blockId: 'text',
        type: 'replace',
        baseRevision: 0,
        index: a.slice(0, start).join('').length,
        length: a.slice(start, a.length - end).join('').length,
        text: b.slice(start, b.length - end).join(''),
    };
}

export function reconcileText(base, local, remote) {
    if (local === base || local === remote) return remote;
    if (remote === base) return local;
    const committed = change(base, remote, '1-remote');
    const pending = change(base, local, '2-local');
    // Overlapping replacements require a decision. A disjoint edit or another
    // insertion at the same position can safely be transformed and replayed.
    if (
        committed.length &&
        pending.length &&
        committed.index < pending.index + pending.length &&
        pending.index < committed.index + committed.length
    ) {
        return null;
    }
    const result = mergeCollaborativeEdits({
        baseRevision: 0,
        blocks: [{ id: 'text', text: base }],
        operations: [committed, pending],
    });
    return result.blocks[0].text;
}

// The session owns the optimistic text and retry identity. The WordPress
// controls subscribe to snapshots and send input back through edit().
export function openLiveSession(app, pageId, render) {
    let open = true;
    const url = '/sharing/pages/' + pageId + '/live';
    let snapshot;
    let pending;
    let timer;
    let halted = false;
    let composing = false;
    let inputs = new Map();

    function display(status) {
        render({
            status,
            blocks: (snapshot?.blocks || []).map((block) => ({ ...block, text: inputs.get(block.id) })),
        });
    }

    function edits() {
        return Object.fromEntries(
            (snapshot?.blocks || [])
                .filter((block) => inputs.get(block.id) !== block.text)
                .map((block) => [block.id, inputs.get(block.id)])
        );
    }

    function dirty() {
        return Boolean(pending || Object.keys(edits()).length);
    }

    function reflect(data, sent) {
        if (!snapshot || data.version !== snapshot.version) {
            const next = new Map(data.blocks.map((block) => [block.id, block]));
            const newInputs = new Map(data.blocks.map((block) => [block.id, block.text]));
            for (const block of snapshot?.blocks || []) {
                const text = inputs.get(block.id);
                const acknowledged = data.accepted && sent && Object.hasOwn(sent.changes, block.id);
                const base = acknowledged ? sent.changes[block.id] : block.text;
                const current =
                    next.get(block.id) ||
                    (acknowledged && block.id.startsWith('position-')
                        ? data.blocks.find((item) => item.index === block.index && item.text === base)
                        : null);
                if (!current) {
                    if (text !== base) return false;
                    continue;
                }
                const value = reconcileText(base, text, current.text);
                if (value === null) return false;
                newInputs.set(current.id, value);
            }
            inputs = newInputs;
        }
        snapshot = data;
        return true;
    }

    async function sync() {
        if (!open || halted) return;
        try {
            if (composing || document.hidden) return;
            const changes = edits();
            if (!pending && Object.keys(changes).length) {
                pending = {
                    version: snapshot.version,
                    operation: Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) =>
                        n.toString(16).padStart(2, '0')
                    ).join(''),
                    changes,
                };
            }
            const data = await app.api(url, pending ? { method: 'POST', data: pending } : {});
            if (!open || composing) return;
            if (!reflect(data, pending)) {
                halted = true;
                display(
                    'Another editor changed the same text. Copy your draft before reopening to review the saved version.'
                );
                return;
            }
            pending = null;
            const people = (data.participants || [])
                .filter((p) => Number(p.userId) !== Number(app.config.userId))
                .map((p) => formatPresenceParticipant(p))
                .filter(Boolean);
            display([dirty() ? 'Saving…' : 'Up to date', ...people].join(' — '));
        } catch (error) {
            if (!open) return;
            const code = error?.data?.status || error.status;
            if (code === 401 || code === 403) {
                halted = true;
                snapshot = null;
                pending = null;
                inputs.clear();
                display('You no longer have permission to edit this page.');
            } else if (code >= 400 && code < 500) {
                halted = true;
                display('Could not save this edit. Copy your draft before closing.');
            } else {
                display('Connection interrupted. Retrying…');
            }
        } finally {
            if (open && !halted) timer = window.setTimeout(sync, 1500);
        }
    }
    return {
        ready: sync(),
        dirty,
        compose(value) {
            composing = value;
        },
        edit(id, text) {
            if (!inputs.has(id)) return;
            inputs.set(id, text);
            display(halted ? 'Copy your draft before closing.' : 'Saving…');
        },
        close() {
            open = false;
            window.clearTimeout(timer);
        },
    };
}
