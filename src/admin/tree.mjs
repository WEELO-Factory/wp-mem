/**
 * Accessible Notion-like sidebar navigation tree, favorites, and recents for wp-mem (#81).
 *
 * Pure state helpers are safe to import in Node without any DOM or window globals.
 */

export const personalSectionNote =
    'Unshared drafts and private items. Site Administrators and Editors can still access them through their WordPress role.';

// A write that overlaps a read can include revoked titles, even on first load.
// Missing IDs can also be readable records outside the hierarchy. In that case
// keep the permission-checked tree and ask WordPress for a post-write snapshot.
function mergeTreeFields(snapshot, tree, fields) {
    if (!snapshot?.pages || snapshot.pages !== tree.pages) {
        const readable = new Set();
        for (const key of ['pages', 'pinItems', 'recents', 'wikiHomes']) {
            for (const item of tree[key] || []) readable.add(item.id);
        }
        for (const key of ['pins', 'expanded', 'pinItems', 'recents', 'wikiHomes']) {
            if (fields[key]?.some((item) => !readable.has(item.id ?? item))) return null;
        }
        if (fields.lastPageId && !readable.has(fields.lastPageId)) return null;
    }
    return { ...tree, ...fields };
}

// Each successful sidebar write replaces only its own fields. Compare them
// with the start of the read so an older response cannot undo the write.
export function reconcileTreeRefresh(snapshot = {}, current, response) {
    if (!current || current === snapshot) return response;
    const fields = {};
    for (const field of ['expanded', 'pins', 'pinItems', 'recents', 'lastPageId', 'wikiHomes']) {
        if (current[field] !== snapshot[field]) fields[field] = current[field];
    }
    return mergeTreeFields(snapshot, response, fields);
}

export function treeAccessDenied(error) {
    const status = Number(error?.data?.status ?? error?.status);
    return status === 401 || status === 403;
}

export function databaseNavigation(directory, saved, revision) {
    if (!directory.pending && directory.data) return directory.data;
    if (treeAccessDenied(directory.error) || saved?.revision !== revision) return undefined;
    return saved?.data;
}

function acceptOrRecheck(state, tree, merged) {
    if (merged) return { ...state, data: merged };
    // Keep the current epoch so other pending writes still reach the sidebar.
    return { epoch: state.epoch, retryId: state.retryId + 1, data: tree };
}

// Ordinary page changes advance the revision of the last full read. Only a
// reset that clears the tree invalidates outstanding writes from that epoch.
export function reduceSidebarTree(state, action) {
    const { epoch, retryId } = state;
    if (action.type === 'retry') return { epoch: epoch + 1, retryId: retryId + 1 };
    if (action.epoch !== epoch) return state;

    switch (action.type) {
        case 'patch':
            if (state.error) return state;
            // A visit can be recorded before the initial page list arrives.
            if (!state.data) return { ...state, pendingFields: { ...state.pendingFields, ...action.fields } };
            return acceptOrRecheck(state, state.data, mergeTreeFields(action.snapshot, state.data, action.fields));
        case 'loaded':
            return acceptOrRecheck(
                { epoch, retryId, revision: action.revision },
                action.data,
                reconcileTreeRefresh(action.snapshot, state.data ?? state.pendingFields, action.data)
            );
        case 'failed':
            if (state.data && !treeAccessDenied(action.error)) return { ...state, revision: action.revision };
            return { epoch: epoch + 1, retryId, error: action.error };
        default:
            return state;
    }
}

function isInternalPublication(item) {
    return item.status === 'private' && item.visibility === 'internal';
}

export function publicationLabel(item) {
    return item.statusLabel || (isInternalPublication(item) ? 'Published' : item.status);
}

// The Shared section also includes other authors' drafts visible through a WordPress role.
export function sharingLabel(item, { detail = false } = {}) {
    if (isInternalPublication(item)) return 'Internal';
    if (detail && item.status === 'publish' && item.visibility === 'public' && !item.passwordProtected) return 'Public';
    if (item.status === 'publish' || item.postType === 'wp_mem_record' || typeof item.hasShares !== 'boolean') return '';
    if (detail && item.status === 'draft') {
        return item.hasShares
            ? 'Shared with others directly or by link'
            : 'Not shared (visible to the owner and workspace editors)';
    }
    return item.hasShares ? 'Shared' : 'Not shared';
}

