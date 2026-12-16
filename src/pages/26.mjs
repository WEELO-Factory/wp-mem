import { canViewPage } from './20.mjs';

function normalizePath(path) {
    if (typeof path !== 'string' || path.length === 0) {
        return '';
    }
    const clean = path.split('#')[0].split('?')[0];
    if (clean.length > 1 && clean.endsWith('/')) {
        return clean.slice(0, -1);
    }
    return clean;
}

function collectReferencedPageIds(blocks, pathToPageId, targetIds = new Set()) {
    if (!Array.isArray(blocks)) {
        return targetIds;
    }

    for (const block of blocks) {
        if (!block || typeof block !== 'object') {
            continue;
        }

        if (block.targetPageId != null) {
            targetIds.add(block.targetPageId);
        } else if (typeof block.href === 'string' && block.href.startsWith('/')) {
            const matchedId = pathToPageId.get(normalizePath(block.href));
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
                } else if (typeof segment.href === 'string' && segment.href.startsWith('/')) {
                    const matchedId = pathToPageId.get(normalizePath(segment.href));
                    if (matchedId != null) {
                        targetIds.add(matchedId);
                    }
                }
            }
        }

        if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
            collectReferencedPageIds(block.innerBlocks, pathToPageId, targetIds);
        }
    }

    return targetIds;
}

export function buildBacklinkIndex(pages = []) {
    const pageList = Array.isArray(pages) ? pages : [];
    const pathToPageId = new Map();
    for (const page of pageList) {
        if (page && typeof page.path === 'string') {
            pathToPageId.set(normalizePath(page.path), page.id);
        }
    }

    const index = new Map();
    for (const sourcePage of pageList) {
        if (!sourcePage || sourcePage.status === 'trash') {
            continue;
        }

        const targets = collectReferencedPageIds(sourcePage.blocks, pathToPageId);
        for (const targetId of targets) {
            if (targetId === sourcePage.id) {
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

export function getBacklinks({ targetPageId, pages, viewer } = {}) {
    const pageList = Array.isArray(pages) ? pages : [];
    const pageById = new Map(pageList.map((page) => [page.id, page]));

    const targetPage = pageById.get(targetPageId);
    if (targetPage && !canViewPage(targetPage, viewer)) {
        return [];
    }

    const index = buildBacklinkIndex(pageList);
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
