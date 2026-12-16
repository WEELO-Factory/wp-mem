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
