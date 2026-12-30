/**
 * Pure state, query, and formatting helpers for wiki All pages and Pages I own views.
 * Safe to import in Node unit tests without a DOM.
 */

/**
 * @typedef {'home' | 'all_pages' | 'owned'} WikiTab
 * @typedef {'table' | 'list'} WikiInventoryLayout
 * @typedef {'asc' | 'desc'} WikiSortDirection
 * @typedef {{
 *   rootPageId: number,
 *   tab: WikiTab,
 *   search: string,
 *   owner: number,
 *   section: string,
 *   reviewStatus: string,
 *   sortBy: string,
 *   sortDirection: WikiSortDirection,
 *   page: number,
 *   perPage: number,
 *   layout: '' | WikiInventoryLayout,
 * }} WikiViewState
 */

/** @type {ReadonlyArray<{ id: WikiTab, label: string }>} */
export const WIKI_TABS = Object.freeze([
    { id: 'home', label: 'Home' },
    { id: 'all_pages', label: 'All pages' },
    { id: 'owned', label: 'Pages I own' },
]);

export const WIKI_SORT_FIELDS = Object.freeze([
    'title',
    'path',
    'owner',
    'section',
    'reviewStatus',
    'reviewer',
    'reviewedAt',
    'modifiedAt',
]);

export const WIKI_REVIEW_STATUS_OPTIONS = Object.freeze([
    { value: 'verified', label: 'Verified' },
    { value: 'needs_review', label: 'Needs review' },
    { value: 'unreviewed', label: 'Unreviewed' },
]);

export const WIKI_DEFAULT_FIELDS = Object.freeze([
    'path',
    'owner',
    'section',
    'reviewStatus',
    'reviewer',
    'reviewedAt',
]);

/** @type {Readonly<WikiViewState>} */
export const DEFAULT_WIKI_STATE = Object.freeze({
    rootPageId: 0,
    tab: 'home',
    search: '',
    owner: 0,
    section: '',
    reviewStatus: '',
    sortBy: 'title',
    sortDirection: 'asc',
    page: 1,
    perPage: 20,
    layout: '',
});

/**
 * Normalize a wiki tab identifier.
 *
 * @param {unknown} value
 * @returns {WikiTab}
 */
export function normalizeWikiTab(value) {
    if (value === 'all_pages' || value === 'owned' || value === 'home') {
        return value;
    }
    return 'home';
}

/**
 * Normalize a persisted or history-carried wiki view state object.
 *
 * @param {unknown} raw
 * @returns {WikiViewState}
 */
export function normalizeWikiState(raw) {
    if (!raw || typeof raw !== 'object') {
        return { ...DEFAULT_WIKI_STATE };
    }
    const input = /** @type {Record<string, unknown>} */ (raw);
    const rootPageId = Number(input.rootPageId);
    const owner = Number(input.owner);
    const page = Number(input.page);
    const perPage = Number(input.perPage);
    const tab = normalizeWikiTab(input.tab);
    const search = typeof input.search === 'string' ? input.search.slice(0, 200) : '';
    const section =
        typeof input.section === 'string' && /^[a-z0-9_-]{1,64}$/i.test(input.section.trim())
            ? input.section.trim().toLowerCase()
            : '';
    const reviewStatus =
        input.reviewStatus === 'verified' ||
        input.reviewStatus === 'needs_review' ||
        input.reviewStatus === 'unreviewed'
            ? input.reviewStatus
            : '';
    const sortBy =
        typeof input.sortBy === 'string' && WIKI_SORT_FIELDS.includes(input.sortBy)
            ? input.sortBy
            : 'title';
    const sortDirection = input.sortDirection === 'desc' ? 'desc' : 'asc';
    const layout = input.layout === 'table' || input.layout === 'list' ? input.layout : '';

    return {
        rootPageId: Number.isSafeInteger(rootPageId) && rootPageId > 0 ? rootPageId : 0,
        tab,
        search,
        owner: tab === 'owned' ? 0 : Number.isSafeInteger(owner) && owner > 0 ? owner : 0,
        section: section === 'all' ? '' : section,
        reviewStatus,
        sortBy,
        sortDirection,
        page: Number.isSafeInteger(page) && page >= 1 ? page : 1,
        perPage: Number.isSafeInteger(perPage) ? Math.min(100, Math.max(1, perPage)) : 20,
        layout,
    };
}

/**
 * Return the human-readable tab label.
 *
 * @param {unknown} tab
 * @returns {string}
 */
export function wikiTabLabel(tab) {
    const normalized = normalizeWikiTab(tab);
    const match = WIKI_TABS.find((item) => item.id === normalized);
    return match ? match.label : 'Home';
}

/**
 * Build a clear return-navigation label when returning from a document back to a wiki view.
 *
 * @param {unknown} origin
 * @returns {string}
 */
