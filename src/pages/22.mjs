function joinPath(parentPath, slug) {
    const cleanSlug = String(slug ?? '').replace(/^\/+|\/+$/g, '');
    if (!parentPath || parentPath === '/') {
        return `/${cleanSlug}`;
    }
    const cleanParent = String(parentPath).replace(/\/+$/g, '');
    return `${cleanParent}/${cleanSlug}`;
}

function wouldCreateCycle(pageById, pageId, newParentId) {
    if (newParentId == null) {
        return false;
    }
    if (newParentId === pageId) {
        return true;
    }

    const visited = new Set([pageId]);
    let cursorId = newParentId;
    while (cursorId != null) {
        if (visited.has(cursorId)) {
            return true;
        }
        visited.add(cursorId);
        const cursor = pageById.get(cursorId);
        if (!cursor) {
            break;
        }
        cursorId = cursor.parentId ?? null;
    }

    return false;
}

export function movePage({ pages, redirects = [], pageId, newParentId = null } = {}) {
    const pageList = Array.isArray(pages) ? pages.map((page) => structuredClone(page)) : [];
    const pageById = new Map(pageList.map((page) => [page.id, page]));

    const targetPage = pageById.get(pageId);
    if (!targetPage) {
        return { ok: false, error: 'not_found' };
    }

    const normalizedParentId = newParentId ?? null;
    if (normalizedParentId !== null && !pageById.has(normalizedParentId)) {
        return { ok: false, error: 'parent_not_found' };
    }

    if (wouldCreateCycle(pageById, pageId, normalizedParentId)) {
        return { ok: false, error: 'circular_parent' };
    }

    const childrenByParent = new Map();
    for (const page of pageList) {
        const parentKey = page.parentId ?? null;
        if (!childrenByParent.has(parentKey)) {
            childrenByParent.set(parentKey, []);
        }
        childrenByParent.get(parentKey).push(page);
    }

    targetPage.parentId = normalizedParentId;

    const newParent = normalizedParentId !== null ? pageById.get(normalizedParentId) : null;
    const changedEntries = [];
    const changedByPageId = new Map();

    function updateSubtreePaths(page, parentPath) {
        const oldPath = page.path;
        const nextPath = joinPath(parentPath, page.slug);
        page.path = nextPath;

        if (oldPath && oldPath !== nextPath) {
            const change = { pageId: page.id, oldPath, newPath: nextPath };
            changedEntries.push(change);
            changedByPageId.set(page.id, change);
        }

        const children = childrenByParent.get(page.id) ?? [];
        for (const child of children) {
            updateSubtreePaths(child, nextPath);
        }
    }

    updateSubtreePaths(targetPage, newParent ? newParent.path : '');

    const updatedRedirects = [];
    const redirectIndexByFromPath = new Map();

    for (const entry of Array.isArray(redirects) ? redirects : []) {
        const nextRedirect = structuredClone(entry);
        const pageChange = changedByPageId.get(nextRedirect.pageId);
        if (pageChange) {
            nextRedirect.toPath = pageChange.newPath;
        } else {
            const matchedByPath = changedEntries.find((change) => change.oldPath === nextRedirect.toPath);
            if (matchedByPath) {
                nextRedirect.toPath = matchedByPath.newPath;
                nextRedirect.pageId = matchedByPath.pageId;
            }
        }

        if (nextRedirect.fromPath === nextRedirect.toPath) {
            continue;
        }

        redirectIndexByFromPath.set(nextRedirect.fromPath, updatedRedirects.length);
        updatedRedirects.push(nextRedirect);
    }

    for (const change of changedEntries) {
        const existingIndex = redirectIndexByFromPath.get(change.oldPath);
        const record = {
            fromPath: change.oldPath,
            toPath: change.newPath,
            pageId: change.pageId,
        };
        if (existingIndex !== undefined) {
            updatedRedirects[existingIndex] = record;
        } else {
            redirectIndexByFromPath.set(change.oldPath, updatedRedirects.length);
            updatedRedirects.push(record);
        }
    }

    return {
        ok: true,
        pages: pageList,
        redirects: updatedRedirects,
    };
}
