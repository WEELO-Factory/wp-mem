/**
 * Accessible Notion-like sidebar navigation tree, favorites, and recents for wp-mem (#81).
 *
 * Pure state helpers are safe to import in Node without any DOM or window globals.
 */

/**
 * Resolve valid parent pointers for a page list, promoting orphaned or cyclical
 * nodes to root (0) so every accessible page remains reachable.
 *
 * @param {Array<{id: number|string, parent?: number|string|null}>} pages
 * @returns {{ list: Array<object>, byId: Map<any, object>, parentOf: Map<any, any>, childrenByParent: Map<any, Array<object>> }}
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
        const rawParent = page.parent ?? 0;
        const hasValidParent = rawParent !== 0 && rawParent !== null && rawParent !== page.id && byId.has(rawParent);
        parentOf.set(page.id, hasValidParent ? rawParent : 0);
    }

    // Break any parent cycles so every node stays reachable.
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
 * active page ID, and expanded branch IDs.
 *
 * - Automatically expands all ancestors of `current` so deep links stay visible.
 * - Keeps readable pages whose parent is missing at depth 0.
 * - Hides descendants of collapsed branches.
 *
 * @param {{ pages?: Array<object>, current?: number|string|null, expanded?: Array<number|string> }} input
 * @returns {Array<{ id: number|string, depth: number, active: boolean, expanded: boolean }>}
 */