export function emptyDraftLabel(item) {
    if (!item || !item.isEmptyDraft || item.postType === 'wp_mem_record') return '';
    if (item.status && item.status !== 'draft') return '';
    return 'Empty draft';
}

export function wikiRootOption(item) {
    return { label: [titleOf(item), emptyDraftLabel(item)].filter(Boolean).join(' — '), value: String(item.id) };
}

export function titleOf(item) {
    return item.title || '(Untitled)';
}

export function pageRowParts(item, { recent = false, emptyDraft = false } = {}) {
    const parts = [
        emptyDraft && emptyDraftLabel(item),
        recent && sharingLabel(item),
    ].filter(Boolean);
    return { title: titleOf(item), suffix: parts.length ? ' · ' + parts.join(' · ') : '' };
}

export function recentPageLabel(item) {
    const { title, suffix } = pageRowParts(item, { recent: true, emptyDraft: true });
    return title + suffix;
}

export function recentPageControls(recents = [], onOpen) {
    return recents.map((item) => ({ title: recentPageLabel(item), onClick: () => onOpen(item.id) }));
}

/**
 * Determine whether a keyboard event on a tree parent should expand or collapse its branch (#29).
 *
 * Coordinates with WordPress NavigableMenu without moving focus unexpectedly.
 *
 * @param {{ key?: string, hasChildren?: boolean, expanded?: boolean, dir?: string, altKey?: boolean, ctrlKey?: boolean, metaKey?: boolean, shiftKey?: boolean }} input
 * @returns {'expand'|'collapse'|null}
 */
export function disclosureKeyAction({
    key = '',
    hasChildren = false,
    expanded = false,
    dir = 'ltr',
    altKey = false,
    ctrlKey = false,
    metaKey = false,
    shiftKey = false,
} = {}) {
    if (!hasChildren || altKey || ctrlKey || metaKey || shiftKey) {
        return null;
    }
    const isRtl = String(dir).toLowerCase() === 'rtl';
    const expandKey = isRtl ? 'ArrowLeft' : 'ArrowRight';
    const collapseKey = isRtl ? 'ArrowRight' : 'ArrowLeft';
    if (key === expandKey && !expanded) {
        return 'expand';
    }
    if (key === collapseKey && expanded) {
        return 'collapse';
    }
    return null;
}

function breakParentCycles(list, parentOf) {
    for (const page of list) {
        const seen = new Set([page.id]);
        let cursor = parentOf.get(page.id);
        while (cursor !== 0 && cursor !== undefined) {
            if (seen.has(cursor)) {
                parentOf.set(page.id, 0);
                break;
            }
            seen.add(cursor);
            cursor = parentOf.get(cursor);
        }
    }
}

/**
 * Resolve valid parent pointers for a page list, promoting orphaned or cyclical
 * nodes to root (0) so every accessible page remains reachable.
 *
 * @param {Array<{ id: number|string, parent?: number|string|null, parentId?: number|string|null } & Record<string, any>>} pages
 * @returns {{ list: Array<{ id: number|string, parent?: number|string|null, parentId?: number|string|null } & Record<string, any>>, byId: Map<any, { id: number|string } & Record<string, any>>, parentOf: Map<any, any>, childrenByParent: Map<any, Array<{ id: number|string } & Record<string, any>>> }}
 */
function indexPages(pages) {
    const list = [];
    const byId = new Map();

    if (Array.isArray(pages)) {
        for (const page of pages) {
            if (!page || page.id === undefined || page.id === null || byId.has(page.id)) {
                continue;
            }
            byId.set(page.id, page);
            list.push(page);
        }
    }

    const parentOf = new Map();
    for (const page of list) {
        const rawParent = page.parent ?? page.parentId ?? 0;
        const hasValidParent = rawParent !== 0 && rawParent !== null && rawParent !== page.id && byId.has(rawParent);
        parentOf.set(page.id, hasValidParent ? rawParent : 0);
    }

    breakParentCycles(list, parentOf);

    const childrenByParent = new Map();
    childrenByParent.set(0, []);
    for (const page of list) {
        const parentId = parentOf.get(page.id);
        let bucket = childrenByParent.get(parentId);
        if (!bucket) {
            bucket = [];
            childrenByParent.set(parentId, bucket);
        }
        bucket.push(page);
    }

    return { list, byId, parentOf, childrenByParent };
}

