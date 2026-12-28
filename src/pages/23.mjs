import { canViewPage } from './20.mjs';

const CREATE_DRAFT_ROLES = new Set(['admin', 'administrator', 'editor', 'author', 'contributor']);
export const DUPLICATE_META_ALLOWLIST = Object.freeze([
    '_wp_page_template',
    '_thumbnail_id',
    'footnotes',
    '_wp_mem_icon',
    '_wp_mem_visibility',
    '_wp_mem_allowed_user_ids',
]);
const ALLOWED_META_SET = new Set(DUPLICATE_META_ALLOWLIST);

export function filterDuplicateMeta(meta) {
    if (!meta || typeof meta !== 'object') {
        return {};
    }
    const filtered = {};
    for (const [key, value] of Object.entries(meta)) {
        if (ALLOWED_META_SET.has(key)) {
            filtered[key] = structuredClone(value);
        }
    }
    return filtered;
}

function collectBlockIds(blocks, seen = new Set()) {
    if (!Array.isArray(blocks)) {
        return seen;
    }
    for (const block of blocks) {
        if (!block || typeof block !== 'object') {
            continue;
        }
        if (typeof block.blockId === 'string' && block.blockId) {
            seen.add(block.blockId);
        }
        if (typeof block.wpMemBlockId === 'string' && block.wpMemBlockId) {
            seen.add(block.wpMemBlockId);
        }
        if (Array.isArray(block.innerBlocks)) {
            collectBlockIds(block.innerBlocks, seen);
        }
    }
    return seen;
}

function cloneBlocksWithFreshIds(blocks, seen, counter = { n: 1 }) {
    if (!Array.isArray(blocks)) {
        return [];
    }
    const nextFreshId = () => {
        let candidate = `b-copy-${counter.n}`;
        while (seen.has(candidate)) {
            counter.n += 1;
            candidate = `b-copy-${counter.n}`;
        }
        counter.n += 1;
        seen.add(candidate);
        return candidate;
    };

    return blocks.map((rawBlock) => {
        const block = structuredClone(rawBlock);
        if (block && typeof block === 'object') {
            if (typeof block.blockId === 'string' && block.blockId) {
                block.blockId = nextFreshId();
            }
            if (typeof block.wpMemBlockId === 'string' && block.wpMemBlockId) {
                block.wpMemBlockId = nextFreshId();
            }
            if (Array.isArray(block.innerBlocks)) {
                block.innerBlocks = cloneBlocksWithFreshIds(block.innerBlocks, seen, counter);
            }
        }
        return block;
    });
}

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

export function duplicatePage({ pages, sourcePageId, newPageId, actor, now } = /** @type {any} */ ({})) {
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
    const seenBlockIds = collectBlockIds(sourcePage.blocks);
    const clonedBlocks = Array.isArray(sourcePage.blocks)
        ? cloneBlocksWithFreshIds(sourcePage.blocks, seenBlockIds)
        : [];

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
        blocks: clonedBlocks,
    };

    // Preserve only allowlisted metadata; start with independent sharing and discussion state.
    if (sourcePage.meta && typeof sourcePage.meta === 'object') {
        copiedPage.meta = filterDuplicateMeta(sourcePage.meta);
    }

    const nextPages = [...pageList.map((page) => structuredClone(page)), copiedPage];

    return {
        ok: true,
        pages: nextPages,
    };
}
