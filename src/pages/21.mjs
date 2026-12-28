import { canViewPage } from './20.mjs';

function compareSiblingPages(a, b) {
    const orderA = typeof a.menuOrder === 'number' ? a.menuOrder : 0;
    const orderB = typeof b.menuOrder === 'number' ? b.menuOrder : 0;
    if (orderA !== orderB) {
        return orderA - orderB;
    }
    const titleA = typeof a.title === 'string' ? a.title : '';
    const titleB = typeof b.title === 'string' ? b.title : '';
    const titleComparison = titleA.localeCompare(titleB, 'en', { sensitivity: 'base' });
    if (titleComparison !== 0) {
        return titleComparison;
    }
    return String(a.id).localeCompare(String(b.id));
}

export function buildPageTree({ pages, viewer } = /** @type {any} */ ({})) {
    const pageList = Array.isArray(pages) ? pages : [];

    const activePages = pageList.filter((page) => {
        if (!page || page.status === 'trash') {
            return false;
        }
        return viewer ? canViewPage(page, viewer) : true;
    });

    const childrenByParent = new Map();
    for (const page of activePages) {
        const parentKey = page.parentId ?? null;
        if (!childrenByParent.has(parentKey)) {
            childrenByParent.set(parentKey, []);
        }
        childrenByParent.get(parentKey).push(page);
    }

    for (const siblings of childrenByParent.values()) {
        siblings.sort(compareSiblingPages);
    }

    function buildBranch(parentId, parentPath, depth, visited) {
        const siblings = childrenByParent.get(parentId) ?? [];
        const nodes = [];

        for (const page of siblings) {
            if (visited.has(page.id)) {
                continue;
            }
            const nextVisited = new Set(visited);
            nextVisited.add(page.id);

            const path = parentPath ? `${parentPath}/${page.slug}` : `/${page.slug}`;
            const children = buildBranch(page.id, path, depth + 1, nextVisited);

            nodes.push({
                id: page.id,
                title: page.title,
                slug: page.slug,
                parentId: page.parentId ?? null,
                path,
                depth,
                children,
            });
        }

        return nodes;
    }

    return buildBranch(null, '', 0, new Set());
}