export function wikiReturnLabel(origin) {
    const state = normalizeWikiState(origin);
    if (state.tab === 'owned') {
        return state.reviewStatus === 'needs_review'
            ? 'Back to Pages I own (Needs review)'
            : 'Back to Pages I own';
    }
    if (state.tab === 'all_pages') {
        return 'Back to All pages';
    }
    return 'Back to Wiki Home';
}

/**
 * Convert normalized wiki state into REST query params for GET /wp-mem/v1/wiki/index.
 *
 * @param {Partial<WikiViewState>} rawState
 * @returns {Record<string, string | number>}
 */
export function wikiInventoryQueryParams(rawState = DEFAULT_WIKI_STATE) {
    const state = normalizeWikiState(rawState);
    /** @type {Record<string, string | number>} */
    const params = {
        view: state.tab,
        page: state.page,
        per_page: state.perPage,
    };

    if (state.rootPageId > 0) {
        params.root_page_id = state.rootPageId;
    }

    if (state.tab === 'all_pages' || state.tab === 'owned') {
        params.include_uncategorized = '1';
        params.sort_by = state.sortBy;
        params.sort_direction = state.sortDirection;
    }

    if (state.tab === 'owned') {
        params.owned_by_me = '1';
    } else if (state.owner > 0) {
        params.owner = state.owner;
    }

    // Keep trailing spaces in the controlled input while typing the next word.
    if (state.search.trim()) {
        params.search = state.search.trim();
    }
    if (state.section) {
        params.section = state.section;
    }
    if (state.reviewStatus) {
        params.review_status = state.reviewStatus;
    }

    return params;
}

/**
 * Build a WordPress DataViews view object from wiki state.
 *
 * @param {Partial<WikiViewState>} rawState
 * @param {{ compact?: boolean, visibleFields?: string[], pendingFilterFields?: string[] }} [options={}]
 * @returns {{
 *   type: WikiInventoryLayout,
 *   titleField: string,
 *   search: string,
 *   page: number,
 *   perPage: number,
 *   sort: { field: string, direction: WikiSortDirection },
 *   filters: Array<{ field: string, operator: 'is', value?: string }>,
 *   fields: string[],
 * }}
 */
export function wikiInventoryViewFromState(rawState, options = {}) {
    const state = normalizeWikiState(rawState);
    const defaultLayout = options.compact ? 'list' : 'table';
    const type = state.layout || defaultLayout;

    /** @type {Array<{ field: string, operator: 'is', value?: string }>} */
    const filters = [];
    const seenFields = new Set();
    if (state.tab !== 'owned' && state.owner > 0) {
        filters.push({ field: 'owner', operator: 'is', value: String(state.owner) });
        seenFields.add('owner');
    }
    if (state.section) {
        filters.push({ field: 'section', operator: 'is', value: state.section });
        seenFields.add('section');
    }
    if (state.reviewStatus) {
        filters.push({ field: 'reviewStatus', operator: 'is', value: state.reviewStatus });
        seenFields.add('reviewStatus');
    }

    // Preserve DataViews' newly added empty filter stubs while the user picks a value from the popover.
    const allowedPending = state.tab === 'owned' ? ['section', 'reviewStatus'] : ['owner', 'section', 'reviewStatus'];
    if (Array.isArray(options.pendingFilterFields)) {
        for (const field of options.pendingFilterFields) {
            if (allowedPending.includes(field) && !seenFields.has(field)) {
                filters.push({ field, operator: 'is', value: undefined });
                seenFields.add(field);
            }
        }
    }

    const baseFields =
        Array.isArray(options.visibleFields) && options.visibleFields.length
            ? options.visibleFields
            : [...WIKI_DEFAULT_FIELDS];

    return {
        type,
        titleField: 'title',
        search: state.search,
        page: state.page,
        perPage: state.perPage,
        sort: { field: state.sortBy, direction: state.sortDirection },
        filters,
        fields: baseFields,
    };
}

/**
 * Extract a single string filter value for a field from a DataViews filters array.
 *
 * @param {unknown} filters
 * @param {string} field
 * @returns {string}
 */
export function wikiFilterValue(filters, field) {
    if (!Array.isArray(filters)) return '';
    const match = filters.find(
        (entry) =>
            entry &&
            entry.field === field &&
            (typeof entry.value === 'string' || typeof entry.value === 'number') &&
            String(entry.value).trim() !== ''
    );
    return match ? String(match.value).trim() : '';
}

/**
 * Apply an incoming DataViews view change onto wiki state, resetting to page 1 when
 * search, filters, sorting, or page size change.
 *
 * @param {Partial<WikiViewState>} currentRaw
 * @param {Record<string, any>} incoming
 * @returns {WikiViewState}
 */
