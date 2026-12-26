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

function compareInventoryEntries(a, b, sortBy, sortDirection) {
    const dir = sortDirection === 'desc' ? -1 : 1;
    const cmpText = (x, y) => String(x || '').localeCompare(String(y || ''), undefined, { sensitivity: 'base' });

    if (sortBy === 'reviewedAt') {
        const va = a.reviewedAt || '';
        const vb = b.reviewedAt || '';
        if (va !== vb) {
            if (!va) return 1;
            if (!vb) return -1;
            return (va < vb ? -1 : 1) * dir;
        }
    } else if (sortBy === 'reviewStatus') {
        const order = { needs_review: 0, '': 1, verified: 2 };
        const ra = order[a.reviewStatus || ''] ?? 1;
        const rb = order[b.reviewStatus || ''] ?? 1;
        if (ra !== rb) return (ra - rb) * dir;
    } else if (sortBy === 'owner') {
        const va = a.ownerName || '';
        const vb = b.ownerName || '';
        if (va || vb) {
            if (!va) return 1;
            if (!vb) return -1;
            const c = cmpText(va, vb);
            if (c !== 0) return c * dir;
        }
    } else if (sortBy === 'reviewer') {
        const va = a.reviewedBy || '';
        const vb = b.reviewedBy || '';
        if (va || vb) {
            if (!va) return 1;
            if (!vb) return -1;
            const c = cmpText(va, vb);
            if (c !== 0) return c * dir;
        }
    } else if (sortBy === 'section') {
        const c = cmpText(a.section, b.section);
        if (c !== 0) return c * dir;
    } else if (sortBy === 'path') {
        const c = cmpText((a.path || []).join(' / '), (b.path || []).join(' / '));
        if (c !== 0) return c * dir;
    } else if (sortBy === 'title') {
        const c = cmpText(a.title, b.title);
        if (c !== 0) return c * dir;
    }

    const titleTie = cmpText(a.title, b.title);
    if (titleTie !== 0) return titleTie;
    return String(a.id).localeCompare(String(b.id));
}

/**
 * Query a capability-filtered wiki inventory (All pages / Pages I own) with
 * uncategorized and unreviewed inclusion, distinct owner vs reviewer attribution,
 * permission-filtered owner/section facets, sorting, counts, and pagination (#38, #497).
 */
