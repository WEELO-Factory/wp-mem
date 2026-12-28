function isItemReadable(item, viewerId) {
    return Boolean(item) && !item.deleted && Array.isArray(item.readers) && item.readers.includes(viewerId);
}

function matchesQuery(item, normalizedQuery) {
    if (!normalizedQuery) {
        return true;
    }
    const title = typeof item.title === 'string' ? item.title.toLowerCase() : '';
    const body = typeof item.body === 'string' ? item.body.toLowerCase() : '';
    return title.includes(normalizedQuery) || body.includes(normalizedQuery);
}

function parseTimestamp(value) {
    const parsed = Date.parse(value);
    return Number.isNaN(parsed) ? 0 : parsed;
}

/**
 * Search readable workspace pages, comments, and records, returning results ordered newest first.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {string} [input.query]
 * @param {Array<Record<string, any>>} [input.items]
 */
export function searchWorkspace({ viewerId, query = '', items = [] } = /** @type {any} */ ({})) {
    const rawQuery = typeof query === 'string' ? query : '';
    const normalizedQuery = rawQuery.trim().toLowerCase();

    const matched = items
        .filter((item) => isItemReadable(item, viewerId) && matchesQuery(item, normalizedQuery))
        .sort((a, b) => parseTimestamp(b.updatedAt) - parseTimestamp(a.updatedAt));

    const results = matched.map((item) => ({
        id: item.id,
        type: item.type,
        title: item.title,
        excerpt: typeof item.body === 'string' ? item.body : '',
        authorId: item.authorId,
        updatedAt: item.updatedAt,
        context: item.context ? { ...item.context } : null,
    }));

    return {
        query: rawQuery,
        totalCount: results.length,
        results,
    };
}
