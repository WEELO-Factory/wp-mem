import { diffCollaborativeText, mergeCollaborativeEdits } from '../collaboration/61.mjs';
import { formatPresenceParticipant } from './sharing.mjs';

/**
 * Decide which live collaborative editing path to use for an editable page.
 *
 * - Prefers supported WordPress core collaborative editing (`'native'`) when
 *   active AND the signed-in editor can open the native WordPress block editor.
 * - Falls back to wp-mem's structured live text editor (`'fallback'`) when
 *   WordPress core collaboration is inactive or unavailable, or for page-scoped
 *   guest editors who cannot open wp-admin/post.php.
 * - Returns `'none'` when the user cannot edit or live editing is unavailable.
 *
 * @param {{ nativeCollab?: { active?: boolean, supported?: boolean } | null, canNativeEdit?: boolean, liveEditing?: boolean, hasEditAccess?: boolean } | null | undefined} options
 * @returns {'native' | 'fallback' | 'none'}
 */
export function chooseLiveEditingMode(options) {
    if (!options || typeof options !== 'object' || !options.hasEditAccess) {
        return 'none';
    }
    if (options.nativeCollab?.active && options.canNativeEdit) {
        return 'native';
    }
    return options.liveEditing ? 'fallback' : 'none';
}

/**
 * Format an accessible, unique label for an editable structured live block.
 *
 * Keeps the `'Block N'` prefix expected by presence and editor tests while
 * showing the structured block kind (Paragraph, Heading 2, List item 1, etc.).
 *
 * @param {{ label?: string, kind?: string } | null | undefined} block
 * @param {number} index Zero-based index in the live editable blocks list.
 * @returns {string}
 */
export function formatLiveBlockLabel(block, index) {
    const base = 'Block ' + (index + 1);
    const kindLabel = typeof block?.label === 'string' ? block.label.trim() : '';
    return kindLabel ? `${base} · ${kindLabel}` : base;
}

/**
 * Format a short help caption describing preserved formatting or literal code handling.
 *
 * @param {{ formatted?: boolean, formats?: string[], kind?: string } | null | undefined} block
 * @returns {string | undefined}
 */
export function formatLiveBlockHelp(block) {
    if (!block || typeof block !== 'object') {
        return undefined;
    }
    if (block.formatted && Array.isArray(block.formats) && block.formats.length > 0) {
        return `Formatting preserved: ${block.formats.join(', ')}.`;
    }
    if (block.kind === 'code') {
        return 'Code block — line breaks and symbols save as literal text.';
    }
    return undefined;
}

export function reconcileText(base, local, remote) {
    if (local === base || local === remote) return remote;
    if (remote === base) return local;
    const committed = diffCollaborativeText(base, remote, {
        id: '1-remote',
        sessionId: '1-remote',
        blockId: 'text',
        baseRevision: 0,
    });
    const pending = diffCollaborativeText(base, local, {
        id: '2-local',
        sessionId: '2-local',
        blockId: 'text',
        baseRevision: 0,
    });
    // Overlapping replacements require a decision. Disjoint edits (including
    // edits on opposite sides of inline formatting) or concurrent insertions at
    // the same position can safely be transformed and replayed.
    for (const c of committed) {
        const cLen = c.length || 0;
        if (!cLen) continue;
        for (const p of pending) {
            const pLen = p.length || 0;
            if (!pLen) continue;
            if (c.index < p.index + pLen && p.index < c.index + cLen) {
                return null;
            }
        }
    }
    const result = mergeCollaborativeEdits({
        baseRevision: 0,
        blocks: [{ id: 'text', text: base }],
        operations: [...committed, ...pending],
    });
    return result.blocks[0].text;
}