export function nextWikiInventoryState(currentRaw, incoming = {}) {
    const current = normalizeWikiState(currentRaw);
    const nextSearch =
        typeof incoming.search === 'string' ? incoming.search.slice(0, 200) : current.search;
    const filtersProvided = Array.isArray(incoming.filters);
    const rawOwner = filtersProvided ? Number(wikiFilterValue(incoming.filters, 'owner')) : current.owner;
    const nextOwner =
        current.tab === 'owned'
            ? 0
            : Number.isSafeInteger(rawOwner) && rawOwner > 0
              ? rawOwner
              : 0;
    const rawSection = filtersProvided ? wikiFilterValue(incoming.filters, 'section') : current.section;
    const nextSection =
        typeof rawSection === 'string' && /^[a-z0-9_-]{1,64}$/i.test(rawSection) && rawSection.toLowerCase() !== 'all'
            ? rawSection.toLowerCase()
            : '';
    const rawStatus = filtersProvided
        ? wikiFilterValue(incoming.filters, 'reviewStatus')
        : current.reviewStatus;
    const nextReviewStatus =
        rawStatus === 'verified' || rawStatus === 'needs_review' || rawStatus === 'unreviewed'
            ? rawStatus
            : '';

    const rawSortField = incoming.sort?.field ?? current.sortBy;
    const nextSortBy =
        typeof rawSortField === 'string' && WIKI_SORT_FIELDS.includes(rawSortField)
            ? rawSortField
            : current.sortBy;
    const rawSortDir = incoming.sort?.direction ?? current.sortDirection;
    const nextSortDirection = rawSortDir === 'desc' ? 'desc' : 'asc';

    const rawPerPage = Number(incoming.perPage);
    const nextPerPage = Number.isFinite(rawPerPage)
        ? Math.min(100, Math.max(1, Math.floor(rawPerPage)))
        : current.perPage;

    const nextLayout =
        incoming.type === 'table' || incoming.type === 'list' ? incoming.type : current.layout;

    const resetPage =
        current.search !== nextSearch ||
        current.owner !== nextOwner ||
        current.section !== nextSection ||
        current.reviewStatus !== nextReviewStatus ||
        current.sortBy !== nextSortBy ||
        current.sortDirection !== nextSortDirection ||
        current.perPage !== nextPerPage;

    const rawPage = Number(incoming.page);
    const nextPage = resetPage
        ? 1
        : Number.isFinite(rawPage) && rawPage >= 1
          ? Math.floor(rawPage)
          : current.page;

    return {
        ...current,
        search: nextSearch,
        owner: nextOwner,
        section: nextSection,
        reviewStatus: nextReviewStatus,
        sortBy: nextSortBy,
        sortDirection: nextSortDirection,
        perPage: nextPerPage,
        page: nextPage,
        layout: nextLayout,
    };
}

/**
 * Reconcile client wikiState.page against the server-clamped pagination.page so
 * DataViews and persisted back-navigation history never retain a stale page number.
 *
 * @param {WikiViewState} state
 * @param {Record<string, any> | null | undefined} data
 * @returns {WikiViewState}
 */
export function reconcileWikiPagination(state, data) {
    if (!state || state.tab === 'home') {
        return state;
    }
    const rawServerPage = Number(data?.pagination?.page);
    if (!Number.isSafeInteger(rawServerPage) || rawServerPage < 1) {
        return state;
    }
    if (rawServerPage === state.page) {
        return state;
    }
    return {
        ...state,
        page: rawServerPage,
    };
}

/**
 * The wiki history entry and the reader's return link share the same origin.
 *
 * @param {WikiViewState} state
 * @param {Record<string, any>} data
 * @param {string} [search] Current DataViews input, including a pending clear.
 * @returns {WikiViewState}
 */
export function wikiPageOrigin(state, data, search) {
    const reconciled = reconcileWikiPagination(state, data);
    const origin = {
        ...reconciled,
        rootPageId: reconciled.rootPageId || Number(data?.rootPageId || 0),
    };
    return typeof search === 'string' && origin.tab !== 'home'
        ? nextWikiInventoryState(origin, { search })
        : normalizeWikiState(origin);
}

/**
 * Consume dynamic section definitions from the wiki index (#498 compatible).
 *
 * Reads availableSections or #498 sectionDefinitions ({key, label, legacyCategory}),
 * falling back to sections keys for legacy payloads.
 *
 * @param {Record<string, any> | null | undefined} index
 * @returns {Array<{ key: string, label: string, count: number }>}
 */