export function queryWikiInventory({
    viewerId,
    rootPageId,
    view = 'all_pages',
    query = '',
    ownerId = null,
    ownedByMe = false,
    section = '',
    reviewStatus = '',
    sortBy = 'title',
    sortDirection = 'asc',
    page = 1,
    perPage = 20,
    pages = [],
} = {}) {
    const pageById = new Map();
    for (const candidate of pages) {
        if (candidate) {
            pageById.set(candidate.id, candidate);
        }
    }

    const effectivePerPage = Math.max(1, Math.min(100, Number(perPage) || 20));
    const rootPage = pageById.get(rootPageId);
    if (!isReadablePage(rootPage, viewerId)) {
        return {
            rootPageId: null,
            rootTitle: null,
            view,
            totalPages: 0,
            unreviewedCount: 0,
            countsByStatus: { verified: 0, needs_review: 0 },
            owners: [],
            items: [],
            pagination: {
                page: 1,
                perPage: effectivePerPage,
                totalItems: 0,
                totalPages: 1,
                hasMore: false,
            },
        };
    }

    // Identify all wiki home boundaries so outer inventories never enter another wiki's subtree (#492).
    const wikiHomeIds = new Set();
    for (const candidate of pages) {
        if (candidate && (candidate.isWikiHome || candidate.id === rootPageId)) {
            wikiHomeIds.add(candidate.id);
        }
    }

    // Object-level permissions applied BEFORE generating rows, owner choices, totals, or pagination.
    // Never cross a restricted ancestor or enter another wiki home's subtree; include a readable nested
    // home itself while keeping its descendants scoped strictly to that nested home.
    const readableMembers = [];
    for (const candidate of pages) {
        if (!candidate || candidate.id === rootPageId || !isReadablePage(candidate, viewerId)) {
            continue;
        }
        const readableChain = [candidate.title];
        const visited = new Set([candidate.id]);
        let parentId = candidate.parentId;
        let reachesRoot = false;
        while (parentId && !visited.has(parentId)) {
            visited.add(parentId);
            const ancestor = pageById.get(parentId);
            if (!ancestor || !isReadablePage(ancestor, viewerId)) {
                break;
            }
            readableChain.push(ancestor.title);
            if (parentId === rootPageId) {
                reachesRoot = true;
                break;
            }
            if (wikiHomeIds.has(parentId)) {
                break;
            }
            parentId = ancestor.parentId;
        }
        if (!reachesRoot) {
            continue;
        }
        readableChain.reverse();
        const resolvedSection = CATEGORY_TO_SECTION[candidate.wikiCategory] || candidate.section || 'uncategorized';
        const canReview = Array.isArray(candidate.editors) && candidate.editors.includes(viewerId);
        readableMembers.push({
            id: candidate.id,
            title: candidate.title,
            path: readableChain,
            ownerId: candidate.ownerId ?? null,
            ownerName: candidate.ownerName ?? null,
            section: resolvedSection,
            reviewStatus: candidate.reviewStatus ?? null,
            reviewedBy: candidate.reviewedBy ?? null,
            reviewedAt: candidate.reviewedAt ?? null,
            canReview,
        });
    }

    // Derive owner choices strictly from readable members.
    const ownersMap = new Map();
    for (const member of readableMembers) {
        if (member.ownerId && member.ownerName) {
            ownersMap.set(member.ownerId, { id: member.ownerId, name: member.ownerName });
        }
    }
    const owners = Array.from(ownersMap.values()).sort((a, b) =>
        a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }),
    );

    const normalizedSection = CATEGORY_TO_SECTION[section] || section;
    const onlyOwned = Boolean(ownedByMe || view === 'owned');
    const searchNeedle = String(query || '').trim().toLowerCase();

    const matched = [];
    const countsByStatus = { verified: 0, needs_review: 0 };
    let unreviewedCount = 0;

    for (const member of readableMembers) {
        if (onlyOwned && member.ownerId !== viewerId) {
            continue;
        }
        if (ownerId && member.ownerId !== ownerId) {
            continue;
        }
        if (normalizedSection && normalizedSection !== 'all' && member.section !== normalizedSection) {
            continue;
        }
        if (reviewStatus === 'verified' && member.reviewStatus !== 'verified') {
            continue;
        }
        if (reviewStatus === 'needs_review' && member.reviewStatus !== 'needs_review') {
            continue;
        }
        if (reviewStatus === 'unreviewed' && member.reviewStatus) {
            continue;
        }
        if (searchNeedle) {
            const haystack = [
                member.title,
                member.path.join(' / '),
                member.ownerName || '',
                member.section,
                member.reviewedBy || '',
            ]
                .join(' ')
                .toLowerCase();
            if (!haystack.includes(searchNeedle)) {
                continue;
            }
        }

        matched.push(member);
        if (member.reviewStatus === 'verified' || member.reviewStatus === 'needs_review') {
            countsByStatus[member.reviewStatus] += 1;
        } else {
            unreviewedCount += 1;
        }
    }

    const sorted = [...matched].sort((a, b) => compareInventoryEntries(a, b, sortBy, sortDirection));
    const totalItems = sorted.length;
    const totalPages = totalItems > 0 ? Math.ceil(totalItems / effectivePerPage) : 1;
    const currentPage = Math.min(Math.max(1, Number(page) || 1), totalPages);
    const offset = (currentPage - 1) * effectivePerPage;
    const items = sorted.slice(offset, offset + effectivePerPage);

    return {
        rootPageId: rootPage.id,
        rootTitle: rootPage.title,
        view,
        totalPages: totalItems,
        unreviewedCount,
        countsByStatus,
        owners,
        items,
        pagination: {
            page: currentPage,
            perPage: effectivePerPage,
            totalItems,
            totalPages,
            hasMore: currentPage < totalPages,
        },
    };
}
