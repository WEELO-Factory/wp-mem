import { searchWorkspace as searchWorkspaceBase } from './35.mjs';

function matchesDateRange(updatedAt, dateRange) {
    if (!dateRange || (dateRange.from == null && dateRange.to == null)) {
        return true;
    }

    const itemTime = Date.parse(updatedAt);
    if (Number.isNaN(itemTime)) {
        return false;
    }

    if (dateRange.from != null) {
        const fromTime = Date.parse(dateRange.from);
        if (!Number.isNaN(fromTime) && itemTime < fromTime) {
            return false;
        }
    }

    if (dateRange.to != null) {
        const toTime = Date.parse(dateRange.to);
        if (!Number.isNaN(toTime) && itemTime > toTime) {
            return false;
        }
    }

    return true;
}

function matchesFilters(item, filters) {
    if (!filters) {
        return true;
    }

    if (filters.authorId != null && filters.authorId !== '' && item.authorId !== filters.authorId) {
        return false;
    }

    if (!matchesDateRange(item.updatedAt, filters.dateRange)) {
        return false;
    }

    if (Array.isArray(filters.types) && filters.types.length > 0 && !filters.types.includes(item.type)) {
        return false;
    }

    return true;
}

/**
 * Extend workspace search with author, date range, and content-type facet filters.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {string} [input.query]
 * @param {{authorId?: string|null, dateRange?: {from?: string|null, to?: string|null}|null, types?: string[]}} [input.filters]
 * @param {Array<Record<string, any>>} [input.items]
 */
export function searchWorkspace({ viewerId, query = '', filters = null, items = [] } = /** @type {any} */ ({})) {
    const filteredItems = Array.isArray(items)
        ? items.filter((item) => Boolean(item) && matchesFilters(item, filters))
        : [];

    return searchWorkspaceBase({
        viewerId,
        query,
        items: filteredItems,
    });
}
