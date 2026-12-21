const CATEGORY_TO_SECTION = Object.freeze({
    guide: 'guides',
    policy: 'policies',
    decision: 'decisions',
});

const VALID_REVIEW_STATUSES = new Set(['verified', 'needs_review']);

function isReadablePage(page, viewerId) {
    if (!page || page.deleted) {
        return false;
    }
    const editors = Array.isArray(page.editors) ? page.editors : [];
    const isEditor = editors.includes(viewerId);
    if (page.passwordProtected && !isEditor && !page.passwordUnlocked) {
        return false;
    }
    if (Array.isArray(page.readers) && page.readers.includes(viewerId)) {
        return true;
    }
    if (Array.isArray(page.grants)) {
        return page.grants.some(
            (grant) =>
                grant &&
                grant.userId === viewerId &&
                !grant.revoked &&
                !grant.expired &&
                ['read', 'view', 'comment', 'edit'].includes(grant.level ?? 'read'),
        );
    }
    return false;
}

function cloneWikiPage(page) {
    if (!page) {
        return null;
    }
    const copy = { ...page };
    if (Array.isArray(page.readers)) {
        copy.readers = [...page.readers];
    }
    if (Array.isArray(page.editors)) {
        copy.editors = [...page.editors];
    }
    return copy;
}

/**
 * Build a capability-filtered wiki index under a chosen root page with hierarchy paths and status counts.
 *
 * @param {object} input
 * @param {string} input.viewerId
 * @param {string} input.rootPageId
 * @param {Array<object>} [input.pages]
 */
export function buildWikiIndex({ viewerId, rootPageId, pages = [] } = {}) {
    const pageById = new Map();
    for (const page of pages) {
        if (page) {
            pageById.set(page.id, page);
        }
    }

    const sections = {
        guides: [],
        policies: [],
        decisions: [],
    };
    const countsByStatus = {
        verified: 0,
        needs_review: 0,
    };

    const rootPage = pageById.get(rootPageId);
    if (!isReadablePage(rootPage, viewerId)) {
        return {
            rootPageId: null,
            rootTitle: null,
            totalPages: 0,
            countsByStatus,
            sections,
        };
    }

    let totalPages = 0;

    for (const page of pages) {
        if (!page || page.id === rootPageId || !isReadablePage(page, viewerId)) {
            continue;
        }

        const sectionKey = CATEGORY_TO_SECTION[page.wikiCategory];
        if (!sectionKey) {
            continue;
        }

        // Walk upward to confirm this page descends from rootPageId without disclosing private ancestor titles.
        const readableChain = [];
        const visited = new Set([page.id]);
        let current = page;
        let reachesRoot = false;

        while (current) {
            if (isReadablePage(current, viewerId)) {
                readableChain.push(current.title);
            }
            if (current.id === rootPageId) {
                reachesRoot = true;
                break;
            }
            if (!current.parentId || visited.has(current.parentId)) {
                break;
            }
            visited.add(current.parentId);
            current = pageById.get(current.parentId);
        }

        if (!reachesRoot) {
            continue;
        }

        readableChain.reverse();

        sections[sectionKey].push({
            id: page.id,
            title: page.title,
            path: readableChain,
            reviewStatus: page.reviewStatus ?? null,
            reviewedBy: page.reviewedBy ?? null,
            reviewedAt: page.reviewedAt ?? null,
        });

        totalPages += 1;
        if (page.reviewStatus === 'verified' || page.reviewStatus === 'needs_review') {
            countsByStatus[page.reviewStatus] += 1;
        }
    }

    return {
        rootPageId: rootPage.id,
        rootTitle: rootPage.title,
        totalPages,
        countsByStatus,
        sections,
    };
}

/**
 * Update the review status of a wiki page if the actor is an authorized editor.
 *
 * @param {object} input
 * @param {string} input.actorId
 * @param {string} input.pageId
 * @param {'verified'|'needs_review'} input.status
 * @param {string} [input.reviewedAt]
 * @param {string|null} [input.note]
 * @param {Array<object>} [input.pages]
 */
export function setWikiReviewStatus({
    actorId,
    pageId,
    status,
    reviewedAt = null,
    note = null,
    pages = [],
} = {}) {
    const targetPage = pages.find((page) => page?.id === pageId);
    if (!targetPage || targetPage.deleted) {
        return {
            ok: false,
            error: 'not_found',
            page: null,
        };
    }

    const clonedPage = cloneWikiPage(targetPage);
    const canEdit = Array.isArray(targetPage.editors) && targetPage.editors.includes(actorId);

    if (!canEdit) {
        return {
            ok: false,
            error: 'forbidden',
            page: clonedPage,
        };
    }

    if (!VALID_REVIEW_STATUSES.has(status)) {
        return {
            ok: false,
            error: 'invalid_status',
            page: clonedPage,
        };
    }

    return {
        ok: true,
        error: null,
        page: {
            ...clonedPage,
            reviewStatus: status,
            reviewedBy: actorId,
            reviewedAt,
            reviewNote: note,
        },
    };
}
