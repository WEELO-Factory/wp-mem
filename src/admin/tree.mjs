/**
 * Accessible Notion-like sidebar navigation tree, favorites, and recents for wp-mem (#81).
 *
 * Pure state helpers are safe to import in Node without any DOM or window globals.
 */

/**
 * Resolve valid parent pointers for a page list, promoting orphaned or cyclical
 * nodes to root (0) so every accessible page remains reachable.
 *
 * @param {Array<{id: number|string, parent?: number|string|null}>} pages
 * @returns {{ list: Array<object>, byId: Map<any, object>, parentOf: Map<any, any>, childrenByParent: Map<any, Array<object>> }}
 */
function indexPages(pages) {
    const list = [];
    const byId = new Map();

    if (Array.isArray(pages)) {
        for (const page of pages) {
            if (!page || page.id === undefined || page.id === null || byId.has(page.id)) {
                continue;
            }
            byId.set(page.id, page);
            list.push(page);
        }
    }

    const parentOf = new Map();
    for (const page of list) {
        const rawParent = page.parent ?? page.parentId ?? 0;
        const hasValidParent = rawParent !== 0 && rawParent !== null && rawParent !== page.id && byId.has(rawParent);
        parentOf.set(page.id, hasValidParent ? rawParent : 0);
    }

    // Break any parent cycles so every node stays reachable.
    for (const page of list) {
        const seen = new Set([page.id]);
        let cursor = parentOf.get(page.id);
        while (cursor !== 0 && cursor !== undefined) {
            if (seen.has(cursor)) {
                parentOf.set(page.id, 0);
                break;
            }
            seen.add(cursor);
            cursor = parentOf.get(cursor);
        }
    }

    const childrenByParent = new Map();
    childrenByParent.set(0, []);
    for (const page of list) {
        const parentId = parentOf.get(page.id);
        let bucket = childrenByParent.get(parentId);
        if (!bucket) {
            bucket = [];
            childrenByParent.set(parentId, bucket);
        }
        bucket.push(page);
    }

    return { list, byId, parentOf, childrenByParent };
}

/**
 * Return the ordered ancestor IDs (nearest parent first) for a given page ID.
 *
 * @param {Array<{id: number|string, parent?: number|string|null}>} pages
 * @param {number|string|null} pageId
 * @returns {Array<number|string>}
 */
export function ancestorIds(pages, pageId) {
    if (pageId === undefined || pageId === null || pageId === 0) {
        return [];
    }
    const { byId, parentOf } = indexPages(pages);
    if (!byId.has(pageId)) {
        return [];
    }

    const ancestors = [];
    const seen = new Set([pageId]);
    let cursor = parentOf.get(pageId);
    while (cursor !== 0 && cursor !== undefined && !seen.has(cursor)) {
        seen.add(cursor);
        ancestors.push(cursor);
        cursor = parentOf.get(cursor);
    }
    return ancestors;
}

/**
 * Build flattened visible tree rows for the sidebar from accessible pages,
 * active page ID, and expanded branch IDs.
 *
 * - Automatically expands all ancestors of `current` so deep links stay visible.
 * - Keeps readable pages whose parent is missing at depth 0.
 * - Hides descendants of collapsed branches.
 *
 * @param {{ pages?: Array<object>, current?: number|string|null, expanded?: Array<number|string> }} input
 * @returns {Array<{ id: number|string, depth: number, active: boolean, expanded: boolean }>}
 */
export function sidebarRows({ pages = [], current = null, expanded = [] } = {}) {
    const { byId, parentOf, childrenByParent } = indexPages(pages);

    const expandedSet = new Set();
    if (Array.isArray(expanded)) {
        for (const id of expanded) {
            if (byId.has(id)) {
                expandedSet.add(id);
            }
        }
    }

    if (current !== null && current !== undefined && byId.has(current)) {
        const seen = new Set([current]);
        let cursor = parentOf.get(current);
        while (cursor !== 0 && cursor !== undefined && !seen.has(cursor)) {
            seen.add(cursor);
            expandedSet.add(cursor);
            cursor = parentOf.get(cursor);
        }
    }

    const rows = [];
    const walk = (parentId, depth) => {
        const children = childrenByParent.get(parentId);
        if (!children || children.length === 0) {
            return;
        }
        for (const page of children) {
            const subChildren = childrenByParent.get(page.id);
            const hasChildren = Boolean(subChildren && subChildren.length > 0);
            const isExpanded = hasChildren && expandedSet.has(page.id);

            rows.push({
                id: page.id,
                depth,
                active: current !== null && current !== undefined && page.id === current,
                expanded: isExpanded,
            });

            if (isExpanded) {
                walk(page.id, depth + 1);
            }
        }
    };

    walk(0, 0);
    return rows;
}

