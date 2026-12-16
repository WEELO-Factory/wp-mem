import { mergeCollaborativeEdits } from '../collaboration/61.mjs';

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

export async function openLiveSession(app, pageId, cursor) {
    const dialog = document.createElement('dialog');
    dialog.className = 'wm-live-dialog';
    const make = (name, text) => {
        const node = document.createElement(name);
        node.textContent = text;
        dialog.append(node);
        return node;
    };
    make('h2', 'Edit together');
    make('p', 'Changes save automatically. Use the block editor for formatting and other blocks.');
    const status = make('p', 'Connecting…');
    status.setAttribute('role', 'status');
    const list = make('div', '');
    const done = make('button', 'Done');
    done.className = 'wm-button';
    app.root.append(dialog);
    dialog.showModal();
    const url = '/sharing/pages/' + pageId + '/live';
    let snapshot;
    let pending;
    let timer;
    let halted = false;
    let composing = false;
    const inputs = new Map();

    function edits() {
        return Object.fromEntries(
            (snapshot?.blocks || [])
                .filter((block) => inputs.get(block.id)?.value !== block.text)
                .map((block) => [block.id, inputs.get(block.id).value]),
        );
    }
    function dirty() {
        return Boolean(pending || Object.keys(edits()).length);
    }
    function leave() {
        return !dialog.open || !dirty() || window.confirm('Close and discard any unsaved text?');
    }
    function unload(event) {
        if (dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    }
    const unguard = app.guard(leave);
    const off = app.on('route', () => dialog.close());
    window.addEventListener('beforeunload', unload);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        done.click();
    });
    dialog.addEventListener('close', () => {
        window.clearTimeout(timer);
        unguard();
        off();
        window.removeEventListener('beforeunload', unload);
        dialog.remove();
        cursor('', '');
    });
    done.onclick = () => {
        if (!leave()) return;
        dialog.close();
        app.go('read', pageId);
    };

    function populate(data) {
        inputs.clear();
        list.replaceChildren();
        if (!data.blocks.length) {
            list.textContent =
                'Add a plain paragraph or heading in the block editor to start editing together.';
        }
        for (const [index, block] of data.blocks.entries()) {
            const input = document.createElement('textarea');
            input.setAttribute('aria-label', 'Block ' + (index + 1));
            input.rows = Math.min(12, Math.max(2, Math.ceil(block.text.length / 65)));
            input.value = block.text;
            input.onfocus = () => cursor(block.id, 'Block ' + (index + 1));
            input.oninput = () => {
                if (!halted) status.textContent = 'Saving…';
            };
            input.oncompositionstart = () => {
                composing = true;
            };
            input.oncompositionend = () => {
                composing = false;
            };
            inputs.set(block.id, input);
            list.append(input);
        }
    }

    function reflect(data, sent) {
        if (!snapshot) populate(data);
        else if (data.version !== snapshot.version) {
            const next = new Map(data.blocks.map((block) => [block.id, block]));
            const newInputs = new Map();
            for (const block of snapshot.blocks) {
                const input = inputs.get(block.id);
                const acknowledged = data.accepted && sent && Object.hasOwn(sent.changes, block.id);
                const base = acknowledged ? sent.changes[block.id] : block.text;
                const current =
                    next.get(block.id) ||
                    (acknowledged && block.id.startsWith('position-')
                        ? data.blocks.find((item) => item.index === block.index && item.text === base)
                        : null);
                if (!current) {
                    if (input.value !== base) return false;
                    continue;
                }
                const value = reconcileText(base, input.value, current.text);
                if (value === null) return false;
                newInputs.set(current.id, { input, value });
            }
            const changedStructure =
                data.blocks.length !== inputs.size ||
                data.blocks.some((block, index) => newInputs.get(block.id)?.input !== list.children[index]);
            if (changedStructure) {
                populate(data);
                for (const [id, { value }] of newInputs) inputs.get(id).value = value;
            } else {
                inputs.clear();
                for (const [id, { input, value }] of newInputs) {
                    if (input.value !== value) {
                        const at = input.selectionStart;
                        const delta = value.length - input.value.length;
                        input.value = value;
                        input.setSelectionRange(Math.max(0, at + delta), Math.max(0, at + delta));
                    }
                    inputs.set(id, input);
                }
            }
        }
        snapshot = data;
        return true;
    }

    async function sync() {
        if (!dialog.open || halted) return;
        try {
            if (composing || document.hidden) return;
            const changes = edits();
            if (!pending && Object.keys(changes).length) {
                pending = {
                    version: snapshot.version,
                    operation: Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) =>
                        n.toString(16).padStart(2, '0'),
                    ).join(''),
                    changes,
                };
            }
            const data = await app.api(url, pending ? { method: 'POST', data: pending } : {});
            if (!dialog.open || composing) return;
            if (!reflect(data, pending)) {
                halted = true;
                status.textContent =
                    'Another editor changed the same text. Copy your draft before reopening to review the saved version.';
                return;
            }
            pending = null;
            const people = (data.participants || [])
                .filter((p) => Number(p.userId) !== Number(app.config.userId))
                .map((p) => [p.name, p.blockLabel].filter(Boolean).join(' · '));
            status.textContent = [dirty() ? 'Saving…' : 'Up to date', ...people].join(' — ');
        } catch (error) {
            const code = error?.data?.status || error.status;
            if (code === 401 || code === 403) {
                halted = true;
                snapshot = null;
                pending = null;
                list.replaceChildren();
                status.textContent = 'You no longer have permission to edit this page.';
            } else if (code >= 400 && code < 500) {
                halted = true;
                status.textContent = 'Could not save this edit. Copy your draft before closing.';
            } else {
                status.textContent = 'Connection interrupted. Retrying…';
            }
        } finally {
            if (dialog.open && !halted) timer = window.setTimeout(sync, 1500);
        }
    }
    await sync();
}
