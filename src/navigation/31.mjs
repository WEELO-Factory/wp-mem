function isReadableFavoriteCandidate(page, viewerId) {
    return Boolean(page) && !page.deleted && Array.isArray(page.readers) && page.readers.includes(viewerId);
}

function dedupeIds(ids) {
    if (!Array.isArray(ids)) {
        return [];
    }
    const seen = new Set();
    const result = [];
    for (const id of ids) {
        if (!seen.has(id)) {
            seen.add(id);
            result.push(id);
        }
    }
    return result;
}

/**
 * List accessible favorite pages for a viewer in pinned order.
 *
 * @param {object} input
 * @param {string} input.viewerId
 * @param {Array<{id: string, title: string, readers?: string[], deleted?: boolean}>} [input.pages]
 * @param {Record<string, string[]>} [input.favoritesByUser]
 */
export function listFavoritePages({ viewerId, pages = [], favoritesByUser = {} } = {}) {
    const pageById = new Map();
    for (const page of pages) {
        if (page) {
            pageById.set(page.id, page);
        }
    }

    const pinnedIds = dedupeIds(favoritesByUser?.[viewerId]);
    const resolved = [];

    for (const pageId of pinnedIds) {
        const page = pageById.get(pageId);
        if (isReadableFavoriteCandidate(page, viewerId)) {
            resolved.push({ id: page.id, title: page.title });
        }
    }

    return resolved;
}

/**
 * Pin or unpin a page in a single user's personal favorites without affecting other users.
 *
 * @param {object} input
 * @param {string} input.viewerId
 * @param {string} input.pageId
 * @param {boolean} input.pinned
 * @param {Array<{id: string, title: string, readers?: string[], deleted?: boolean}>} [input.pages]
 * @param {Record<string, string[]>} [input.favoritesByUser]
 */
export function setPageFavorite({ viewerId, pageId, pinned, pages = [], favoritesByUser = {} } = {}) {
    const nextFavoritesByUser = {};
    for (const [userId, ids] of Object.entries(favoritesByUser ?? {})) {
        nextFavoritesByUser[userId] = dedupeIds(ids);
    }

    const currentIds = nextFavoritesByUser[viewerId] ?? [];
    const targetPage = pages.find((page) => page?.id === pageId);

    if (pinned) {
        if (isReadableFavoriteCandidate(targetPage, viewerId) && !currentIds.includes(pageId)) {
            nextFavoritesByUser[viewerId] = [...currentIds, pageId];
        } else {
            nextFavoritesByUser[viewerId] = [...currentIds];
        }
    } else {
        nextFavoritesByUser[viewerId] = currentIds.filter((id) => id !== pageId);
    }

    return {
        favoritesByUser: nextFavoritesByUser,
        viewerFavorites: listFavoritePages({
            viewerId,
            pages,
            favoritesByUser: nextFavoritesByUser,
        }),
    };
}
