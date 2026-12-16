function compareNewestFirst(a, b) {
    const aMs = typeof a.createdAt === 'string' ? Date.parse(a.createdAt) : Number.NaN;
    const bMs = typeof b.createdAt === 'string' ? Date.parse(b.createdAt) : Number.NaN;

    if (!Number.isNaN(aMs) && !Number.isNaN(bMs) && aMs !== bMs) {
        return bMs - aMs;
    }

    const aStr = String(a.createdAt ?? '');
    const bStr = String(b.createdAt ?? '');
    if (aStr !== bStr) {
        return aStr > bStr ? -1 : 1;
    }

    const aId = String(a.id ?? '');
    const bId = String(b.id ?? '');
    return aId < bId ? -1 : aId > bId ? 1 : 0;
}

/**
 * Build a viewer-scoped, access-checked personal inbox ordered newest first.
 */
export function buildPersonalInbox(input) {
    if (!input || typeof input !== 'object') {
        return { viewerId: null, unreadCount: 0, items: [] };
    }

    const { viewerId = null, accessiblePageIds = [], readUpdateIds = [], updates = [] } = input;

    if (viewerId === null || !Array.isArray(accessiblePageIds) || !Array.isArray(updates)) {
        return { viewerId, unreadCount: 0, items: [] };
    }

    const accessibleSet = new Set(accessiblePageIds);
    const readSet = new Set(Array.isArray(readUpdateIds) ? readUpdateIds : []);
    const seenIds = new Set();
    const visible = [];

    for (const update of updates) {
        if (!update || typeof update !== 'object') {
            continue;
        }
        if (update.recipientId !== viewerId || !accessibleSet.has(update.pageId)) {
            continue;
        }
        if (update.id != null && seenIds.has(update.id)) {
            continue;
        }
        if (update.id != null) {
            seenIds.add(update.id);
        }
        visible.push(update);
    }

    visible.sort(compareNewestFirst);

    let unreadCount = 0;
    const items = visible.map((update) => {
        const read = readSet.has(update.id);
        if (!read) {
            unreadCount += 1;
        }
        return {
            id: update.id,
            pageId: update.pageId,
            pageTitle: update.pageTitle,
            threadId: update.threadId,
            reason: update.reason,
            excerpt: update.excerpt,
            href: update.href,
            createdAt: update.createdAt,
            read,
        };
    });

    return {
        viewerId,
        unreadCount,
        items,
    };
}

/**
 * Mark an inbox update read for its intended recipient and return its source thread link.
 */
export function markInboxUpdateRead(input) {
    if (!input || typeof input !== 'object') {
        return { readUpdateIds: [], openedHref: null };
    }

    const { viewerId = null, updateId = null, updates = [], readUpdateIds = [], accessiblePageIds = null } = input;
    const nextReadIds = Array.isArray(readUpdateIds) ? [...readUpdateIds] : [];

    if (viewerId === null || updateId === null || !Array.isArray(updates)) {
        return { readUpdateIds: nextReadIds, openedHref: null };
    }

    const target = updates.find(
        (update) => update && update.id === updateId && update.recipientId === viewerId,
    );

    if (!target) {
        return { readUpdateIds: nextReadIds, openedHref: null };
    }

    if (Array.isArray(accessiblePageIds) && !accessiblePageIds.includes(target.pageId)) {
        return { readUpdateIds: nextReadIds, openedHref: null };
    }

    if (!nextReadIds.includes(target.id)) {
        nextReadIds.push(target.id);
    }

    return {
        readUpdateIds: nextReadIds,
        openedHref: typeof target.href === 'string' ? target.href : null,
    };
}