/**
 * Return the ordered ancestor IDs (nearest parent first) for a given page ID.
 *
 * @param {Array<{id: number|string, parent?: number|string|null}>} pages
 * @param {number|string|null} pageId
 * @returns {Array<number|string>}
 */
export function ancestorIds(pages, pageId) {
    if (pageId === undefined || pageId === null || pageId === 0) {
        return [];
    }
    const { byId, parentOf } = indexPages(pages);
    if (!byId.has(pageId)) {
        return [];
    }

    const ancestors = [];
    const seen = new Set([pageId]);
    let cursor = parentOf.get(pageId);
    while (cursor !== 0 && cursor !== undefined && !seen.has(cursor)) {
        seen.add(cursor);
        ancestors.push(cursor);
        cursor = parentOf.get(cursor);
    }
    return ancestors;
}

/**
 * Build flattened visible tree rows for the sidebar from accessible pages,
 * active page ID, saved expanded branch IDs, and explicitly collapsed ancestors.
 *
 * - Automatically expands ancestors of `current` unless explicitly collapsed in `collapsed`.
 * - Keeps readable pages whose parent is missing at depth 0.
 * - Hides descendants of collapsed branches.
 *
 * @param {{ pages?: Array<{ id: number|string, parent?: number|string } & Record<string, any>>, current?: number|string|null, expanded?: Array<number|string>, collapsed?: Array<number|string> }} [input]
 * @returns {Array<{ id: number|string, depth: number, active: boolean, expanded: boolean }>}
 */
export function sidebarRows({ pages = [], current = null, expanded = [], collapsed = [] } = {}) {
    const { byId, parentOf, childrenByParent } = indexPages(pages);
    const collapsedSet = new Set(Array.isArray(collapsed) ? collapsed : []);

    const expandedSet = new Set();
    if (Array.isArray(expanded)) {
        for (const id of expanded) {
            if (byId.has(id) && !collapsedSet.has(id)) {
                expandedSet.add(id);
            }
        }
    }

    if (current !== null && current !== undefined && byId.has(current)) {
        const seen = new Set([current]);
        let cursor = parentOf.get(current);
        while (cursor !== 0 && cursor !== undefined && !seen.has(cursor)) {
            seen.add(cursor);
            if (!collapsedSet.has(cursor)) {
                expandedSet.add(cursor);
            }
            cursor = parentOf.get(cursor);
        }
    }

    const rows = [];
    const walk = (parentId, depth) => {
        const children = childrenByParent.get(parentId);
        if (!children || children.length === 0) {
            return;
        }
        for (const page of children) {
            const subChildren = childrenByParent.get(page.id);
            const hasChildren = Boolean(subChildren && subChildren.length > 0);
            const isExpanded = hasChildren && expandedSet.has(page.id);

            rows.push({
                id: page.id,
                depth,
                active: current !== null && current !== undefined && page.id === current,
                expanded: isExpanded,
            });

            if (isExpanded) {
                walk(page.id, depth + 1);
            }
        }
    };

    walk(0, 0);
    return rows;
}

/**
 * Filter pinned favorite IDs to currently visible pages, removing duplicates
 * and stale IDs while preserving the user's original pin order.
 *
 * @template {number|string} [T=number|string]
 * @param {{ pins?: Array<T>, visible?: Array<T> }} [input]
 * @returns {Array<T>}
 */
export function visiblePins({ pins = [], visible = [] } = {}) {
    const visibleSet = new Set(Array.isArray(visible) ? visible : []);
    const seen = new Set();
    const result = [];

    if (Array.isArray(pins)) {
        for (const id of pins) {
            if (visibleSet.has(id) && !seen.has(id)) {
                seen.add(id);
                result.push(id);
            }
        }
    }

    return result;
}

/**
 * Partition accessible pages into shared and personal sidebar sections.
 *
 * @param {Array<{ id?: number|string, section?: string } & Record<string, any>>} pages
 * @returns {{ shared: Array<Record<string, any>>, personal: Array<Record<string, any>> }}
 */
export function partitionPages(pages = []) {
    const shared = [];
    const personal = [];
    if (!Array.isArray(pages)) {
        return { shared, personal };
    }
    for (const page of pages) {
        if (!page || page.id === undefined || page.id === null) {
            continue;
        }
        if (page.section === 'personal') {
            personal.push(page);
        } else {
            shared.push(page);
        }
    }
    return { shared, personal };
}

