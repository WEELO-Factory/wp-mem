const CATEGORY_TO_SECTION = Object.freeze({
    guide: 'guides',
    policy: 'policies',
    decision: 'decisions',
});

const SECTION_TO_LEGACY_CATEGORY = Object.freeze({
    guides: 'guide',
    policies: 'policy',
    decisions: 'decision',
});

const DEFAULT_SECTIONS = Object.freeze([
    Object.freeze({ key: 'guides', label: 'Guides', legacyCategory: 'guide' }),
    Object.freeze({ key: 'policies', label: 'Policies', legacyCategory: 'policy' }),
    Object.freeze({ key: 'decisions', label: 'Decisions', legacyCategory: 'decision' }),
]);

const VALID_REVIEW_STATUSES = new Set(['verified', 'needs_review']);
const RESERVED_SECTION_KEYS = new Set(['all', 'uncategorized', 'none']);
const RESERVED_SECTION_LABELS = new Set(['all', 'uncategorized']);
const MAX_SECTION_LABEL_LENGTH = 80;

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
    if (Array.isArray(page.wikiSections)) {
        copy.wikiSections = page.wikiSections.map((sec) => ({ ...sec }));
    }
    return copy;
}

function normalizeLabel(raw) {
    if (typeof raw !== 'string' && typeof raw !== 'number') {
        return '';
    }
    return String(raw).replace(/\s+/g, ' ').trim();
}

