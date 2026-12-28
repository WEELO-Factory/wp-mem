function isReadableEntity(entity, viewerId) {
    return Boolean(entity) && !entity.deleted && Array.isArray(entity.readers) && entity.readers.includes(viewerId);
}

function isReadableFavoriteCandidate(item, viewerId, databaseById) {
    if (!isReadableEntity(item, viewerId)) {
        return false;
    }
    if (item.databaseId !== undefined && item.databaseId !== null) {
        const database = databaseById.get(item.databaseId);
        if (!isReadableEntity(database, viewerId)) {
            return false;
        }
    }
    return true;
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

function indexFavoriteCandidates({ pages = [], records = [], databases = [] } = /** @type {any} */ ({})) {
    const databaseById = new Map();
    for (const database of databases ?? []) {
        if (database) {
            databaseById.set(database.id, database);
        }
    }

    const itemById = new Map();
    for (const page of pages ?? []) {
        if (page) {
            itemById.set(page.id, page);
        }
    }
    for (const record of records ?? []) {
        if (record) {
            itemById.set(record.id, record);
        }
    }

    return { itemById, databaseById };
}

/**
 * List accessible favorite pages and database records for a viewer in pinned order (#31, #414).
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {Array<{id: string, title: string, readers?: string[], deleted?: boolean, databaseId?: string}>} [input.pages]
 * @param {Array<{id: string, title: string, databaseId: string, readers?: string[], deleted?: boolean}>} [input.records]
 * @param {Array<{id: string, title?: string, readers?: string[], deleted?: boolean}>} [input.databases]
 * @param {Record<string, string[]>} [input.favoritesByUser]
 */
export function listFavoritePages({ viewerId, pages = [], records = [], databases = [], favoritesByUser = {} } = /** @type {any} */ ({})) {
    const { itemById, databaseById } = indexFavoriteCandidates({ pages, records, databases });
    const pinnedIds = dedupeIds(favoritesByUser?.[viewerId]);
    const resolved = [];

    for (const pageId of pinnedIds) {
        const item = itemById.get(pageId);
        if (isReadableFavoriteCandidate(item, viewerId, databaseById)) {
            resolved.push({ id: item.id, title: item.title });
        }
    }

    return resolved;
}

/**
 * Pin or unpin a page or database record in a single user's personal favorites without affecting other users (#31, #414).
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {string} [input.pageId]
 * @param {boolean} [input.pinned]
 * @param {Array<{id: string, title: string, readers?: string[], deleted?: boolean, databaseId?: string}>} [input.pages]
 * @param {Array<{id: string, title: string, databaseId: string, readers?: string[], deleted?: boolean}>} [input.records]
 * @param {Array<{id: string, title?: string, readers?: string[], deleted?: boolean}>} [input.databases]
 * @param {Record<string, string[]>} [input.favoritesByUser]
 */
export function setPageFavorite({
    viewerId,
    pageId,
    pinned,
    pages = [],
    records = [],
    databases = [],
    favoritesByUser = /** @type {any} */ ({}),
} = /** @type {any} */ ({})) {
    const { itemById, databaseById } = indexFavoriteCandidates({ pages, records, databases });
    const nextFavoritesByUser = {};
    for (const [userId, ids] of Object.entries(favoritesByUser ?? {})) {
        nextFavoritesByUser[userId] = dedupeIds(ids);
    }

    const currentIds = nextFavoritesByUser[viewerId] ?? [];
    const targetItem = itemById.get(pageId);

    if (pinned) {
        if (isReadableFavoriteCandidate(targetItem, viewerId, databaseById) && !currentIds.includes(pageId)) {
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
            records,
            databases,
            favoritesByUser: nextFavoritesByUser,
        }),
    };
}