export function wikiSectionChoices(index) {
    if (Array.isArray(index?.availableSections) && index.availableSections.length > 0) {
        return index.availableSections
            .filter((sec) => sec && typeof sec.key === 'string' && sec.key)
            .map((sec) => ({
                key: sec.key,
                label: String(sec.label || sec.key),
                count: Number(sec.count || 0),
            }));
    }

    if (Array.isArray(index?.sectionDefinitions) && index.sectionDefinitions.length > 0) {
        const list = index.sectionDefinitions
            .filter((sec) => sec && typeof sec.key === 'string' && sec.key)
            .map((sec) => ({
                key: sec.key,
                label: String(sec.label || sec.key),
                count: Number(sec.count ?? (Array.isArray(index?.sections?.[sec.key]) ? index.sections[sec.key].length : 0)),
            }));
        if (Array.isArray(index?.sections?.uncategorized)) {
            list.push({
                key: 'uncategorized',
                label: 'Uncategorized',
                count: index.sections.uncategorized.length,
            });
        }
        return list;
    }

    const fallbackLabels = {
        guides: 'Guides',
        policies: 'Policies',
        decisions: 'Decisions',
        uncategorized: 'Uncategorized',
    };
    const keys = Object.keys(index?.sections || {});
    const resolvedKeys = keys.length ? keys : ['guides', 'policies', 'decisions'];
    return resolvedKeys.map((key) => ({
        key,
        label:
            fallbackLabels[key] ||
            key.replace(/[-_]+/g, ' ').replace(/^\w/, (ch) => ch.toUpperCase()),
        count: Array.isArray(index?.sections?.[key]) ? index.sections[key].length : 0,
    }));
}

/**
 * Consume permission-filtered owner choices from the wiki index.
 *
 * @param {Record<string, any> | null | undefined} index
 * @returns {Array<{ id: number, name: string }>}
 */
export function wikiOwnerChoices(index) {
    if (!Array.isArray(index?.owners)) {
        return [];
    }
    return index.owners
        .filter((owner) => owner && Number(owner.id) > 0 && typeof owner.name === 'string' && owner.name.trim())
        .map((owner) => ({
            id: Number(owner.id),
            name: owner.name.trim(),
        }));
}

/**
 * Consume readable wiki homes from the shared get_readable_homes() interface.
 *
 * @param {Record<string, any> | null | undefined} index
 * @returns {Array<{ id: number, title: string }>}
 */
export function wikiHomeChoices(index) {
    if (!Array.isArray(index?.homes)) {
        return [];
    }
    return index.homes
        .filter((home) => home && Number(home.id) > 0)
        .map((home) => ({
            id: Number(home.id),
            title: String(home.title || '(Untitled)'),
        }));
}

/**
 * Format credited WordPress post_author owner label, strictly distinct from reviewer.
 *
 * @param {{ ownerName?: string | null, reviewedByName?: string | null } | null | undefined} item
 * @returns {string}
 */
export function wikiOwnerLabel(item) {
    const name = typeof item?.ownerName === 'string' ? item.ownerName.trim() : '';
    return name || 'Unassigned';
}

/**
 * Format distinct reviewer label for an inventory row.
 *
 * @param {{ ownerName?: string | null, reviewedByName?: string | null } | null | undefined} item
 * @returns {string}
 */
export function wikiReviewerLabel(item) {
    const name = typeof item?.reviewedByName === 'string' ? item.reviewedByName.trim() : '';
    return name || '—';
}

/**
 * Format last review date label for an inventory row.
 *
 * @param {{ reviewedAt?: string | null } | null | undefined} item
 * @returns {string}
 */
export function wikiReviewedDateLabel(item) {
    const value = typeof item?.reviewedAt === 'string' ? item.reviewedAt.trim() : '';
    if (!value) return '—';
    return value.length >= 10 ? value.slice(0, 10) : value;
}

/**
 * Format readable ancestor path for an inventory row.
 *
 * @param {{ path?: string[] } | null | undefined} item
 * @returns {string}
 */
export function wikiPathLabel(item) {
    return Array.isArray(item?.path) && item.path.length ? item.path.join(' / ') : '—';
}

/**
 * Resolve keyboard arrow navigation between wiki view tabs.
 *
 * @param {string} currentTab
 * @param {string} key
 * @param {string} [dir='ltr']
 * @returns {WikiTab | null}
 */
export function nextWikiTabForKey(currentTab, key, dir = 'ltr') {
    const index = WIKI_TABS.findIndex((tab) => tab.id === normalizeWikiTab(currentTab));
    if (index < 0) return null;
    const stepRight = dir === 'rtl' ? -1 : 1;
    if (key === 'ArrowRight') {
        return WIKI_TABS[(index + stepRight + WIKI_TABS.length) % WIKI_TABS.length].id;
    }
    if (key === 'ArrowLeft') {
        return WIKI_TABS[(index - stepRight + WIKI_TABS.length) % WIKI_TABS.length].id;
    }
    if (key === 'Home') {
        return WIKI_TABS[0].id;
    }
    if (key === 'End') {
        return WIKI_TABS[WIKI_TABS.length - 1].id;
    }
    return null;
}
