function parseTimestamp(value) {
    const parsed = Date.parse(value);
    return Number.isNaN(parsed) ? 0 : parsed;
}

function isReadablePage(page, viewerId) {
    return Boolean(page) && !page.deleted && Array.isArray(page.readers) && page.readers.includes(viewerId);
}

/**
 * Record a page visit for a user, deduplicating and keeping most-recent-first order.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {string} [input.pageId]
 * @param {string} [input.visitedAt]
 * @param {number} [input.maxItems]
 * @param {Record<string, Array<{pageId: string, visitedAt: string}>>} [input.historyByUser]
 */
export function recordPageVisit({ viewerId, pageId, visitedAt, maxItems, historyByUser = {} } = /** @type {any} */ ({})) {
    const nextHistoryByUser = {};
    for (const [userId, entries] of Object.entries(historyByUser ?? {})) {
        nextHistoryByUser[userId] = Array.isArray(entries)
            ? entries.map((entry) => ({ pageId: entry.pageId, visitedAt: entry.visitedAt }))
            : [];
    }

    const existing = nextHistoryByUser[viewerId] ?? [];
    const filtered = existing.filter((entry) => entry.pageId !== pageId);
    const updated = [{ pageId, visitedAt }, ...filtered];

    updated.sort((a, b) => parseTimestamp(b.visitedAt) - parseTimestamp(a.visitedAt));

    nextHistoryByUser[viewerId] =
        typeof maxItems === 'number' && maxItems >= 0 ? updated.slice(0, maxItems) : updated;

    return nextHistoryByUser;
}

/**
 * List accessible recently visited pages for a viewer, deduplicated and newest-first.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {Array<{id: string, title: string, readers?: string[], deleted?: boolean}>} [input.pages]
 * @param {Record<string, Array<{pageId: string, visitedAt: string}>>} [input.historyByUser]
 * @param {number} [input.maxItems]
 */
export function listRecentPages({ viewerId, pages = [], historyByUser = /** @type {any} */ ({}), maxItems } = /** @type {any} */ ({})) {
    const pageById = new Map();
    for (const page of pages) {
        if (page) {
            pageById.set(page.id, page);
        }
    }

    const rawEntries = Array.isArray(historyByUser?.[viewerId]) ? historyByUser[viewerId] : [];
    const latestByPageId = new Map();

    for (const entry of rawEntries) {
        if (!entry?.pageId) {
            continue;
        }
        const existing = latestByPageId.get(entry.pageId);
        if (!existing || parseTimestamp(entry.visitedAt) >= parseTimestamp(existing.visitedAt)) {
            latestByPageId.set(entry.pageId, { pageId: entry.pageId, visitedAt: entry.visitedAt });
        }
    }

    const sorted = Array.from(latestByPageId.values()).sort(
        (a, b) => parseTimestamp(b.visitedAt) - parseTimestamp(a.visitedAt),
    );

    const results = [];
    for (const entry of sorted) {
        const page = pageById.get(entry.pageId);
        if (isReadablePage(page, viewerId)) {
            results.push({
                id: page.id,
                title: page.title,
                visitedAt: entry.visitedAt,
            });
        }
    }

    return typeof maxItems === 'number' && maxItems >= 0 ? results.slice(0, maxItems) : results;
}