export function sidebarRows({ pages = [], current = null, expanded = [] } = {}) {
    const { byId, parentOf, childrenByParent } = indexPages(pages);

    const expandedSet = new Set();
    if (Array.isArray(expanded)) {
        for (const id of expanded) {
            if (byId.has(id)) {
                expandedSet.add(id);
            }
        }
    }

    if (current !== null && current !== undefined && byId.has(current)) {
        const seen = new Set([current]);
        let cursor = parentOf.get(current);
        while (cursor !== 0 && cursor !== undefined && !seen.has(cursor)) {
            seen.add(cursor);
            expandedSet.add(cursor);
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
 * @param {{ pins?: Array<number|string>, visible?: Array<number|string> }} input
 * @returns {Array<number|string>}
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
 * @param {Array<object>} pages
 * @returns {{ shared: Array<object>, personal: Array<object> }}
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
 * @param {Array<{id: number, visitedAt?: number}>} recents
 * @param {Iterable<number>} visibleIds
 * @param {number} limit
 * @returns {Array<object>}
 */
export function reconcileRecents(recents = [], visibleIds = [], limit = 15) {
    const allowed = new Set(visibleIds);
    const byId = new Map();

    if (Array.isArray(recents)) {
        for (const entry of recents) {
            const id = typeof entry === 'object' && entry !== null ? entry.id : entry;
            if (!allowed.has(id)) {
                continue;
            }
            const visitedAt = typeof entry === 'object' && entry !== null ? Number(entry.visitedAt) || 0 : 0;
            const prev = byId.get(id);
            if (!prev || visitedAt > (Number(prev.visitedAt) || 0)) {
                byId.set(id, typeof entry === 'object' && entry !== null ? { ...entry, id, visitedAt } : { id, visitedAt });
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
 * @param {Array<object>} recents
 * @param {object} entry
 * @param {number} limit
 * @returns {Array<object>}
 */
export function recordRecentVisit(recents = [], entry, limit = 15) {
    if (!entry || !entry.id) {
        return Array.isArray(recents) ? [...recents] : [];
    }
    const next = [{ ...entry, visitedAt: Number(entry.visitedAt) || Math.floor(Date.now() / 1000) }];
    if (Array.isArray(recents)) {
        for (const item of recents) {
            if (item && item.id !== entry.id) {
                next.push(item);
            }
        }
    }
    return next.slice(0, limit);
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

/* -------------------------------------------------------------------------- */
/* Production WordPress Workspace Sidebar UI                                  */
/* -------------------------------------------------------------------------- */

const SVG_NS = 'http://www.w3.org/2000/svg';

/**
 * Build a crisp inline SVG line icon using safe DOM calls (no innerHTML).
 *
 * @param {'chevron'|'page'|'draft'|'lock'|'star'|'star-filled'|'plus'|'clock'} name
 * @param {string} className
 * @returns {SVGSVGElement}
 */
function createIcon(name, className = 'wm-tree-svg') {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('width', '14');
    svg.setAttribute('height', '14');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.5');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.classList.add(className);

    const add = (tag, attrs) => {
        const el = document.createElementNS(SVG_NS, tag);
        for (const [k, v] of Object.entries(attrs)) {
            el.setAttribute(k, v);
        }
        svg.appendChild(el);
        return el;
    };

    if (name === 'chevron') {
        add('path', { d: 'M6 4.25L10.25 8L6 11.75' });
    } else if (name === 'page') {
        add('path', { d: 'M4 2.25h5.25L12.5 5.5v8.25a.75.75 0 0 1-.75.75H4a.75.75 0 0 1-.75-.75V3A.75.75 0 0 1 4 2.25Z' });
        add('path', { d: 'M9 2.5V5.75h3.25' });
        add('path', { d: 'M5.5 8.5h5' });
        add('path', { d: 'M5.5 11h3.25' });
    } else if (name === 'draft') {
        add('path', { d: 'M4 2.25h5.25L12.5 5.5v8.25a.75.75 0 0 1-.75.75H4a.75.75 0 0 1-.75-.75V3A.75.75 0 0 1 4 2.25Z', 'stroke-dasharray': '2.2 1.8' });
        add('path', { d: 'M5.75 8.75h4.5' });
    } else if (name === 'lock') {
        add('rect', { x: '3.75', y: '7.25', width: '8.5', height: '6.25', rx: '1.25' });
        add('path', { d: 'M5.75 7.25V5.5a2.25 2.25 0 0 1 4.5 0v1.75' });
    } else if (name === 'star' || name === 'star-filled') {
        add('path', {
            d: 'M8 2.1l1.72 3.49 3.85.56-2.78 2.71.66 3.84L8 10.89 4.55 12.7l.66-3.84-2.78-2.71 3.85-.56L8 2.1Z',
            fill: name === 'star-filled' ? 'currentColor' : 'none',
        });
    } else if (name === 'plus') {
        add('path', { d: 'M8 3.5v9' });
        add('path', { d: 'M3.5 8h9' });
    } else if (name === 'clock') {
        add('circle', { cx: '8', cy: '8', r: '5.5' });
        add('path', { d: 'M8 5v3.25l2.25 1.25' });
    }

    return svg;
}

/**
 * Pick the right subtle icon name for a page.
 *
 * @param {object} page
 * @returns {'lock'|'draft'|'page'}
 */
function iconNameForPage(page) {
    if (!page) {
        return 'page';
    }
    if (page.protected || page.status === 'private') {
        return 'lock';
    }
    if (page.status === 'draft' || page.status === 'pending' || page.status === 'future') {
        return 'draft';
    }
    return 'page';
}

/**
 * Return a short human label for non-published statuses, or empty string.
 *
 * @param {string} status
 * @returns {string}
 */
function statusLabel(status) {
    if (status === 'draft') {
        return 'Draft';
    }
    if (status === 'pending') {
        return 'Pending';
    }
    if (status === 'future') {
        return 'Scheduled';
    }
    return '';
}

/**
 * Extract the active page ID from a workspace route object.
 *
 * @param {{ view?: string, id?: number } | null | undefined} route
 * @returns {number}
 */
function activePageIdFromRoute(route) {
    if (!route || (route.view !== 'read' && route.view !== 'edit')) {
        return 0;
    }
    const id = Number(route.id);
    return Number.isInteger(id) && id > 0 ? id : 0;
}

/**
 * Mount the sidebar navigation tree inside the #80 workspace shell.
 *
 * Non-blocking: starts network sync asynchronously so boot never stalls.
 *
 * @param {object} app Workspace app runtime provided by boot.mjs
 */
export function mount(app) {
    if (!app || !app.root || typeof document === 'undefined') {
        return;
    }

    const root = app.root;
    const sidebarEl = root.querySelector('#wm-sidebar') || document.getElementById('wm-sidebar');
    const favoritesEl = root.querySelector('#wm-favorites') || document.getElementById('wm-favorites');
    const recentEl = root.querySelector('#wm-recent') || document.getElementById('wm-recent');
    const treeEl = root.querySelector('#wm-tree') || document.getElementById('wm-tree');

    if (!favoritesEl && !recentEl && !treeEl) {
        return;
    }

    const canCreate = Boolean(app.config && app.config.canCreate);

    const state = {
        loaded: false,
        loading: true,
        error: false,
        pages: [],
        pagesById: new Map(),
        expanded: [],
        pins: [],
        pinItemsById: new Map(),
        recents: [],
        lastPageId: 0,
        currentId: activePageIdFromRoute(app.route),
        showAllRecents: false,
        collapsedSections: {
            favorites: false,
            recent: false,
            shared: false,
            personal: false,
        },
        focusTargetBySection: {
            shared: 0,
            personal: 0,
        },
    };

    let fetchSeq = 0;
    let expandSeq = 0;
    let pinSeq = 0;
    let visitSeq = 0;
    let navSeq = 0;
    let lastRecordedNavKey = '';
    let pendingRefresh = false;

    const rebuildPageLookup = () => {
        const map = new Map();
        for (const page of state.pages) {
            map.set(page.id, page);
        }
        state.pagesById = map;
    };

    const allKnownVisibleIds = () => {
        const ids = new Set();
        for (const page of state.pages) {
            ids.add(page.id);
        }
        for (const id of state.pinItemsById.keys()) {
            ids.add(id);
        }
        for (const rec of state.recents) {
            if (rec && rec.id) {
                ids.add(rec.id);
            }
        }
        return Array.from(ids);
    };

    /**
     * Capture focus identity & sidebar scroll position before re-rendering.
     */
    const captureViewportState = () => {
        const scrollTop = sidebarEl ? sidebarEl.scrollTop : 0;
        const activeEl = document.activeElement;
        let focusInfo = null;

        if (activeEl && (
            (favoritesEl && favoritesEl.contains(activeEl)) ||
            (recentEl && recentEl.contains(activeEl)) ||
            (treeEl && treeEl.contains(activeEl))
        )) {
            focusInfo = {
                section: activeEl.dataset.wmSection || '',
                id: activeEl.dataset.id || '',
                action: activeEl.dataset.wmAction || '',
            };
        }

        return { scrollTop, focusInfo };
    };

    const escapeAttr = (value) => {
        const str = String(value);
        if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
            return CSS.escape(str);
        }
        return str.replace(/["\\]/g, '\\$&');
    };

    /**
     * Restore sidebar scroll position and keyboard focus without unexpected jumps.
     */
    const restoreViewportState = ({ scrollTop, focusInfo }) => {
        if (sidebarEl) {
            sidebarEl.scrollTop = scrollTop;
        }
        if (!focusInfo) {
            return;
        }

        const containers = [favoritesEl, recentEl, treeEl].filter(Boolean);
        let match = null;

        for (const container of containers) {
            if (focusInfo.action && focusInfo.id && focusInfo.section) {
                match = container.querySelector(
                    `[data-wm-section="${escapeAttr(focusInfo.section)}"][data-wm-action="${escapeAttr(focusInfo.action)}"][data-id="${escapeAttr(focusInfo.id)}"]`,
                );
            }
            if (!match && focusInfo.action && focusInfo.section && !focusInfo.id) {
                match = container.querySelector(
                    `[data-wm-section="${escapeAttr(focusInfo.section)}"][data-wm-action="${escapeAttr(focusInfo.action)}"]`,
                );
            }
            if (!match && focusInfo.section && focusInfo.id) {
                match = container.querySelector(
                    `[data-wm-section="${escapeAttr(focusInfo.section)}"][data-wm-action="tree-open"][data-id="${escapeAttr(focusInfo.id)}"]`,
                );
            }
            if (match) {
                break;
            }
        }

        if (match && typeof match.focus === 'function') {
            match.focus({ preventScroll: true });
        }
    };

    const withPreservedViewport = (fn) => {
        const snapshot = captureViewportState();
        fn();
        restoreViewportState(snapshot);
    };

    const scrollActiveRowIntoView = () => {
        if (!treeEl || !state.currentId) {
            return;
        }
        const activeRow = treeEl.querySelector(`[data-wm-action="tree-open"][data-id="${state.currentId}"]`);
        if (activeRow && typeof activeRow.scrollIntoView === 'function') {
            activeRow.scrollIntoView({ block: 'nearest' });
        }
    };

    /**
     * Render a compact section heading with collapsible disclosure and optional '+' action.
     */
    const buildSectionHeader = (sectionKey, titleText, { count = 0, showNew = false } = {}) => {
        const collapsed = Boolean(state.collapsedSections[sectionKey]);
        const head = document.createElement('div');
        head.className = 'wm-tree-section-head';

        const heading = document.createElement('h2');
        heading.className = 'wm-tree-heading';

        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'wm-tree-section-toggle';
        toggleBtn.dataset.wmAction = 'tree-section';
        toggleBtn.dataset.wmSection = sectionKey;
        toggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');

        const caret = createIcon('chevron', 'wm-tree-section-caret');
        if (!collapsed) {
            caret.classList.add('is-open');
        }
        toggleBtn.appendChild(caret);

        const label = document.createElement('span');
        label.className = 'wm-tree-section-label';
        label.textContent = titleText;
        toggleBtn.appendChild(label);

        if (count > 0) {
            const countEl = document.createElement('span');
            countEl.className = 'wm-tree-section-count';
            countEl.textContent = String(count);
            toggleBtn.appendChild(countEl);
        }

        heading.appendChild(toggleBtn);
        head.appendChild(heading);

        if (showNew && canCreate) {
            const addBtn = document.createElement('button');
            addBtn.type = 'button';
            addBtn.className = 'wm-tree-section-add';
            addBtn.dataset.wmAction = 'new';
            addBtn.dataset.id = '0';
            addBtn.setAttribute('aria-label', `New page in ${titleText}`);
            addBtn.title = 'New page';
            addBtn.appendChild(createIcon('plus', 'wm-tree-svg'));
            head.appendChild(addBtn);
        }

        return head;
    };

    /**
     * Build a compact flat row for Favorites or Recent lists.
     */
    const buildFlatRow = (item, sectionKey, isPinned) => {
        const li = document.createElement('li');
        li.className = 'wm-tree-item';

        const row = document.createElement('div');
        row.className = 'wm-row wm-tree-row wm-tree-row-flat';
        const isActive = state.currentId > 0 && item.id === state.currentId;
        if (isActive) {
            row.classList.add('is-active');
        }

        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'wm-tree-link';
        link.dataset.wmAction = 'tree-open';
        link.dataset.wmSection = sectionKey;
        link.dataset.id = String(item.id);
        link.title = item.title || 'Untitled';
        if (isActive) {
            link.setAttribute('aria-current', 'page');
        }

        const iconWrap = document.createElement('span');
        iconWrap.className = 'wm-tree-icon';
        iconWrap.appendChild(createIcon(iconNameForPage(item)));
        link.appendChild(iconWrap);

        const title = document.createElement('span');
        title.className = 'wm-tree-title';
        title.textContent = item.title || 'Untitled';
        link.appendChild(title);

        const badgeText = statusLabel(item.status);
        if (badgeText) {
            const badge = document.createElement('span');
            badge.className = 'wm-tree-badge';
            badge.textContent = badgeText;
            link.appendChild(badge);
        }

        row.appendChild(link);

        const pinBtn = document.createElement('button');
        pinBtn.type = 'button';
        pinBtn.className = isPinned ? 'wm-tree-pin is-pinned' : 'wm-tree-pin';
        pinBtn.dataset.wmAction = 'tree-pin';
        pinBtn.dataset.wmSection = sectionKey;
        pinBtn.dataset.id = String(item.id);
        pinBtn.setAttribute('aria-pressed', isPinned ? 'true' : 'false');
        pinBtn.setAttribute('aria-label', `${isPinned ? 'Unpin' : 'Pin'} ${item.title || 'Untitled'}`);
        pinBtn.title = isPinned ? 'Remove from Favorites' : 'Add to Favorites';
        pinBtn.appendChild(createIcon(isPinned ? 'star-filled' : 'star'));
        row.appendChild(pinBtn);

        li.appendChild(row);
        return li;
    };

    const renderFavorites = () => {
        if (!favoritesEl) {
            return;
        }
        favoritesEl.replaceChildren();

        const visible = allKnownVisibleIds();
        const activePins = visiblePins({ pins: state.pins, visible });

        const section = document.createElement('section');
        section.className = 'wm-tree-section wm-tree-section-favorites';
        section.setAttribute('aria-label', 'Favorites');
        section.appendChild(buildSectionHeader('favorites', 'Favorites', { count: activePins.length }));

        if (!state.collapsedSections.favorites) {
            if (activePins.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'wm-tree-empty';
                empty.textContent = state.loading && !state.loaded ? 'Loading…' : 'Pin pages for quick access';
                section.appendChild(empty);
            } else {
                const ul = document.createElement('ul');
                ul.className = 'wm-tree-list wm-nav-list';
                for (const id of activePins) {
                    const item = state.pagesById.get(id) || state.pinItemsById.get(id);
                    if (!item) {
                        continue;
                    }
                    ul.appendChild(buildFlatRow(item, 'favorites', true));
                }
                section.appendChild(ul);
            }
        }

        favoritesEl.appendChild(section);
    };

    const renderRecents = () => {
        if (!recentEl) {
            return;
        }
        recentEl.replaceChildren();

        const visible = allKnownVisibleIds();
        const pinnedSet = new Set(visiblePins({ pins: state.pins, visible }));
        const validRecents = reconcileRecents(state.recents, visible, 15);
        const visibleLimit = state.showAllRecents ? 15 : 5;
        const shown = validRecents.slice(0, visibleLimit);

        const section = document.createElement('section');
        section.className = 'wm-tree-section wm-tree-section-recent';
        section.setAttribute('aria-label', 'Recent pages');
        section.appendChild(buildSectionHeader('recent', 'Recent', { count: validRecents.length }));

        if (!state.collapsedSections.recent) {
            if (shown.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'wm-tree-empty';
                empty.textContent = state.loading && !state.loaded ? 'Loading…' : 'Recently visited pages appear here';
                section.appendChild(empty);
            } else {
                const ul = document.createElement('ul');
                ul.className = 'wm-tree-list wm-nav-list';
                for (const rec of shown) {
                    const fresh = state.pagesById.get(rec.id) || rec;
                    ul.appendChild(buildFlatRow(fresh, 'recent', pinnedSet.has(rec.id)));
                }
                section.appendChild(ul);

                if (validRecents.length > 5) {
                    const moreBtn = document.createElement('button');
                    moreBtn.type = 'button';
                    moreBtn.className = 'wm-tree-more';
                    moreBtn.dataset.wmAction = 'tree-recents-more';
                    moreBtn.dataset.wmSection = 'recent';
                    moreBtn.textContent = state.showAllRecents
                        ? 'Show fewer'
                        : `Show ${validRecents.length - 5} more`;
                    section.appendChild(moreBtn);
                }
            }
        }

        recentEl.appendChild(section);
    };

    /**
     * Handle WAI-ARIA treeview keyboard navigation within a section tree without moving focus unexpectedly.
     */
    const handleTreeKeydown = (event, sectionKey, rows, rowMetaById) => {
        const target = event.target;
        if (!target || target.getAttribute('role') !== 'treeitem') {
            return;
        }

        const treeList = event.currentTarget;
        const items = Array.from(treeList.querySelectorAll('[role="treeitem"]'));
        const index = items.indexOf(target);
        if (index === -1) {
            return;
        }

        const pageId = Number(target.dataset.id);
        const meta = rowMetaById.get(pageId);

        const moveFocusToItem = (nextIndex) => {
            if (nextIndex < 0 || nextIndex >= items.length) {
                return;
            }
            const nextEl = items[nextIndex];
            const nextId = Number(nextEl.dataset.id);
            state.focusTargetBySection[sectionKey] = nextId;

            for (const item of items) {
                item.tabIndex = item === nextEl ? 0 : -1;
                const rowEl = item.closest('.wm-tree-row');
                const pinEl = rowEl ? rowEl.querySelector('.wm-tree-pin') : null;
                if (pinEl) {
                    pinEl.tabIndex = item === nextEl ? 0 : -1;
                }
            }
            nextEl.focus();
        };

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            moveFocusToItem(Math.min(index + 1, items.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            moveFocusToItem(Math.max(index - 1, 0));
        } else if (event.key === 'Home') {
            event.preventDefault();
            moveFocusToItem(0);
        } else if (event.key === 'End') {
            event.preventDefault();
            moveFocusToItem(items.length - 1);
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            if (meta && meta.hasChildren) {
                if (!meta.expanded) {
                    state.focusTargetBySection[sectionKey] = pageId;
                    toggleBranch(pageId);
                } else if (index + 1 < items.length) {
                    moveFocusToItem(index + 1);
                }
            }
        } else if (event.key === 'ArrowLeft') {
            event.preventDefault();
            if (meta && meta.hasChildren && meta.expanded) {
                state.focusTargetBySection[sectionKey] = pageId;
                toggleBranch(pageId);
            } else if (meta && meta.visibleParentId) {
                const parentIndex = items.findIndex((el) => Number(el.dataset.id) === meta.visibleParentId);
                if (parentIndex !== -1) {
                    moveFocusToItem(parentIndex);
                }
            }
        }
    };

    const renderTreeSection = (sectionKey, headingText, sectionPages, pinnedSet) => {
        const section = document.createElement('section');
        section.className = `wm-tree-section wm-tree-section-${sectionKey}`;
        section.setAttribute('aria-label', `${headingText} pages`);
        section.appendChild(
            buildSectionHeader(sectionKey, headingText, {
                count: sectionPages.length,
                showNew: true,
            }),
        );

        if (state.collapsedSections[sectionKey]) {
            return section;
        }

        if (state.loading && !state.loaded) {
            const skelWrap = document.createElement('div');
            skelWrap.className = 'wm-tree-skeleton';
            skelWrap.setAttribute('aria-hidden', 'true');
            for (let i = 0; i < 3; i += 1) {
                const bar = document.createElement('div');
                bar.className = 'wm-tree-skeleton-row';
                skelWrap.appendChild(bar);
            }
            section.appendChild(skelWrap);
            return section;
        }

        if (state.error && !state.loaded) {
            const errWrap = document.createElement('div');
            errWrap.className = 'wm-tree-error';
            const msg = document.createElement('span');
            msg.textContent = 'Could not load pages.';
            errWrap.appendChild(msg);

            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'wm-tree-retry';
            retry.dataset.wmAction = 'tree-retry';
            retry.dataset.wmSection = sectionKey;
            retry.textContent = 'Retry';
            errWrap.appendChild(retry);

            section.appendChild(errWrap);
            return section;
        }

        if (sectionPages.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'wm-tree-empty';
            empty.textContent = sectionKey === 'personal' ? 'No private drafts yet' : 'No shared pages yet';
            section.appendChild(empty);
            return section;
        }

        const { parentOf, childrenByParent } = indexPages(sectionPages);
        const rows = sidebarRows({
            pages: sectionPages,
            current: state.currentId || null,
            expanded: state.expanded,
        });

        // Determine roving tabindex target (active page > saved focus target > restored lastPageId > first visible row).
        const visibleRowIds = new Set(rows.map((r) => r.id));
        let tabStopId = rows[0] ? rows[0].id : 0;
        if (state.currentId && visibleRowIds.has(state.currentId)) {
            tabStopId = state.currentId;
        } else if (state.focusTargetBySection[sectionKey] && visibleRowIds.has(state.focusTargetBySection[sectionKey])) {
            tabStopId = state.focusTargetBySection[sectionKey];
        } else if (state.lastPageId && visibleRowIds.has(state.lastPageId)) {
            tabStopId = state.lastPageId;
        }

        const ul = document.createElement('ul');
        ul.className = 'wm-tree-list';
        ul.setAttribute('role', 'tree');
        ul.setAttribute('aria-label', `${headingText} pages`);

        const rowMetaById = new Map();

        for (const row of rows) {
            const page = state.pagesById.get(row.id);
            if (!page) {
                continue;
            }
            const children = childrenByParent.get(row.id);
            const hasChildren = Boolean(children && children.length > 0);
            const visibleParentId = parentOf.get(row.id) || 0;
            const isPinned = pinnedSet.has(row.id);
            const isTabStop = row.id === tabStopId;

            rowMetaById.set(row.id, {
                hasChildren,
                expanded: row.expanded,
                visibleParentId,
            });

            const li = document.createElement('li');
            li.className = 'wm-tree-item';
            li.setAttribute('role', 'none');

            const rowDiv = document.createElement('div');
            rowDiv.className = 'wm-row wm-tree-row';
            rowDiv.style.setProperty('--wm-depth', String(row.depth));
            if (row.active) {
                rowDiv.classList.add('is-active');
            }

            if (hasChildren) {
                const caretBtn = document.createElement('button');
                caretBtn.type = 'button';
                caretBtn.className = row.expanded ? 'wm-tree-caret is-expanded' : 'wm-tree-caret';
                caretBtn.dataset.wmAction = 'tree-toggle';
                caretBtn.dataset.wmSection = sectionKey;
                caretBtn.dataset.id = String(row.id);
                caretBtn.tabIndex = -1;
                caretBtn.setAttribute('aria-expanded', row.expanded ? 'true' : 'false');
                caretBtn.setAttribute('aria-label', `${row.expanded ? 'Collapse' : 'Expand'} ${page.title || 'Untitled'}`);
                caretBtn.appendChild(createIcon('chevron', 'wm-tree-caret-svg'));
                rowDiv.appendChild(caretBtn);
            } else {
                const spacer = document.createElement('span');
                spacer.className = 'wm-tree-spacer';
                spacer.setAttribute('aria-hidden', 'true');
                rowDiv.appendChild(spacer);
            }

            const linkBtn = document.createElement('button');
            linkBtn.type = 'button';
            linkBtn.className = 'wm-tree-link';
            linkBtn.setAttribute('role', 'treeitem');
            linkBtn.setAttribute('aria-level', String(row.depth + 1));
            linkBtn.setAttribute('aria-selected', row.active ? 'true' : 'false');
            if (hasChildren) {
                linkBtn.setAttribute('aria-expanded', row.expanded ? 'true' : 'false');
            }
            if (row.active) {
                linkBtn.setAttribute('aria-current', 'page');
            }
            linkBtn.tabIndex = isTabStop ? 0 : -1;
            linkBtn.dataset.wmAction = 'tree-open';
            linkBtn.dataset.wmSection = sectionKey;
            linkBtn.dataset.id = String(row.id);
            linkBtn.title = page.title || 'Untitled';

            const iconWrap = document.createElement('span');
            iconWrap.className = 'wm-tree-icon';
            iconWrap.appendChild(createIcon(iconNameForPage(page)));
            linkBtn.appendChild(iconWrap);

            const titleSpan = document.createElement('span');
            titleSpan.className = 'wm-tree-title';
            titleSpan.textContent = page.title || 'Untitled';
            linkBtn.appendChild(titleSpan);

            const badgeText = statusLabel(page.status);
            if (badgeText) {
                const badge = document.createElement('span');
                badge.className = 'wm-tree-badge';
                badge.textContent = badgeText;
                linkBtn.appendChild(badge);
            }

            rowDiv.appendChild(linkBtn);

            const pinBtn = document.createElement('button');
            pinBtn.type = 'button';
            pinBtn.className = isPinned ? 'wm-tree-pin is-pinned' : 'wm-tree-pin';
            pinBtn.dataset.wmAction = 'tree-pin';
            pinBtn.dataset.wmSection = sectionKey;
            pinBtn.dataset.id = String(row.id);
            pinBtn.tabIndex = isTabStop ? 0 : -1;
            pinBtn.setAttribute('aria-pressed', isPinned ? 'true' : 'false');
            pinBtn.setAttribute('aria-label', `${isPinned ? 'Unpin' : 'Pin'} ${page.title || 'Untitled'}`);
            pinBtn.title = isPinned ? 'Remove from Favorites' : 'Add to Favorites';
            pinBtn.appendChild(createIcon(isPinned ? 'star-filled' : 'star'));
            rowDiv.appendChild(pinBtn);

            li.appendChild(rowDiv);
            ul.appendChild(li);
        }

        ul.addEventListener('keydown', (event) => handleTreeKeydown(event, sectionKey, rows, rowMetaById));
        section.appendChild(ul);
        return section;
    };

    const renderTrees = () => {
        if (!treeEl) {
            return;
        }
        treeEl.replaceChildren();

        const visible = allKnownVisibleIds();
        const pinnedSet = new Set(visiblePins({ pins: state.pins, visible }));
        const { shared, personal } = partitionPages(state.pages);

        treeEl.appendChild(renderTreeSection('shared', 'Shared', shared, pinnedSet));
        treeEl.appendChild(renderTreeSection('personal', 'Personal', personal, pinnedSet));
    };

    const renderAll = ({ ensureActiveVisible = false } = {}) => {
        withPreservedViewport(() => {
            renderFavorites();
            renderRecents();
            renderTrees();
        });

        if (ensureActiveVisible) {
            scrollActiveRowIntoView();
        }
    };

    /**
     * Persist expanded branches to WordPress without letting older responses overwrite newer toggles.
     */
    const persistExpanded = async (nextExpanded, previousExpanded) => {
        const seq = ++expandSeq;
        try {
            const response = await app.api('/tree/expanded', {
                method: 'POST',
                data: { expanded: nextExpanded },
            });
            if (seq !== expandSeq) {
                return;
            }
            if (response && Array.isArray(response.expanded)) {
                state.expanded = response.expanded;
                withPreservedViewport(renderTrees);
            }
        } catch (err) {
            if (seq !== expandSeq) {
                return;
            }
            state.expanded = previousExpanded;
            renderAll();
            if (typeof app.notice === 'function') {
                app.notice('Could not save sidebar branch state.', 'error');
            }
        }
    };

    /**
     * Expand all ancestors of the current page if any are currently collapsed.
     */
    const ensureAncestorsExpanded = (pageId, { persist = false } = {}) => {
        if (!pageId || !state.pagesById.has(pageId)) {
            return false;
        }
        const { shared, personal } = partitionPages(state.pages);
        const page = state.pagesById.get(pageId);
        const sectionPages = page && page.section === 'personal' ? personal : shared;
        const needed = ancestorIds(sectionPages, pageId);

        let changed = false;
        const prev = [...state.expanded];
        const expandedSet = new Set(state.expanded);
        for (const ancId of needed) {
            if (!expandedSet.has(ancId)) {
                expandedSet.add(ancId);
                changed = true;
            }
        }

        if (changed) {
            state.expanded = Array.from(expandedSet);
            if (persist) {
                persistExpanded(state.expanded, prev);
            }
        }
        return changed;
    };

    const toggleBranch = (pageId) => {
        if (!pageId || !state.pagesById.has(pageId)) {
            return;
        }
        const prev = [...state.expanded];
        state.expanded = toggleExpandedList(state.expanded, pageId);
        renderAll();
        persistExpanded(state.expanded, prev);
    };

    const togglePin = async (pageId) => {
        if (!pageId) {
            return;
        }
        const visible = allKnownVisibleIds();
        const prevPins = [...state.pins];
        const wasPinned = visiblePins({ pins: state.pins, visible }).includes(pageId);
        const wantPinned = !wasPinned;

        if (wantPinned && !visible.includes(pageId)) {
            return;
        }

        state.pins = togglePinList(state.pins, pageId, visible);
        if (wantPinned && state.pagesById.has(pageId)) {
            state.pinItemsById.set(pageId, state.pagesById.get(pageId));
        }
        renderAll();

        const seq = ++pinSeq;
        try {
            const response = await app.api('/tree/pin', {
                method: 'POST',
                data: { pageId, pinned: wantPinned },
            });
            if (seq !== pinSeq) {
                return;
            }
            if (response && Array.isArray(response.pins)) {
                state.pins = response.pins;
                if (Array.isArray(response.pinItems)) {
                    state.pinItemsById = new Map(response.pinItems.map((item) => [item.id, item]));
                }
                renderAll();
            }
        } catch (err) {
            if (seq !== pinSeq) {
                return;
            }
            state.pins = prevPins;
            renderAll();
            if (typeof app.notice === 'function') {
                app.notice('Could not update favorites.', 'error');
            }
            if (err && (err.data?.status === 403 || err.status === 403)) {
                loadTree({ silent: true });
            }
        }
    };

    const recordVisit = async (pageId) => {
        if (!pageId || pageId <= 0) {
            return;
        }

        const navKey = `${navSeq}:${pageId}`;
        if (navKey === lastRecordedNavKey) {
            return;
        }
        lastRecordedNavKey = navKey;

        const knownPage = state.pagesById.get(pageId) || state.pinItemsById.get(pageId);
        if (knownPage) {
            state.recents = recordRecentVisit(
                state.recents,
                {
                    id: knownPage.id,
                    title: knownPage.title,
                    status: knownPage.status,
                    section: knownPage.section,
                    protected: Boolean(knownPage.protected),
                },
                15,
            );
            state.lastPageId = pageId;
            withPreservedViewport(renderRecents);
        }

        const seq = ++visitSeq;
        try {
            const response = await app.api('/tree/visit', {
                method: 'POST',
                data: { pageId },
            });
            if (seq !== visitSeq) {
                return;
            }
            if (response && Array.isArray(response.recents)) {
                state.recents = response.recents;
                if (typeof response.lastPageId === 'number') {
                    state.lastPageId = response.lastPageId;
                }
                withPreservedViewport(renderRecents);
            }
        } catch (_err) {
            // Silently ignore visit recording failure (e.g. unauthorized deep link).
        }
    };

    const loadTree = async ({ initial = false, silent = false } = {}) => {
        const seq = ++fetchSeq;
        if (!state.loaded) {
            state.loading = true;
            state.error = false;
            renderAll();
        }

        try {
            const response = await app.api('/tree');
            if (seq !== fetchSeq) {
                return;
            }

            state.pages = Array.isArray(response?.pages) ? response.pages : [];
            rebuildPageLookup();

            state.expanded = Array.isArray(response?.expanded) ? response.expanded : [];
            state.pins = Array.isArray(response?.pins) ? response.pins : [];
            state.pinItemsById = new Map(
                Array.isArray(response?.pinItems) ? response.pinItems.map((item) => [item.id, item]) : [],
            );
            state.recents = Array.isArray(response?.recents) ? response.recents : [];
            state.lastPageId = Number(response?.lastPageId) || 0;
            state.loaded = true;
            state.loading = false;
            state.error = false;

            const activeId = state.currentId || activePageIdFromRoute(app.route);
            if (activeId > 0) {
                state.currentId = activeId;
                ensureAncestorsExpanded(activeId, { persist: initial });
                if (state.pagesById.has(activeId)) {
                    recordVisit(activeId);
                }
            }

            renderAll({ ensureActiveVisible: initial && activeId > 0 });
        } catch (_err) {
            if (seq !== fetchSeq) {
                return;
            }
            state.loading = false;
            state.error = true;
            renderAll();
            if (!silent && typeof app.notice === 'function') {
                app.notice('Unable to load sidebar pages.', 'error');
            }
        } finally {
            if (pendingRefresh && seq === fetchSeq) {
                pendingRefresh = false;
                loadTree({ silent: true });
            }
        }
    };

    // Register workspace actions (delegated by parent boot.mjs).
    if (typeof app.action === 'function') {
        app.action('tree-open', (el) => {
            const id = Number(el?.dataset?.id);
            if (id > 0 && typeof app.go === 'function') {
                app.go('read', id);
            }
        });

        app.action('tree-toggle', (el) => {
            const id = Number(el?.dataset?.id);
            if (id > 0) {
                toggleBranch(id);
            }
        });

        app.action('tree-pin', (el) => {
            const id = Number(el?.dataset?.id);
            if (id > 0) {
                togglePin(id);
            }
        });

        app.action('tree-section', (el) => {
            const key = el?.dataset?.wmSection;
            if (key && Object.prototype.hasOwnProperty.call(state.collapsedSections, key)) {
                state.collapsedSections[key] = !state.collapsedSections[key];
                renderAll();
            }
        });

        app.action('tree-retry', () => {
            loadTree({ initial: !state.loaded });
        });

        app.action('tree-recents-more', () => {
            state.showAllRecents = !state.showAllRecents;
            withPreservedViewport(renderRecents);
        });
    }

    // Subscribe to workspace lifecycle events.
    const unsubs = [];
    if (typeof app.on === 'function') {
        unsubs.push(
            app.on('route', (route) => {
                navSeq += 1;
                const nextId = activePageIdFromRoute(route);
                state.currentId = nextId;

                if (nextId > 0) {
                    ensureAncestorsExpanded(nextId, { persist: true });
                    renderAll({ ensureActiveVisible: true });
                    if (state.pagesById.has(nextId)) {
                        recordVisit(nextId);
                    }
                } else {
                    renderAll();
                }
            }),
        );

        unsubs.push(
            app.on('page', (detail) => {
                const pageId = Number(detail?.id);
                if (!pageId || pageId <= 0) {
                    return;
                }

                state.currentId = pageId;
                const existing = state.pagesById.get(pageId);
                if (existing) {
                    if (typeof detail.title === 'string' && detail.title.trim() !== '') {
                        existing.title = detail.title.trim();
                    }
                    ensureAncestorsExpanded(pageId, { persist: true });
                    renderAll({ ensureActiveVisible: true });
                    recordVisit(pageId);
                } else {
                    recordVisit(pageId);
                    loadTree({ silent: true });
                }
            }),
        );

        unsubs.push(
            app.on('pages-changed', () => {
                if (state.loading && !state.loaded) {
                    pendingRefresh = true;
                    return;
                }
                loadTree({ silent: true });
            }),
        );
    }

    // Kick off non-blocking initial load.
    loadTree({ initial: true });

    return () => {
        for (const unsub of unsubs) {
            if (typeof unsub === 'function') {
                unsub();
            }
        }
    };
}