/**
 * Reconcile a user's recent visits against currently accessible IDs, newest first,
 * without duplicates.
 *
 * @param {Array<number | ({ id?: number|string, visitedAt?: number } & Record<string, any>)>} recents
 * @param {Iterable<number>} visibleIds
 * @param {number} limit
 * @returns {Array<{ id: number, visitedAt: number } & Record<string, any>>}
 */
export function reconcileRecents(recents = [], visibleIds = [], limit = 15) {
    const allowed = new Set(visibleIds);
    const byId = new Map();

    if (Array.isArray(recents)) {
        for (const entry of recents) {
            const isEntryObj = typeof entry === 'object' && entry !== null;
            const id = isEntryObj ? entry.id : entry;
            if (typeof id !== 'number' || !allowed.has(id)) {
                continue;
            }
            const visitedAt = isEntryObj ? Number(entry.visitedAt) || 0 : 0;
            const prev = byId.get(id);
            if (!prev || visitedAt > (Number(prev.visitedAt) || 0)) {
                byId.set(id, isEntryObj ? { ...entry, id, visitedAt } : { id, visitedAt });
            }
        }
    }

    return Array.from(byId.values())
        .sort((a, b) => (b.visitedAt || 0) - (a.visitedAt || 0))
        .slice(0, limit);
}

/**
 * Move or insert a visited page at the top of a recent visits list without duplicates.
 *
 * Keeps the newly visited entry first when timestamps are equal (#32).
 *
 * @param {Array<{ id?: number|string, visitedAt?: number } & Record<string, any>>} recents
 * @param {{ id?: number|string, visitedAt?: number } & Record<string, any>} entry
 * @param {number} limit
 * @returns {Array<{ id?: number|string, visitedAt?: number } & Record<string, any>>}
 */
export function recordRecentVisit(recents = [], entry, limit = 15) {
    if (!entry || !entry.id) {
        return Array.isArray(recents) ? [...recents] : [];
    }
    const visitedAt =
        entry.visitedAt !== undefined && entry.visitedAt !== null
            ? Number(entry.visitedAt) || 0
            : Math.floor(Date.now() / 1000);
    /** @type {Array<{ id?: number|string, visitedAt?: number } & Record<string, any>>} */
    const next = [{ ...entry, visitedAt }];
    if (Array.isArray(recents)) {
        for (const item of recents) {
            if (item && item.id !== entry.id) {
                next.push(item);
            }
        }
    }
    return next
        .sort((a, b) => (Number(b.visitedAt) || 0) - (Number(a.visitedAt) || 0))
        .slice(0, limit);
}

/**
 * Compute updated saved expanded IDs and session-collapsed ancestor overrides
 * from the branch's currently displayed open state (#29).
 *
 * Prevents collapsing an auto-expanded ancestor from saving the opposite preference.
 *
 * @param {{ expanded?: Array<number>, collapsed?: Array<number>, pageId: number, isOpen: boolean }} input
 * @returns {{ expanded: Array<number>, collapsed: Array<number>, open: boolean }}
 */
export function toggleBranchState({ expanded = [], collapsed = [], pageId, isOpen }) {
    const open = !isOpen;
    const savedList = Array.isArray(expanded) ? expanded.filter((id) => id !== pageId) : [];
    const collapsedList = Array.isArray(collapsed) ? collapsed.filter((id) => id !== pageId) : [];

    if (open) {
        if (pageId > 0) {
            savedList.push(pageId);
        }
    } else if (pageId > 0) {
        collapsedList.push(pageId);
    }

    return { expanded: savedList, collapsed: collapsedList, open };
}

/**
 * Build favorite sidebar rows with active state linked to the current route (#31, #414).
 *
 * Resolves directly from API-provided pinItems outside the ordinary page tree and
 * removes duplicate IDs while preserving order.
 *
 * @param {{ pinItems?: Array<{ id?: number|string } & Record<string, any>>, current?: number|string|null }} [input]
 * @returns {Array<Record<string, any>>}
 */
export function favoriteRows({ pinItems = [], current = null } = {}) {
    if (!Array.isArray(pinItems)) {
        return [];
    }
    const seen = new Set();
    const rows = [];
    for (const item of pinItems) {
        if (!item || item.id === undefined || item.id === null || seen.has(item.id)) {
            continue;
        }
        seen.add(item.id);
        rows.push({
            ...item,
            active: current !== null && current !== undefined && current !== 0 && item.id === current,
        });
    }
    return rows;
}