function sanitizeKey(raw) {
    return String(raw || '')
        .toLowerCase()
        .replace(/[^a-z0-9_-]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

function getSectionsForHome(homePage) {
    if (!homePage || !Array.isArray(homePage.wikiSections)) {
        return DEFAULT_SECTIONS.map((sec) => ({ ...sec }));
    }
    return homePage.wikiSections.map((sec) => ({
        key: sec.key,
        label: sec.label,
        legacyCategory: SECTION_TO_LEGACY_CATEGORY[sec.key] ?? null,
    }));
}

function findSectionDef(input, definitions) {
    const raw = sanitizeKey(input);
    if (!raw || RESERVED_SECTION_KEYS.has(raw)) {
        return null;
    }
    const mapped = CATEGORY_TO_SECTION[raw] ?? raw;
    return definitions.find((def) => def.key === mapped || def.key === raw) ?? null;
}

function resolvePageSectionForHome(page, homePage, definitions, pageById) {
    const raw = page?.wikiCategory;
    if (!raw) {
        return null;
    }
    const matched = findSectionDef(raw, definitions);
    if (!matched) {
        return null;
    }
    if (page.wikiSectionHome && homePage && page.wikiSectionHome !== homePage.id) {
        const oldHome = pageById.get(page.wikiSectionHome);
        const oldDefs = getSectionsForHome(oldHome);
        const oldMatch = findSectionDef(raw, oldDefs);
        if (
            !oldMatch ||
            oldMatch.key !== matched.key ||
            oldMatch.label.toLowerCase() !== matched.label.toLowerCase()
        ) {
            return null;
        }
    }
    return matched;
}

/**
 * Build a capability-filtered wiki index under a chosen root page with hierarchy paths and status counts.
 *
 * Preserves legacy default sections and curated behavior for legacy roots, while supporting
 * per-handbook custom sections and automatic uncategorized pages on opted-in wiki homes.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {string} [input.rootPageId]
 * @param {Array<Record<string, any>>} [input.pages]
 * @param {string} [input.section]
 */
export function buildWikiIndex({ viewerId, rootPageId, pages = [], section = 'all' } = /** @type {any} */ ({})) {
    const pageById = new Map();
    for (const page of pages) {
        if (page) {
            pageById.set(page.id, page);
        }
    }

    const defaultSectionsMap = {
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
            sections: defaultSectionsMap,
        };
    }

    const isExplicitHome = Boolean(rootPage.wikiHome);
    const hasCustomSections = Array.isArray(rootPage.wikiSections);
    const definitions = getSectionsForHome(rootPage);
    const sections = {};
    for (const def of definitions) {
        sections[def.key] = [];
    }
    if (isExplicitHome) {
        sections.uncategorized = [];
    }

    const filterRaw = sanitizeKey(section);
    const filterKey = !filterRaw || filterRaw === 'all' ? 'all' : (CATEGORY_TO_SECTION[filterRaw] ?? filterRaw);

    let totalPages = 0;

    for (const page of pages) {
        if (!page || page.id === rootPageId || page.wikiHome || !isReadablePage(page, viewerId)) {
            continue;
        }

        // Walk upward to confirm this page descends from rootPageId without disclosing private ancestor titles
        // or crossing a nested wiki home.
        const readableChain = [];
        const visited = new Set([page.id]);
        let current = page;
        let reachesRoot = false;

        while (current) {
            if (current.id !== rootPageId && current.id !== page.id && current.wikiHome) {
                break;
            }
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

        const matched = resolvePageSectionForHome(page, rootPage, definitions, pageById);
        let sectionKey = matched ? matched.key : null;
        if (!sectionKey) {
            if (!isExplicitHome) {
                continue;
            }
            sectionKey = 'uncategorized';
        }

        if (filterKey !== 'all' && filterKey !== sectionKey) {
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

    const result = {
        rootPageId: rootPage.id,
        rootTitle: rootPage.title,
        totalPages,
        countsByStatus,
        sections,
    };

    if (isExplicitHome || hasCustomSections) {
        result.sectionDefinitions = definitions.map((def) => ({
            key: def.key,
            label: def.label,
            count: (sections[def.key] || []).length,
        }));
    }

    return result;
}

/**
 * Add, rename, or remove a custom section on a single wiki handbook without affecting other handbooks (#498).
 *
 * @param {object} [input]
 * @param {string} [input.actorId]
 * @param {string} [input.rootPageId]
 * @param {'add'|'rename'|'remove'} [input.action]
 * @param {string} [input.label]
 * @param {string} [input.sectionKey]
 * @param {Array<Record<string, any>>} [input.pages]
 */
export function manageWikiSections({ actorId, rootPageId, action, label = '', sectionKey = '', pages = [] } = /** @type {any} */ ({})) {
    const cloned = pages.map(cloneWikiPage);
    const pageById = new Map(cloned.map((p) => [p.id, p]));
    const home = pageById.get(rootPageId);

    if (!home || home.deleted) {
        return { ok: false, error: 'not_found', pages: cloned };
    }
    const canEdit = Array.isArray(home.editors) && home.editors.includes(actorId);
    if (!canEdit) {
        return { ok: false, error: 'forbidden', pages: cloned };
    }

    const defs = getSectionsForHome(home).map((d) => ({ key: d.key, label: d.label }));

    if (action === 'add') {
        const cleanLabel = normalizeLabel(label);
        if (!cleanLabel || cleanLabel.length > MAX_SECTION_LABEL_LENGTH) {
            return { ok: false, error: 'invalid_section_name', pages: cloned };
        }
        if (RESERVED_SECTION_LABELS.has(cleanLabel.toLowerCase())) {
            return { ok: false, error: 'reserved_section_name', pages: cloned };
        }
        if (defs.some((d) => d.label.toLowerCase() === cleanLabel.toLowerCase())) {
            return { ok: false, error: 'duplicate_section_name', pages: cloned };
        }
        let baseKey = sanitizeKey(cleanLabel);
        if (!baseKey || RESERVED_SECTION_KEYS.has(baseKey) || CATEGORY_TO_SECTION[baseKey]) {
            baseKey = `section-${defs.length + 1}`;
        }
        let nextKey = baseKey;
        let suffix = 2;
        while (defs.some((d) => d.key === nextKey) || RESERVED_SECTION_KEYS.has(nextKey)) {
            nextKey = `${baseKey}-${suffix}`;
            suffix += 1;
        }
        defs.push({ key: nextKey, label: cleanLabel });
        home.wikiSections = defs;
        return { ok: true, error: null, section: { key: nextKey, label: cleanLabel }, pages: cloned };
    }

    if (action === 'rename') {
        const cleanLabel = normalizeLabel(label);
        if (!cleanLabel || cleanLabel.length > MAX_SECTION_LABEL_LENGTH) {
            return { ok: false, error: 'invalid_section_name', pages: cloned };
        }
        if (RESERVED_SECTION_LABELS.has(cleanLabel.toLowerCase())) {
            return { ok: false, error: 'reserved_section_name', pages: cloned };
        }
        const rawKey = sanitizeKey(sectionKey);
        const mappedKey = CATEGORY_TO_SECTION[rawKey] ?? rawKey;
        const idx = defs.findIndex((d) => d.key === mappedKey || d.key === rawKey);
        if (idx < 0) {
            return { ok: false, error: 'section_not_found', pages: cloned };
        }
        if (defs.some((d, i) => i !== idx && d.label.toLowerCase() === cleanLabel.toLowerCase())) {
            return { ok: false, error: 'duplicate_section_name', pages: cloned };
        }
        defs[idx] = { key: defs[idx].key, label: cleanLabel };
        home.wikiSections = defs;
        return { ok: true, error: null, section: defs[idx], pages: cloned };
    }

    if (action === 'remove') {
        const rawKey = sanitizeKey(sectionKey);
        const mappedKey = CATEGORY_TO_SECTION[rawKey] ?? rawKey;
        const idx = defs.findIndex((d) => d.key === mappedKey || d.key === rawKey);
        if (idx < 0) {
            return { ok: false, error: 'section_not_found', pages: cloned };
        }
        const [removed] = defs.splice(idx, 1);
        home.wikiSections = defs;

        const legacyAlias = SECTION_TO_LEGACY_CATEGORY[removed.key] ?? '';
        let affectedCount = 0;

        for (const candidate of cloned) {
            if (!candidate || candidate.id === rootPageId || candidate.wikiHome || candidate.deleted) {
                continue;
            }
            // Confirm candidate belongs to this handbook without crossing a nested wiki home.
            let cursor = pageById.get(candidate.parentId);
            const visited = new Set([candidate.id]);
            let belongsToHome = false;
            while (cursor && !visited.has(cursor.id)) {
                if (cursor.id === rootPageId) {
                    belongsToHome = true;
                    break;
                }
                if (cursor.wikiHome) {
                    break;
                }
                visited.add(cursor.id);
                cursor = pageById.get(cursor.parentId);
            }
            if (!belongsToHome) {
                continue;
            }
            if (candidate.wikiCategory === removed.key || (legacyAlias && candidate.wikiCategory === legacyAlias)) {
                if (isReadablePage(candidate, actorId)) {
                    affectedCount += 1;
                }
                candidate.wikiCategory = null;
                candidate.wikiSectionHome = null;
            }
        }

        return { ok: true, error: null, section: removed, affectedCount, pages: cloned };
    }

    return { ok: false, error: 'invalid_action', pages: cloned };
}

/**
 * Assign, change, or clear a page's section independently of review status, authorship, parent, or publish state (#498).
 *
 * @param {object} [input]
 * @param {string} [input.actorId]
 * @param {string} [input.pageId]
 * @param {string|null} [input.section]
 * @param {Array<Record<string, any>>} [input.pages]
 */
export function setWikiPageSection({ actorId, pageId, section = '', pages = [] } = /** @type {any} */ ({})) {
    const cloned = pages.map(cloneWikiPage);
    const pageById = new Map(cloned.map((p) => [p.id, p]));
    const target = pageById.get(pageId);

    if (!target || target.deleted) {
        return { ok: false, error: 'not_found', page: null };
    }
    const canEdit = Array.isArray(target.editors) && target.editors.includes(actorId);
    if (!canEdit) {
        return { ok: false, error: 'forbidden', page: target };
    }

    // Resolve owning wiki home.
    let home = null;
    let cursor = pageById.get(target.parentId);
    const visited = new Set([target.id]);
    while (cursor && !visited.has(cursor.id)) {
        if (cursor.wikiHome || Array.isArray(cursor.wikiSections)) {
            home = cursor;
            break;
        }
        visited.add(cursor.id);
        cursor = pageById.get(cursor.parentId);
    }

    const raw = typeof section === 'string' ? section.trim() : '';
    if (!raw) {
        target.wikiCategory = null;
        target.wikiSectionHome = null;
        return { ok: true, error: null, page: target };
    }

    const defs = getSectionsForHome(home);
    const matched = findSectionDef(raw, defs);
    if (!matched) {
        return { ok: false, error: 'invalid_section', page: target };
    }

    target.wikiCategory = matched.legacyCategory ?? matched.key;
    target.wikiSectionHome = home ? home.id : null;
    return { ok: true, error: null, page: target };
}

/**
 * Move a page to a new parent, clearing its section if the destination wiki has different sections (#498).
 *
 * @param {object} [input]
 * @param {string} [input.pageId]
 * @param {string|null} [input.newParentId]
 * @param {Array<Record<string, any>>} [input.pages]
 */
export function moveWikiPage({ pageId, newParentId, pages = [] } = /** @type {any} */ ({})) {
    const cloned = pages.map(cloneWikiPage);
    const pageById = new Map(cloned.map((p) => [p.id, p]));
    const target = pageById.get(pageId);
    if (!target || target.deleted) {
        return { ok: false, error: 'not_found', pages: cloned };
    }

    const findHomeForParent = (parentId) => {
        let cursor = pageById.get(parentId);
        const visited = new Set();
        while (cursor && !visited.has(cursor.id)) {
            if (cursor.wikiHome || Array.isArray(cursor.wikiSections)) {
                return cursor;
            }
            visited.add(cursor.id);
            cursor = pageById.get(cursor.parentId);
        }
        return null;
    };

    const oldHome = findHomeForParent(target.parentId);
    const newHome = findHomeForParent(newParentId);
    target.parentId = newParentId;

    if (target.wikiCategory && newHome) {
        const sourceHome = oldHome || (target.wikiSectionHome ? pageById.get(target.wikiSectionHome) : null);
        if (!sourceHome || sourceHome.id !== newHome.id) {
            const newDefs = getSectionsForHome(newHome);
            const newMatch = findSectionDef(target.wikiCategory, newDefs);
            let compatible = false;
            if (newMatch) {
                if (sourceHome) {
                    const oldMatch = findSectionDef(target.wikiCategory, getSectionsForHome(sourceHome));
                    compatible = Boolean(
                        oldMatch &&
                            oldMatch.key === newMatch.key &&
                            oldMatch.label.toLowerCase() === newMatch.label.toLowerCase(),
                    );
                } else {
                    compatible = true;
                }
            }
            if (compatible) {
                target.wikiSectionHome = newHome.id;
            } else {
                target.wikiCategory = null;
                target.wikiSectionHome = null;
            }
        }
    }

    return { ok: true, error: null, page: target, pages: cloned };
}

/**
 * Update the review status of a wiki page if the actor is an authorized editor.
 *
 * @param {object} [input]
 * @param {string} [input.actorId]
 * @param {string} [input.pageId]
 * @param {'verified'|'needs_review'} [input.status]
 * @param {string} [input.reviewedAt]
 * @param {string|null} [input.note]
 * @param {Array<Record<string, any>>} [input.pages]
 */
export function setWikiReviewStatus({
    actorId,
    pageId,
    status,
    reviewedAt = null,
    note = null,
    pages = [],
} = /** @type {any} */ ({})) {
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
} = /** @type {any} */ ({})) {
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
