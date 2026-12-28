import { canViewPage } from './20.mjs';

export function buildBreadcrumbs({ pageId, pages, viewer } = /** @type {any} */ ({})) {
    const pageList = Array.isArray(pages) ? pages : [];
    const pageById = new Map(pageList.map((page) => [page.id, page]));

    const currentPage = pageById.get(pageId);
    if (!currentPage || !canViewPage(currentPage, viewer)) {
        return [];
    }

    const reversedTrail = [];
    const visited = new Set();
    let cursor = currentPage;

    while (cursor && !visited.has(cursor.id)) {
        visited.add(cursor.id);
        if (canViewPage(cursor, viewer)) {
            reversedTrail.push({
                pageId: cursor.id,
                title: cursor.title,
                href: cursor.path,
                isCurrent: cursor.id === currentPage.id,
            });
        }
        cursor = cursor.parentId != null ? pageById.get(cursor.parentId) : null;
    }

    return reversedTrail.reverse();
}