/**
 * Idempotently set pinned state for a single visible page ID without disturbing pin order (#31).
 *
 * @param {Array<number>} pins
 * @param {number} pageId
 * @param {boolean} pinned
 * @param {Array<number>} visible
 * @returns {Array<number>}
 */
export function setPinState(pins = [], pageId, pinned, visible = []) {
    const cleaned = visiblePins({ pins, visible });
    if (!pinned) {
        return cleaned.filter((id) => id !== pageId);
    }
    if (cleaned.includes(pageId)) {
        return cleaned;
    }
    if (visible.includes(pageId)) {
        return [...cleaned, pageId];
    }
    return cleaned;
}

/**
 * Evaluate effective sharing state across grants and live share links (#30).
 *
 * @param {{ grants?: Array<Record<string, any>>, links?: Array<Record<string, any>>, ownerId?: number|string, pageId?: number|string, now?: number }} [input]
 * @returns {boolean}
 */
export function hasEffectiveSharing({
    grants = [],
    links = [],
    ownerId = 0,
    pageId = 0,
    now = Math.floor(Date.now() / 1000),
} = {}) {
    const validLevel = (level) => {
        const normalized = String(level || '').trim().toLowerCase();
        return normalized === 'read' || normalized === 'view' || normalized === 'comment' || normalized === 'edit';
    };

    if (Array.isArray(grants)) {
        for (const grant of grants) {
            if (!grant || typeof grant !== 'object') continue;
            if (pageId && grant.page_id !== undefined && grant.page_id !== pageId) continue;
            if (grant.revoked_at || grant.revokedAt) continue;
            const expires = Number(grant.expires_at ?? grant.expiresAt ?? 0);
            if (expires > 0 && expires <= now) continue;
            if (!validLevel(grant.level ?? grant.role)) continue;
            const targetId = grant.userId ?? grant.user_id ?? 0;
            if (targetId && targetId !== ownerId) {
                return true;
            }
        }
    }

    if (Array.isArray(links)) {
        for (const link of links) {
            if (!link || typeof link !== 'object') continue;
            if (pageId && link.page_id !== undefined && link.page_id !== pageId) continue;
            if (link.revoked_at || link.revokedAt) continue;
            const expires = Number(link.expires_at ?? link.expiresAt ?? 0);
            if (expires > 0 && expires <= now) continue;
            if (validLevel(link.level)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Classify a readable page into 'personal' or 'shared' using effective sharing state (#30).
 *
 * @param {{ page?: { id?: number|string, status?: string, authorId?: number|string, ownerId?: number|string } | null, viewerId?: number|string, grants?: Array<Record<string, any>>, links?: Array<Record<string, any>>, now?: number }} [input]
 * @returns {'personal'|'shared'}
 */
export function classifySidebarSection({ page, viewerId, grants = [], links = [], now } = {}) {
    if (!page || page.status === 'publish') {
        return 'shared';
    }
    const ownerId = page.authorId ?? page.ownerId ?? 0;
    if (ownerId !== viewerId) {
        return 'shared';
    }
    if (hasEffectiveSharing({ grants, links, ownerId, pageId: page.id, now })) {
        return 'shared';
    }
    return 'personal';
}

/**
 * Toggle a branch ID inside an expanded ID list.
 *
 * @param {Array<number>} expanded
 * @param {number} pageId
 * @returns {Array<number>}
 */
export function toggleExpandedList(expanded = [], pageId) {
    const list = Array.isArray(expanded) ? expanded.filter((id) => id !== pageId) : [];
    const wasExpanded = Array.isArray(expanded) && expanded.includes(pageId);
    if (!wasExpanded && pageId > 0) {
        list.push(pageId);
    }
    return list;
}

/**
 * Toggle a favorite page ID in order while preserving only visible IDs.
 *
 * @param {Array<number>} pins
 * @param {number} pageId
 * @param {Array<number>} visible
 * @returns {Array<number>}
 */
export function togglePinList(pins = [], pageId, visible = []) {
    const cleaned = visiblePins({ pins, visible });
    if (cleaned.includes(pageId)) {
        return cleaned.filter((id) => id !== pageId);
    }
    if (visible.includes(pageId)) {
        return [...cleaned, pageId];
    }
    return cleaned;
}
