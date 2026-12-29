import { canViewPage } from './20.mjs';

function normalizePath(path) {
    if (typeof path !== 'string' || path.trim() === '') {
        return '';
    }
    const clean = path.split('#')[0].split('?')[0].replace(/\/+/g, '/').replace(/^\/+|\/+$/g, '');
    return clean ? `/${clean.toLowerCase()}` : '/';
}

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

export function movePage({ pages, redirects = [], pageId, newParentId = null } = /** @type {any} */ ({})) {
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

function findLivePageByPath(pageList, requested) {
    return pageList.find((page) => page && page.status !== 'trash' && normalizePath(page.path) === requested);
}

function unambiguousMovedPageIds(redirects, pageById, requested) {
    const matchingTargetIds = new Set();
    for (const entry of Array.isArray(redirects) ? redirects : []) {
        if (!entry || normalizePath(entry.fromPath) !== requested) {
            continue;
        }
        const target = pageById.get(entry.pageId);
        if (!target || target.status === 'trash') {
            continue;
        }
        if (normalizePath(target.path) === requested) {
            continue;
        }
        matchingTargetIds.add(target.id);
    }
    return matchingTargetIds;
}

/**
 * Resolve a requested page path against current pages and recorded move redirects
 * without guessing unrelated same-slug pages or disclosing denied targets (#22).
 */
export function resolvePagePath({ pages = [], redirects = [], path = '', viewer } = /** @type {any} */ ({})) {
    const requested = normalizePath(path);
    if (!requested || requested === '/') {
        return { ok: false, status: 404, error: 'not_found' };
    }

    const pageList = Array.isArray(pages) ? pages : [];
    const pageById = new Map(pageList.map((page) => [page.id, page]));

    const liveMatch = findLivePageByPath(pageList, requested);
    if (liveMatch) {
        if (!canViewPage(liveMatch, viewer)) {
            return { ok: false, status: 404, error: 'denied' };
        }
        return { ok: true, status: 200, redirected: false, pageId: liveMatch.id, path: liveMatch.path };
    }

    const matchingTargetIds = unambiguousMovedPageIds(redirects, pageById, requested);

    if (matchingTargetIds.size > 1) {
        return { ok: false, status: 404, error: 'ambiguous' };
    }

    if (matchingTargetIds.size === 1) {
        const [targetId] = matchingTargetIds;
        const target = pageById.get(targetId);
        if (!target || !canViewPage(target, viewer)) {
            return { ok: false, status: 404, error: 'denied' };
        }
        return {
            ok: true,
            status: 301,
            redirected: true,
            hops: 1,
            pageId: target.id,
            path: target.path,
        };
    }

    // Never guess an unrelated same-slug page.
    return { ok: false, status: 404, error: 'not_found' };
}