// The session owns the optimistic text and retry identity. The WordPress
// controls subscribe to snapshots and send input back through edit().
export function openLiveSession(app, pageId, render, options = {}) {
    let open = true;
    const url = '/sharing/pages/' + pageId + '/live';
    const onRevoked = typeof options?.onRevoked === 'function' ? options.onRevoked : null;
    let snapshot;
    let pending;
    let deferredResponse = null;
    let timer;
    let syncing = false;
    let halted = false;
    let composing = false;
    let inputs = new Map();

    function display(status) {
        render({
            status,
            loaded: Boolean(snapshot),
            blocks: (snapshot?.blocks || []).map((block) => ({ ...block, text: inputs.get(block.id) ?? block.text })),
            unsupportedBlocks: Array.isArray(snapshot?.unsupportedBlocks) ? snapshot.unsupportedBlocks : [],
            revision: Number(snapshot?.revision || 0),
            lock: snapshot?.lock || null,
            nativeCollab: snapshot?.nativeCollab || null,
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
        if (!snapshot || data.version !== snapshot.version || (data.accepted && sent)) {
            const nextBlocks = Array.isArray(data.blocks) ? data.blocks : [];
            const next = new Map(nextBlocks.map((block) => [block.id, block]));
            const newInputs = new Map(nextBlocks.map((block) => [block.id, block.text]));
            for (const block of snapshot?.blocks || []) {
                const text = inputs.get(block.id);
                const acknowledged = data.accepted && sent && Object.hasOwn(sent.changes, block.id);
                const base = acknowledged ? sent.changes[block.id] : block.text;
                const current =
                    next.get(block.id) ||
                    (acknowledged && block.id.startsWith('position-')
                        ? nextBlocks.find(
                              (item) =>
                                  item.index === block.index &&
                                  item.kind === block.kind &&
                                  item.text === base
                          )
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

    function applyResponse(data, sent) {
        if (!open || halted) return;
        if (!reflect(data, sent)) {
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
    }

    function flushDeferredResponse() {
        if (!deferredResponse || !open || halted) return;
        const { data, sent } = deferredResponse;
        deferredResponse = null;
        applyResponse(data, sent);
    }

    function scheduleNext(delayMs = 1500) {
        window.clearTimeout(timer);
        if (open && !halted) {
            timer = window.setTimeout(sync, delayMs);
        }
    }

    async function sync() {
        if (!open || halted || syncing) return;
        syncing = true;
        window.clearTimeout(timer);
        try {
            if (composing || document.hidden) return;
            flushDeferredResponse();
            if (halted) return;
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
            const sent = pending;
            const data = await app.api(url, sent ? { method: 'POST', data: sent } : {});
            if (!open) return;
            // Buffer responses received during active IME composition so we neither
            // disrupt the textarea DOM nor discard a server acknowledgement.
            if (composing) {
                deferredResponse = { data, sent };
                return;
            }
            applyResponse(data, sent);
        } catch (error) {
            if (!open) return;
            const code = error?.data?.status || error.status;
            if (code === 401 || code === 403) {
                halted = true;
                snapshot = null;
                pending = null;
                deferredResponse = null;
                inputs.clear();
                display('You no longer have permission to edit this page.');
                onRevoked?.();
            } else if (code >= 400 && code < 500) {
                halted = true;
                display('Could not save this edit. Copy your draft before closing.');
            } else {
                display('Connection interrupted. Retrying…');
            }
        } finally {
            syncing = false;
            scheduleNext(1500);
        }
    }

    const onOnline = () => {
        if (open && !halted) {
            sync();
        }
    };
    window.addEventListener?.('online', onOnline);

    return {
        ready: sync(),
        dirty,
        compose(value) {
            composing = Boolean(value);
            if (!composing) {
                flushDeferredResponse();
            }
        },
        edit(id, text) {
            if (!inputs.has(id)) return;
            inputs.set(id, text);
            display(halted ? 'Copy your draft before closing.' : 'Saving…');
        },
        close() {
            open = false;
            deferredResponse = null;
            window.clearTimeout(timer);
            window.removeEventListener?.('online', onOnline);
        },
    };
}
