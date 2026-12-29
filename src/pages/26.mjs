import { canViewPage } from './20.mjs';

function normalizePath(path) {
    if (typeof path !== 'string' || path.length === 0) {
        return '';
    }
    const clean = path.split('#')[0].split('?')[0];
    if (clean.length > 1 && clean.endsWith('/')) {
        return clean.slice(0, -1).toLowerCase();
    }
    return clean.toLowerCase();
}

function pageIdFromWorkspaceHashRoute(href) {
    const workspaceHash = href.match(/#\/(?:read|edit)\/([1-9]\d*)(?:$|[/?#])/);
    if (workspaceHash && !/^https?:\/\//i.test(href)) {
        return Number(workspaceHash[1]);
    }
    return null;
}

function resolveHrefToPageId(href, pathToPageId, redirectToPageId) {
    if (typeof href !== 'string' || href.trim() === '') {
        return null;
    }
    const trimmed = href.trim();

    const workspaceHashPageId = pageIdFromWorkspaceHashRoute(trimmed);
    if (workspaceHashPageId != null) {
        return workspaceHashPageId;
    }
    const queryPage = trimmed.match(/[?&](?:page_id|wp_mem_page)=([1-9]\d*)(?:&|#|$)/);
    if (queryPage && !/^https?:\/\//i.test(trimmed)) {
        return Number(queryPage[1]);
    }

    if (trimmed.startsWith('/')) {
        const normalized = normalizePath(trimmed);
        if (pathToPageId.has(normalized)) {
            return pathToPageId.get(normalized);
        }
        if (redirectToPageId.has(normalized)) {
            return redirectToPageId.get(normalized);
        }
    }

    return null;
}

function collectReferencedPageIds(blocks, pathToPageId, redirectToPageId, targetIds = new Set()) {
    if (!Array.isArray(blocks)) {
        return targetIds;
    }

    for (const block of blocks) {
        if (!block || typeof block !== 'object') {
            continue;
        }

        if (block.targetPageId != null) {
            targetIds.add(block.targetPageId);
        } else if (typeof block.href === 'string') {
            const matchedId = resolveHrefToPageId(block.href, pathToPageId, redirectToPageId);
            if (matchedId != null) {
                targetIds.add(matchedId);
            }
        }

        if (Array.isArray(block.segments)) {
            for (const segment of block.segments) {
                if (!segment || segment.type !== 'link') {
                    continue;
                }
                if (segment.targetPageId != null) {
                    targetIds.add(segment.targetPageId);
                } else if (typeof segment.href === 'string') {
                    const matchedId = resolveHrefToPageId(segment.href, pathToPageId, redirectToPageId);
                    if (matchedId != null) {
                        targetIds.add(matchedId);
                    }
                }
            }
        }

        if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
            collectReferencedPageIds(block.innerBlocks, pathToPageId, redirectToPageId, targetIds);
        }
    }

    return targetIds;
}

function mapUnambiguousMovedPaths(redirects, activeIds) {
    const redirectCandidates = new Map();
    for (const entry of Array.isArray(redirects) ? redirects : []) {
        if (!entry || typeof entry.fromPath !== 'string' || !activeIds.has(entry.pageId)) {
            continue;
        }
        const key = normalizePath(entry.fromPath);
        if (!redirectCandidates.has(key)) {
            redirectCandidates.set(key, new Set());
        }
        redirectCandidates.get(key).add(entry.pageId);
    }
    const redirectToPageId = new Map();
    for (const [key, ids] of redirectCandidates) {
        if (ids.size === 1) {
            redirectToPageId.set(key, [...ids][0]);
        }
    }
    return redirectToPageId;
}

export function buildBacklinkIndex(pages = [], redirects = []) {
    const pageList = Array.isArray(pages) ? pages : [];
    const activeIds = new Set();
    const pathToPageId = new Map();
    for (const page of pageList) {
        if (!page || page.status === 'trash') {
            continue;
        }
        activeIds.add(page.id);
        if (typeof page.path === 'string') {
            pathToPageId.set(normalizePath(page.path), page.id);
        }
    }

    const redirectToPageId = mapUnambiguousMovedPaths(redirects, activeIds);

    const index = new Map();
    for (const sourcePage of pageList) {
        if (!sourcePage || sourcePage.status === 'trash') {
            continue;
        }

        const targets = collectReferencedPageIds(sourcePage.blocks, pathToPageId, redirectToPageId);
        for (const targetId of targets) {
            if (targetId === sourcePage.id || !activeIds.has(targetId)) {
                continue;
            }
            if (!index.has(targetId)) {
                index.set(targetId, new Set());
            }
            index.get(targetId).add(sourcePage.id);
        }
    }

    return index;
}

export function getBacklinks({ targetPageId, pages, redirects = [], viewer } = /** @type {any} */ ({})) {
    const pageList = Array.isArray(pages) ? pages : [];
    const pageById = new Map(pageList.map((page) => [page.id, page]));

    const targetPage = pageById.get(targetPageId);
    if (targetPage && !canViewPage(targetPage, viewer)) {
        return [];
    }

    const index = buildBacklinkIndex(pageList, redirects);
    const sourceIds = index.get(targetPageId);
    if (!sourceIds || sourceIds.size === 0) {
        return [];
    }

    const results = [];
    for (const sourceId of sourceIds) {
        if (sourceId === targetPageId) {
            continue;
        }
        const sourcePage = pageById.get(sourceId);
        if (!sourcePage || !canViewPage(sourcePage, viewer)) {
            continue;
        }
        results.push({
            pageId: sourcePage.id,
            title: sourcePage.title,
            path: sourcePage.path,
        });
    }

    return results;
}