/**
 * Filter pinned favorite IDs to currently visible pages, removing duplicates
 * and stale IDs while preserving the user's original pin order.
 *
 * @param {{ pins?: Array<number|string>, visible?: Array<number|string> }} input
 * @returns {Array<number|string>}
 */
export function visiblePins({ pins = [], visible = [] } = {}) {
    const visibleSet = new Set(Array.isArray(visible) ? visible : []);
    const seen = new Set();
    const result = [];

    if (Array.isArray(pins)) {
        for (const id of pins) {
            if (visibleSet.has(id) && !seen.has(id)) {
                seen.add(id);
                result.push(id);
            }
        }
    }

    return result;
}

/**
 * Partition accessible pages into shared and personal sidebar sections.
 *
 * @param {Array<object>} pages
 * @returns {{ shared: Array<object>, personal: Array<object> }}
 */
export function partitionPages(pages = []) {
    const shared = [];
    const personal = [];
    if (!Array.isArray(pages)) {
        return { shared, personal };
    }
    for (const page of pages) {
        if (!page || page.id === undefined || page.id === null) {
            continue;
        }
        if (page.section === 'personal') {
            personal.push(page);
        } else {
            shared.push(page);
        }
    }
    return { shared, personal };
}

/**
 * Reconcile a user's recent visits against currently accessible IDs, newest first,
 * without duplicates.
 *
 * @param {Array<{id: number, visitedAt?: number}>} recents
 * @param {Iterable<number>} visibleIds
 * @param {number} limit
 * @returns {Array<object>}
 */
export function reconcileRecents(recents = [], visibleIds = [], limit = 15) {
    const allowed = new Set(visibleIds);
    const byId = new Map();

    if (Array.isArray(recents)) {
        for (const entry of recents) {
            const id = typeof entry === 'object' && entry !== null ? entry.id : entry;
            if (!allowed.has(id)) {
                continue;
            }
            const visitedAt = typeof entry === 'object' && entry !== null ? Number(entry.visitedAt) || 0 : 0;
            const prev = byId.get(id);
            if (!prev || visitedAt > (Number(prev.visitedAt) || 0)) {
                byId.set(id, typeof entry === 'object' && entry !== null ? { ...entry, id, visitedAt } : { id, visitedAt });
            }
        }
    }

    return Array.from(byId.values())
        .sort((a, b) => (b.visitedAt || 0) - (a.visitedAt || 0))
        .slice(0, limit);
}

/**
 * Move or insert a visited page at the top of a recent visits list without duplicates.
 *
 * @param {Array<object>} recents
 * @param {object} entry
 * @param {number} limit
 * @returns {Array<object>}
 */
export function recordRecentVisit(recents = [], entry, limit = 15) {
    if (!entry || !entry.id) {
        return Array.isArray(recents) ? [...recents] : [];
    }
    const next = [{ ...entry, visitedAt: Number(entry.visitedAt) || Math.floor(Date.now() / 1000) }];
    if (Array.isArray(recents)) {
        for (const item of recents) {
            if (item && item.id !== entry.id) {
                next.push(item);
            }
        }
    }
    return next.slice(0, limit);
}

/**
 * Toggle a branch ID inside an expanded ID list.
 *
 * @param {Array<number>} expanded
 * @param {number} pageId
 * @returns {Array<number>}
 */
export function toggleExpandedList(expanded = [], pageId) {
    const list = Array.isArray(expanded) ? expanded.filter((id) => id !== pageId) : [];
    const wasExpanded = Array.isArray(expanded) && expanded.includes(pageId);
    if (!wasExpanded && pageId > 0) {
        list.push(pageId);
    }
    return list;
}

/**
 * Toggle a favorite page ID in order while preserving only visible IDs.
 *
 * @param {Array<number>} pins
 * @param {number} pageId
 * @param {Array<number>} visible
 * @returns {Array<number>}
 */
export function togglePinList(pins = [], pageId, visible = []) {
    const cleaned = visiblePins({ pins, visible });
    if (cleaned.includes(pageId)) {
        return cleaned.filter((id) => id !== pageId);
    }
    if (visible.includes(pageId)) {
        return [...cleaned, pageId];
    }
    return cleaned;
}
