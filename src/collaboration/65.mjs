import { resolveQuoteAnchor } from './64.mjs';

const EDITORIAL_ROLES = new Set(['editor', 'administrator', 'admin']);

function canManageThreadStatus(actorRole) {
    return typeof actorRole === 'string' && EDITORIAL_ROLES.has(actorRole.trim().toLowerCase());
}

function cloneThread(thread) {
    return {
        ...thread,
        messages: Array.isArray(thread.messages)
            ? thread.messages.map((message) => (message && typeof message === 'object' ? { ...message } : message))
            : [],
    };
}

function partitionThreads(threads) {
    const open = [];
    const resolved = [];

    for (const thread of threads) {
        if (!thread || typeof thread !== 'object') {
            continue;
        }
        const copy = cloneThread(thread);
        if (copy.status === 'resolved') {
            resolved.push(copy);
        } else {
            open.push(copy);
        }
    }

    return { open, resolved };
}

/**
 * Resolve or reopen a discussion note thread with editor permission checks and preserved context.
 */
export function transitionThreadStatus(input) {
    if (!input || typeof input !== 'object') {
        return { ok: false, error: 'invalid_input', open: [], resolved: [] };
    }

    const { threads = [], threadId, action, actorId, actorRole, timestamp = null } = input;
    const list = Array.isArray(threads) ? threads : [];

    if (!canManageThreadStatus(actorRole)) {
        return {
            ok: false,
            error: 'forbidden',
            ...partitionThreads(list),
        };
    }

    if (action !== 'resolve' && action !== 'reopen') {
        return {
            ok: false,
            error: 'invalid_action',
            ...partitionThreads(list),
        };
    }

    const targetIndex = list.findIndex((thread) => thread && thread.id === threadId);
    if (targetIndex === -1) {
        return {
            ok: false,
            error: 'not_found',
            ...partitionThreads(list),
        };
    }

    if (action === 'resolve' && (actorId == null || typeof timestamp !== 'string' || timestamp.trim() === '')) {
        return {
            ok: false,
            error: 'invalid_input',
            ...partitionThreads(list),
        };
    }

    const nextThreads = list.map((thread, index) => {
        if (index !== targetIndex) {
            return cloneThread(thread);
        }

        const cloned = cloneThread(thread);
        if (action === 'resolve') {
            return {
                ...cloned,
                status: 'resolved',
                resolvedBy: actorId,
                resolvedAt: timestamp,
            };
        }

        return {
            ...cloned,
            status: 'open',
            resolvedBy: null,
            resolvedAt: null,
        };
    });

    return {
        ok: true,
        error: null,
        ...partitionThreads(nextThreads),
    };
}

/**
 * Resolve the inline selection anchor when a core Note thread is reopened.
 *
 * Prefers a surviving core marker whenever present. When core stripped the
 * marker on resolve, re-verifies the preserved minimal quote and context
 * against the owning block text and restores the highlight ONLY on a unique
 * match. Never reattaches to unrelated or ambiguous words.
 */
export function resolveReopenedNoteAnchor(input) {
    const empty = {
        source: 'none',
        status: 'block',
        quote: '',
        blockRef: null,
        start: null,
        end: null,
        shouldRestoreMarker: false,
    };
    if (!input || typeof input !== 'object') {
        return empty;
    }

    const { coreMarker = null, preservedAnchor = null, blockText = '', documentText = '' } = input;

    if (coreMarker && typeof coreMarker === 'object' && typeof coreMarker.quote === 'string' && coreMarker.quote.trim() !== '') {
        return {
            source: 'core',
            status: 'anchored',
            quote: coreMarker.quote.trim(),
            blockRef: coreMarker.blockRef ?? null,
            start: Number.isInteger(coreMarker.start) ? coreMarker.start : null,
            end: Number.isInteger(coreMarker.end) ? coreMarker.end : null,
            shouldRestoreMarker: false,
        };
    }

    if (
        !preservedAnchor ||
        typeof preservedAnchor !== 'object' ||
        typeof preservedAnchor.quote !== 'string' ||
        preservedAnchor.quote.trim() === ''
    ) {
        return empty;
    }

    const quote = preservedAnchor.quote.trim();
    const blockRef = preservedAnchor.blockRef ?? null;
    // When a block reference scopes the note, resolve strictly against that owning block
    // so an edited/deleted phrase never reattaches to unrelated text elsewhere on the page.
    const searchText = typeof blockText === 'string' && blockRef !== null ? blockText : String(blockText || documentText || '');
    const resolution = resolveQuoteAnchor({
        text: searchText,
        anchor: {
            quote,
            prefix: typeof preservedAnchor.prefix === 'string' ? preservedAnchor.prefix : '',
            suffix: typeof preservedAnchor.suffix === 'string' ? preservedAnchor.suffix : '',
        },
    });

    if (resolution.status === 'anchored') {
        return {
            source: 'preserved',
            status: 'anchored',
            quote,
            blockRef,
            start: resolution.start,
            end: resolution.end,
            shouldRestoreMarker: true,
        };
    }

    return {
        source: 'preserved',
        status: resolution.status,
        quote,
        blockRef,
        start: null,
        end: null,
        shouldRestoreMarker: false,
    };
}
