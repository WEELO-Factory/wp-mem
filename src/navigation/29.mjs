function isReadableBy(page, viewerId) {
    return Boolean(page) && !page.deleted && Array.isArray(page.readers) && page.readers.includes(viewerId);
}

function reconcileSavedExpandedIds(savedStates, viewerId, accessibleById, hasChildren) {
    const savedExpanded = Array.isArray(savedStates?.[viewerId]?.expandedIds)
        ? savedStates[viewerId].expandedIds
        : [];
    const expandedIds = [];
    const expandedSet = new Set();

    const addExpanded = (pageId) => {
        if (accessibleById.has(pageId) && hasChildren(pageId) && !expandedSet.has(pageId)) {
            expandedSet.add(pageId);
            expandedIds.push(pageId);
        }
    };

    const removeExpanded = (pageId) => {
        if (expandedSet.delete(pageId)) {
            const idx = expandedIds.indexOf(pageId);
            if (idx !== -1) {
                expandedIds.splice(idx, 1);
            }
        }
    };

    for (const pageId of savedExpanded) {
        addExpanded(pageId);
    }

    return { expandedIds, expandedSet, addExpanded, removeExpanded };
}

function expandAncestorsOfActivePage(resolvedActivePageId, accessibleById, addExpanded) {
    if (!resolvedActivePageId) {
        return;
    }
    const ancestors = [];
    const visited = new Set([resolvedActivePageId]);
    let current = accessibleById.get(resolvedActivePageId);

    while (current?.parentId && accessibleById.has(current.parentId) && !visited.has(current.parentId)) {
        visited.add(current.parentId);
        ancestors.push(current.parentId);
        current = accessibleById.get(current.parentId);
    }

    ancestors.reverse();
    for (const ancestorId of ancestors) {
        addExpanded(ancestorId);
    }
}

function applyExpandCollapseToggle(togglePageId, accessibleById, hasChildren, expandedSet, addExpanded, removeExpanded) {
    if (togglePageId && accessibleById.has(togglePageId) && hasChildren(togglePageId)) {
        if (expandedSet.has(togglePageId)) {
            removeExpanded(togglePageId);
        } else {
            addExpanded(togglePageId);
        }
    }
}

/**
 * Build a per-user workspace sidebar tree from accessible pages and saved state.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {string|null} [input.activePageId]
 * @param {string|null} [input.togglePageId]
 * @param {Array<{id: string, title: string, parentId?: string|null, readers?: string[], deleted?: boolean}>} [input.pages]
 * @param {Record<string, {expandedIds?: string[]}>} [input.savedStates]
 */
export function buildWorkspaceSidebar({
    viewerId,
    activePageId = null,
    togglePageId = null,
    pages = [],
    savedStates = /** @type {any} */ ({}),
} = /** @type {any} */ ({})) {
    const accessiblePages = [];
    const accessibleById = new Map();

    for (const page of pages) {
        if (isReadableBy(page, viewerId) && !accessibleById.has(page.id)) {
            accessiblePages.push(page);
            accessibleById.set(page.id, page);
        }
    }

    const roots = [];
    const childrenByParent = new Map();

    for (const page of accessiblePages) {
        childrenByParent.set(page.id, []);
    }

    for (const page of accessiblePages) {
        if (page.parentId && page.parentId !== page.id && accessibleById.has(page.parentId)) {
            childrenByParent.get(page.parentId).push(page);
        } else {
            roots.push(page);
        }
    }

    const hasChildren = (pageId) => (childrenByParent.get(pageId)?.length ?? 0) > 0;

    const { expandedIds, expandedSet, addExpanded, removeExpanded } = reconcileSavedExpandedIds(
        savedStates,
        viewerId,
        accessibleById,
        hasChildren,
    );

    const resolvedActivePageId = activePageId && accessibleById.has(activePageId) ? activePageId : null;

    expandAncestorsOfActivePage(resolvedActivePageId, accessibleById, addExpanded);
    applyExpandCollapseToggle(togglePageId, accessibleById, hasChildren, expandedSet, addExpanded, removeExpanded);

    const buildNode = (page, pathVisited) => {
        const childPages = childrenByParent.get(page.id) ?? [];
        const nodeHasChildren = childPages.length > 0;
        const expanded = nodeHasChildren && expandedSet.has(page.id);
        const nextVisited = new Set(pathVisited);
        nextVisited.add(page.id);

        return {
            id: page.id,
            title: page.title,
            active: page.id === resolvedActivePageId,
            expanded,
            hasChildren: nodeHasChildren,
            children: expanded
                ? childPages.filter((child) => !nextVisited.has(child.id)).map((child) => buildNode(child, nextVisited))
                : [],
        };
    };

    return {
        activePageId: resolvedActivePageId,
        expandedIds,
        nodes: roots.map((root) => buildNode(root, new Set())),
    };
}
