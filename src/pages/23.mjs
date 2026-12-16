import { canViewPage } from './20.mjs';

const CREATE_DRAFT_ROLES = new Set(['admin', 'administrator', 'editor', 'author', 'contributor']);

function generateUniqueSlug(baseSlug, existingSlugs) {
    const firstCandidate = `${baseSlug}-copy`;
    if (!existingSlugs.has(firstCandidate)) {
        return firstCandidate;
    }

    let suffix = 2;
    while (existingSlugs.has(`${firstCandidate}-${suffix}`)) {
        suffix += 1;
    }
    return `${firstCandidate}-${suffix}`;
}

function nextAvailablePageId(pages) {
    let maxId = 0;
    for (const page of pages) {
        if (typeof page.id === 'number' && Number.isFinite(page.id) && page.id > maxId) {
            maxId = page.id;
        }
    }
    return maxId + 1;
}

export function duplicatePage({ pages, sourcePageId, newPageId, actor, now } = {}) {
    const pageList = Array.isArray(pages) ? pages : [];
    const sourcePage = pageList.find((page) => page.id === sourcePageId);
    if (!sourcePage) {
        return { ok: false, error: 'not_found' };
    }

    if (!actor || !CREATE_DRAFT_ROLES.has(actor.role) || !canViewPage(sourcePage, actor)) {
        return { ok: false, error: 'forbidden' };
    }

    if (sourcePage.parentId != null) {
        const parentPage = pageList.find((page) => page.id === sourcePage.parentId);
        if (parentPage && !canViewPage(parentPage, actor)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const siblingSlugs = new Set(
        pageList
            .filter((page) => (page.parentId ?? null) === (sourcePage.parentId ?? null))
            .map((page) => page.slug),
    );
    const uniqueSlug = generateUniqueSlug(sourcePage.slug, siblingSlugs);
    const timestamp = now ?? new Date().toISOString();
    const assignedId = newPageId ?? nextAvailablePageId(pageList);

    const copiedPage = {
        id: assignedId,
        title: `Copy of ${sourcePage.title}`,
        slug: uniqueSlug,
        parentId: sourcePage.parentId ?? null,
        status: 'draft',
        visibility: sourcePage.visibility ?? 'public',
        allowedUserIds: Array.isArray(sourcePage.allowedUserIds) ? [...sourcePage.allowedUserIds] : [],
        authorId: actor.id ?? null,
        createdAt: timestamp,
        updatedAt: timestamp,
        settings: sourcePage.settings ? structuredClone(sourcePage.settings) : {},
        blocks: Array.isArray(sourcePage.blocks) ? structuredClone(sourcePage.blocks) : [],
    };

    const nextPages = [...pageList.map((page) => structuredClone(page)), copiedPage];

    return {
        ok: true,
        pages: nextPages,
    };
}
