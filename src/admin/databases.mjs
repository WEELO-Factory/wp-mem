/**
 * WordPress workspace database management module (#85, #4, #40–58).
 *
 * Exports pure state/view helpers (safe to import under Node without DOM globals)
 * and mount(app) to integrate collections, views, record properties, and live
 * embedded database listings into the wp-mem workspace shell.
 */

export const OPERATORS_BY_TYPE = Object.freeze({
    text: ['contains', 'not_contains', 'eq', 'neq', 'is_empty', 'is_not_empty'],
    boolean: ['eq', 'neq', 'is_empty', 'is_not_empty'],
    number: ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_empty', 'is_not_empty'],
    date: ['on', 'before', 'after', 'on_or_before', 'on_or_after', 'is_empty', 'is_not_empty'],
    person: ['is_me', 'is_not_me', 'eq', 'neq', 'is_empty', 'is_not_empty'],
    status: ['eq', 'neq', 'in', 'is_empty', 'is_not_empty'],
    tags: ['contains', 'not_contains', 'is_empty', 'is_not_empty'],
    relation: ['contains', 'not_contains', 'is_empty', 'is_not_empty'],
});

const OPERATOR_LABELS = {
    eq: 'is',
    neq: 'is not',
    contains: 'contains',
    not_contains: 'does not contain',
    gt: '>',
    gte: '>=',
    lt: '<',
    lte: '<=',
    on: 'is on',
    before: 'is before',
    after: 'is after',
    on_or_before: 'on or before',
    on_or_after: 'on or after',
    is_me: 'is me',
    is_not_me: 'is not me',
    in: 'is one of',
    is_empty: 'is empty',
    is_not_empty: 'is not empty',
};

const FIELD_TYPES = ['text', 'number', 'date', 'boolean', 'person', 'status', 'tags', 'relation'];

const STATUS_TONES = ['slate', 'blue', 'amber', 'green', 'purple', 'rose'];

/**
 * Choose an effective database view layout given the requested layout and available
 * schema field types. Falls back to "table" for unknown layouts or when a required
 * field type (status for board, date for calendar) is absent.
 *
 * @param {{ layout?: string, types?: string[] }} input
 * @returns {'table' | 'list' | 'grid' | 'board' | 'calendar'}
 */
export function chooseLayout({ layout, types = [] } = {}) {
    const normalizedLayout = typeof layout === 'string' ? layout.trim().toLowerCase() : '';
    const typeSet = new Set(
        Array.isArray(types)
            ? types.filter((item) => typeof item === 'string').map((item) => item.trim().toLowerCase())
            : [],
    );

    if (normalizedLayout === 'table') {
        return 'table';
    }
    if (normalizedLayout === 'grid' || normalizedLayout === 'gallery') return 'grid';
    if (normalizedLayout === 'list') {
        return 'list';
    }
    if (normalizedLayout === 'board') {
        return typeSet.has('status') ? 'board' : 'table';
    }
    if (normalizedLayout === 'calendar') {
        return typeSet.has('date') ? 'calendar' : 'table';
    }
    return 'table';
}

/**
 * Apply the result of a server-saved record edit to an existing list of records.
 * Rejected edits (ok !== true) leave the prior records completely intact.
 * Accepted edits update the matching source row exactly once and preserve neighbors.
 *
 * @param {{ records?: Array<Record<string, any>>, result?: { ok?: boolean, created?: boolean, record?: Record<string, any> } }} input
 * @returns {Array<Record<string, any>>}
 */
export function applySavedRecord({ records = [], result } = {}) {
    const source = Array.isArray(records) ? records.map((item) => structuredClone(item)) : [];

    if (!result || result.ok !== true || !result.record || result.record.id === undefined || result.record.id === null) {
        return source;
    }

    const updatedRecord = structuredClone(result.record);
    const targetId = updatedRecord.id;
    let replaced = false;
    const next = [];

    for (const item of source) {
        if (item && item.id === targetId) {
            if (!replaced) {
                next.push(updatedRecord);
                replaced = true;
            }
            continue;
        }
        next.push(item);
    }

    if (!replaced && result.created === true) {
        next.push(updatedRecord);
    }

    return next;
}

/**
 * Return valid filter operators for a given typed field.
 *
 * @param {string} type
 * @returns {string[]}
 */
export function getOperatorsForType(type) {
    const key = typeof type === 'string' ? type.toLowerCase() : 'text';
    return [...(OPERATORS_BY_TYPE[key] || OPERATORS_BY_TYPE.text)];
}

/**
 * Strict YYYY-MM-DD calendar date validation (rejects e.g. 2026-06-31).
 *
 * @param {string} value
 * @returns {boolean}
 */
export function isValidDateString(value) {
    if (typeof value !== 'string') {
        return false;
    }
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value.trim());
    if (!match) {
        return false;
    }
    const year = Number.parseInt(match[1], 10);
    const month = Number.parseInt(match[2], 10);
    const day = Number.parseInt(match[3], 10);
    if (month < 1 || month > 12 || day < 1 || day > 31) {
        return false;
    }
    const check = new Date(Date.UTC(year, month - 1, day));
    return (
        check.getUTCFullYear() === year &&
        check.getUTCMonth() === month - 1 &&
        check.getUTCDate() === day
    );
}

/**
 * Client-side pre-validation matching server schema rules.
 *
 * @param {Record<string, any>} field
 * @param {any} value
 * @returns {{ ok: boolean, value: any, error: string }}
 */
export function validateFieldValue(field, value) {
    const type = field?.type || 'text';
    if (value === null || value === undefined || value === '') {
        if (type === 'tags' || type === 'relation') {
            return { ok: true, value: [], error: '' };
        }
        if (type === 'boolean' || type === 'number' || type === 'person') {
            return { ok: true, value: null, error: '' };
        }
        return { ok: true, value: '', error: '' };
    }

    if (type === 'boolean') {
        if ([true, false, 1, 0, 'true', 'false', '1', '0'].includes(value)) {
            return { ok: true, value: [true, 1, 'true', '1'].includes(value), error: '' };
        }
        return { ok: false, value: null, error: 'Choose true or false.' };
    }
    if (type === 'number') {
        const num = Number(value);
        if (!Number.isFinite(num)) {
            return { ok: false, value: null, error: 'Enter a valid number.' };
        }
        return { ok: true, value: num, error: '' };
    }

    if (type === 'date') {
        if (!isValidDateString(String(value))) {
            return { ok: false, value: null, error: 'Enter a valid date (YYYY-MM-DD).' };
        }
        return { ok: true, value: String(value).trim(), error: '' };
    }

    if (type === 'status') {
        const str = String(value).trim();
        const opts = Array.isArray(field.options) ? field.options : [];
        if (opts.length > 0 && !opts.includes(str)) {
            return { ok: false, value: null, error: `Invalid status "${str}".` };
        }
        return { ok: true, value: str, error: '' };
    }

    if (type === 'tags') {
        const arr = Array.isArray(value)
            ? value.map((v) => String(v).trim()).filter(Boolean)
            : String(value)
                  .split(',')
                  .map((v) => v.trim())
                  .filter(Boolean);
        const opts = Array.isArray(field.options) ? field.options : [];
        for (const tag of arr) {
            if (opts.length > 0 && !opts.includes(tag)) {
                return { ok: false, value: null, error: `Unlisted tag "${tag}".` };
            }
        }
        return { ok: true, value: [...new Set(arr)], error: '' };
    }

    if (type === 'person') {
        const id = Number.parseInt(String(value), 10);
        if (!Number.isInteger(id) || id < 0) {
            return { ok: false, value: null, error: 'Select a valid person.' };
        }
        return { ok: true, value: id === 0 ? null : id, error: '' };
    }

    if (type === 'relation') {
        const ids = Array.isArray(value)
            ? [...new Set(value.map((v) => Number.parseInt(String(v), 10)).filter((n) => n > 0))]
            : [];
        return { ok: true, value: ids, error: '' };
    }

    return { ok: true, value: String(value), error: '' };
}

/**
 * Group records into ordered Kanban status lanes plus an Unassigned lane when needed (#47).
 *
 * @param {Array<Record<string, any>>} records
 * @param {Record<string, any> | null} statusField
 * @returns {Array<{ key: string, label: string, isUnassigned: boolean, records: Array<Record<string, any>> }>}
 */
export function groupRecordsForBoard(records, statusField) {
    const fieldId = statusField?.id || 'status';
    const options = Array.isArray(statusField?.options) ? statusField.options : [];
    const lanes = options.map((opt) => ({
        key: opt,
        label: opt,
        isUnassigned: false,
        records: [],
    }));
    const laneMap = new Map(lanes.map((lane) => [lane.key, lane]));
    const unassigned = [];

    for (const rec of records) {
        const val = rec?.fields ? rec.fields[fieldId] : rec?.[fieldId];
        const key = typeof val === 'string' ? val.trim() : '';
        if (key && laneMap.has(key)) {
            laneMap.get(key).records.push(rec);
        } else {
            unassigned.push(rec);
        }
    }

    if (unassigned.length > 0) {
        lanes.push({
            key: '',
            label: 'Unassigned',
            isUnassigned: true,
            records: unassigned,
        });
    }

    return lanes;
}

/**
 * Build a calendar month matrix for a specific date field, keeping undated records separate (#48).
 *
 * @param {Array<Record<string, any>>} records
 * @param {string} dateFieldId
 * @param {number} year Full year e.g. 2026
 * @param {number} month 0-indexed month (0 = January, 11 = December)
 * @returns {{ year: number, month: number, days: Array<{ iso: string, day: number, inMonth: boolean, records: Array<Record<string, any>> }>, undated: Array<Record<string, any>> }}
 */
export function buildCalendarMonth(records, dateFieldId, year, month) {
    const first = new Date(Date.UTC(year, month, 1));
    const startDow = first.getUTCDay(); // 0=Sun..6=Sat
    const daysInMonth = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();

    const byIso = new Map();
    const undated = [];

    for (const rec of records) {
        const raw = rec?.fields ? rec.fields[dateFieldId] : rec?.[dateFieldId];
        if (typeof raw === 'string' && isValidDateString(raw)) {
            const iso = raw.trim();
            if (!byIso.has(iso)) {
                byIso.set(iso, []);
            }
            byIso.get(iso).push(rec);
        } else {
            undated.push(rec);
        }
    }

    const pad = (n) => String(n).padStart(2, '0');
    const days = [];
    const totalCells = Math.ceil((startDow + daysInMonth) / 7) * 7;

    for (let i = 0; i < totalCells; i += 1) {
        const dateObj = new Date(Date.UTC(year, month, 1 - startDow + i));
        const y = dateObj.getUTCFullYear();
        const m = dateObj.getUTCMonth();
        const d = dateObj.getUTCDate();
        const iso = `${y}-${pad(m + 1)}-${pad(d)}`;
        days.push({
            iso,
            day: d,
            inMonth: y === year && m === month,
            records: byIso.get(iso) || [],
        });
    }

    return { year, month, days, undated };
}

/* ========================================================================== *
 * DOM Helpers (only invoked inside mount(app) in browser context)
 * ========================================================================== */

function el(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) {
        if (value === undefined || value === null || value === false) {
            continue;
        }
        if (key === 'className') {
            node.className = value;
        } else if (key === 'text') {
            node.textContent = String(value);
        } else if (key === 'dataset' && typeof value === 'object') {
            for (const [dk, dv] of Object.entries(value)) {
                if (dv !== undefined && dv !== null) {
                    node.dataset[dk] = String(dv);
                }
            }
        } else if (key.startsWith('on') && typeof value === 'function') {
            node.addEventListener(key.slice(2).toLowerCase(), value);
        } else if (value === true) {
            node.setAttribute(key, '');
        } else {
            node.setAttribute(key, String(value));
        }
    }
    const list = Array.isArray(children) ? children : [children];
    for (const child of list) {
        if (child === null || child === undefined || child === false) {
            continue;
        }
        node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
    }
    return node;
}

function svgIcon(kind) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('width', '15');
    svg.setAttribute('height', '15');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.4');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('wm-db-icon');

    const paths = {
        database: [
            'M3 4.2c0-1.1 2.2-2 5-2s5 .9 5 2-2.2 2-5 2-5-.9-5-2Z',
            'M3 4.2v7.6c0 1.1 2.2 2 5 2s5-.9 5-2V4.2',
            'M3 8c0 1.1 2.2 2 5 2s5-.9 5-2',
        ],
        grid: ['M2 2h5v5H2z', 'M9 2h5v5H9z', 'M2 9h5v5H2z', 'M9 9h5v5H9z'],
        table: ['M2.5 3.5h11v9h-11z', 'M2.5 6.5h11', 'M6.5 6.5v6'],
        list: ['M5 4.5h8.5', 'M5 8h8.5', 'M5 11.5h8.5', 'M2.5 4.5h.5', 'M2.5 8h.5', 'M2.5 11.5h.5'],
        board: ['M2.5 3h3v10h-3z', 'M6.5 3h3v7h-3z', 'M10.5 3h3v9h-3z'],
        calendar: ['M2.5 4h11v9.5h-11z', 'M2.5 7h11', 'M5.5 2.5v2', 'M10.5 2.5v2'],
        plus: ['M8 3v10', 'M3 8h10'],
        link: ['M6.5 9.5 9.5 6.5', 'M5.2 10.8a2.3 2.3 0 0 1 0-3.3l1.3-1.3a2.3 2.3 0 0 1 3.3 0', 'M10.8 5.2a2.3 2.3 0 0 1 0 3.3l-1.3 1.3a2.3 2.3 0 0 1-3.3 0'],
        sliders: ['M3 4.5h10', 'M3 8h10', 'M3 11.5h10', 'M6 3v3', 'M10 6.5v3', 'M7 10v3'],
        search: ['M7.2 11.5a4.3 4.3 0 1 0 0-8.6 4.3 4.3 0 0 0 0 8.6Z', 'M13.5 13.5l-3-3'],
        lock: ['M4.5 7.5h7v5.5h-7z', 'M6 7.5V5.7a2 2 0 1 1 4 0v1.8'],
        template: ['M3.5 2.5h6l3 3v8h-9z', 'M9.5 2.5v3h3', 'M5.5 8.5h5', 'M5.5 11h3.5'],
        chevron: ['M6 4l4 4-4 4'],
    };

    for (const d of paths[kind] || paths.database) {
        const p = document.createElementNS(ns, 'path');
        p.setAttribute('d', d);
        svg.appendChild(p);
    }
    return svg;
}

function toneForOption(option, options = []) {
    const idx = Math.max(0, options.indexOf(option));
    return STATUS_TONES[idx % STATUS_TONES.length];
}

function buildQueryString(params) {
    const sp = new URLSearchParams();
    for (const [k, v] of Object.entries(params)) {
        if (v === undefined || v === null || v === '') {
            continue;
        }
        sp.set(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
    }
    const qs = sp.toString();
    return qs ? `?${qs}` : '';
}

function extractErrorMessage(err, fallback = 'Action failed.') {
    if (!err) {
        return fallback;
    }
    if (typeof err === 'string') {
        return err;
    }
    if (err.data && err.data.errors && typeof err.data.errors === 'object') {
        const first = Object.values(err.data.errors)[0];
        if (first) {
            return String(first);
        }
    }
    if (err.message) {
        return String(err.message);
    }
    return fallback;
}

/* ========================================================================== *
 * Main Workspace Mount (#85)
 * ========================================================================== */

/**
 * Mount the databases module into the wp-mem workspace app.
 *
 * @param {Record<string, any>} app
 */
export function mount(app) {
    if (!app || !app.root) {
        return;
    }

    const native = globalThis.wpMemDataViews;
    let mountedView = null;
    let mountedForm = null;
    const state = {
        nativeFilters: [],
        lanePages: {},
        dateField: '',
        databases: [],
        canCreate: Boolean(app.config?.canCreate),
        loadedList: false,
        expandedDbIds: new Set(),
        // Active full-page database state
        currentDbId: 0,
        database: null,
        activeView: null,
        records: [],
        pagination: { page: 1, perPage: 25, total: 0, totalPages: 1, hasMore: false },
        people: [],
        search: '',
        activePresetId: '',
        adHocFilters: [],
        sortOverride: null,
        groupByOverride: null,
        calendarYear: new Date().getFullYear(),
        calendarMonth: new Date().getMonth(),
        showFiltersPanel: false,
        showFieldsPanel: false,
        showSortPanel: false,
        requestSeq: 0,
        // Pending viewId when clicking a saved view in sidebar
        pendingViewByDb: new Map(),
    };

    const collectionsHost = () => app.root.querySelector('#wm-collections');
    const contentHost = () => app.root.querySelector('#wm-content');
    const breadcrumbsHost = () => app.root.querySelector('#wm-breadcrumbs');
    const panelsHost = () => app.root.querySelector('#wm-panels');

    function emitDatabaseState() {
        if (!state.database) {
            return;
        }
        app.emit('database', {
            id: state.database.id,
            title: state.database.title,
            viewTitle: state.activeView?.name || '',
            query: {
                viewId: state.activeView?.id || '',
                search: state.search.trim(),
                presetId: state.activePresetId,
                filters: [...state.adHocFilters, ...state.nativeFilters],
                sort: state.sortOverride ? structuredClone(state.sortOverride) : undefined,
            },
            records: state.records.map((rec) => ({
                id: rec.id,
                title: rec.title,
                fields: structuredClone(rec.fields || {}),
            })),
        });
    }

    function openDialog({ title, body, triggerEl = null }) {
        const host = panelsHost();
        if (!host) {
            return () => {};
        }
        host.innerHTML = '';

        const close = () => {
            mountedForm?.destroy();
            mountedForm = null;
            host.innerHTML = '';
            document.removeEventListener('keydown', onKey);
            if (triggerEl && typeof triggerEl.focus === 'function') {
                triggerEl.focus();
            }
        };

        const onKey = (ev) => {
            if (ev.key === 'Escape') {
                ev.preventDefault();
                close();
            }
        };
        document.addEventListener('keydown', onKey);

        const backdrop = el(
            'div',
            {
                className: 'wm-db-backdrop',
                role: 'dialog',
                'aria-modal': 'true',
                'aria-label': title,
                onClick: (ev) => {
                    if (ev.target === backdrop) {
                        close();
                    }
                },
            },
            [
                el('div', { className: 'wm-db-modal' }, [
                    el('div', { className: 'wm-db-modal-head' }, [
                        el('h2', { className: 'wm-db-modal-title', text: title }),
                        el('button', {
                            type: 'button',
                            className: 'wm-db-icon-btn',
                            'aria-label': 'Close dialog',
                            text: '×',
                            onClick: close,
                        }),
                    ]),
                    el('div', { className: 'wm-db-modal-body' }, [body(close)]),
                ]),
            ],
        );

        host.appendChild(backdrop);
        const focusable = backdrop.querySelector('input, select, textarea, button');
        if (focusable) {
            focusable.focus();
        }
        return close;
    }

    /* ---------------------------------------------------------------------- *
     * Sidebar Collections Surface (#wm-collections)
     * ---------------------------------------------------------------------- */

    function renderSidebarCollections() {
        const host = collectionsHost();
        if (!host) {
            return;
        }
        host.innerHTML = '';

        const header = el('div', { className: 'wm-db-sidebar-head' }, [
            el(
                'button',
                {
                    type: 'button',
                    className: 'wm-db-sidebar-heading',
                    dataset: { wmAction: 'databases' },
                    'aria-label': 'All databases',
                },
                [el('span', { text: 'Databases' })],
            ),
            state.canCreate
                ? el(
                      'button',
                      {
                          type: 'button',
                          className: 'wm-db-sidebar-add',
                          dataset: { wmAction: 'new-database' },
                          title: 'New database',
                          'aria-label': 'New database',
                      },
                      [svgIcon('plus')],
                  )
                : null,
        ]);

        host.appendChild(header);

        const list = el('div', { className: 'wm-db-sidebar-list', role: 'list' });

        if (!state.loadedList) {
            list.appendChild(el('div', { className: 'wm-db-sidebar-empty', text: 'Loading collections…' }));
        } else if (state.databases.length === 0) {
            list.appendChild(
                el('div', {
                    className: 'wm-db-sidebar-empty',
                    text: state.canCreate ? 'No databases yet.' : 'No shared databases.',
                }),
            );
        } else {
            const activeRoute = app.route || { view: '', id: 0 };
            for (const db of state.databases) {
                const isActiveDb = activeRoute.view === 'database' && Number(activeRoute.id) === Number(db.id);
                const isExpanded = isActiveDb || state.expandedDbIds.has(db.id);
                const itemWrap = el('div', { className: 'wm-db-sidebar-item', role: 'listitem' });

                const row = el('div', { className: 'wm-db-sidebar-row-wrap' }, [
                    el(
                        'button',
                        {
                            type: 'button',
                            className: `wm-db-caret${isExpanded ? ' is-open' : ''}`,
                            'aria-expanded': isExpanded ? 'true' : 'false',
                            'aria-label': `Toggle views for ${db.title}`,
                            onClick: (ev) => {
                                ev.stopPropagation();
                                if (state.expandedDbIds.has(db.id)) {
                                    state.expandedDbIds.delete(db.id);
                                } else {
                                    state.expandedDbIds.add(db.id);
                                }
                                renderSidebarCollections();
                            },
                        },
                        [svgIcon('chevron')],
                    ),
                    el(
                        'button',
                        {
                            type: 'button',
                            className: `wm-row wm-db-nav-row${isActiveDb ? ' is-active' : ''}`,
                            dataset: { wmAction: 'database', id: db.id },
                            'aria-current': isActiveDb ? 'page' : undefined,
                        },
                        [
                            svgIcon('database'),
                            el('span', { className: 'wm-db-nav-label', text: db.title }),
                            typeof db.recordCount === 'number'
                                ? el('span', { className: 'wm-db-nav-count', text: String(db.recordCount) })
                                : null,
                        ],
                    ),
                ]);

                itemWrap.appendChild(row);

                if (isExpanded && Array.isArray(db.views) && db.views.length > 0) {
                    const sub = el('div', { className: 'wm-db-sidebar-views' });
                    for (const view of db.views) {
                        const isActiveView =
                            isActiveDb && state.activeView && state.activeView.id === view.id;
                        sub.appendChild(
                            el(
                                'button',
                                {
                                    type: 'button',
                                    className: `wm-row wm-db-view-row${isActiveView ? ' is-active' : ''}`,
                                    onClick: () => {
                                        state.pendingViewByDb.set(db.id, view.id);
                                        if (isActiveDb) {
                                            switchActiveView(view.id);
                                        } else {
                                            app.go('database', db.id);
                                        }
                                    },
                                },
                                [
                                    svgIcon(view.effectiveLayout || view.layout || 'table'),
                                    el('span', { className: 'wm-db-nav-label', text: view.name }),
                                    view.visibility === 'private' ? svgIcon('lock') : null,
                                ],
                            ),
                        );
                    }
                    itemWrap.appendChild(sub);
                }

                list.appendChild(itemWrap);
            }
        }

        host.appendChild(list);
    }

    async function refreshCollectionsList() {
        try {
            const res = await app.api('/databases');
            state.databases = Array.isArray(res?.databases) ? res.databases : [];
            if (typeof res?.canCreate === 'boolean') {
                state.canCreate = res.canCreate;
            }
            state.loadedList = true;
            renderSidebarCollections();
            if (app.route?.view === 'databases') {
                renderDatabasesDirectory();
            }
        } catch (err) {
            state.loadedList = true;
            renderSidebarCollections();
        }
    }

    /* ---------------------------------------------------------------------- *
     * Create Database Modal
     * ---------------------------------------------------------------------- */

    function openCreateDatabaseDialog(triggerEl = null) {
        if (!state.canCreate) {
            app.notice('You do not have permission to create databases.', 'error');
            return;
        }

        openDialog({
            title: 'Create database',
            triggerEl,
            body: (close) => {
                const titleInput = el('input', {
                    type: 'text',
                    className: 'wm-db-input',
                    placeholder: 'e.g. Sprint Tasks, Release Tracker, Reading Queue',
                    required: true,
                });
                const descInput = el('textarea', {
                    className: 'wm-db-textarea',
                    rows: 2,
                    placeholder: 'Optional description…',
                });
                const layoutSelect = el('select', { className: 'wm-db-select' }, [
                    el('option', { value: 'table', text: 'Table (editable grid)' }),
                    el('option', { value: 'board', text: 'Board (Kanban by status)' }),
                    native ? el('option', { value: 'grid', text: 'Gallery' }) : null,
                    el('option', { value: 'list', text: 'List (compact queue)' }),
                    el('option', { value: 'calendar', text: 'Calendar (by due date)' }),
                ]);
                const errorBox = el('div', { className: 'wm-db-form-error', role: 'alert' });
                const submitBtn = el('button', {
                    type: 'submit',
                    className: 'wm-db-btn wm-db-btn--primary',
                    text: 'Create database',
                });

                const form = el(
                    'form',
                    {
                        className: 'wm-db-form',
                        onSubmit: async (ev) => {
                            ev.preventDefault();
                            const title = titleInput.value.trim();
                            if (!title) {
                                errorBox.textContent = 'Enter a name for this database.';
                                titleInput.focus();
                                return;
                            }
                            submitBtn.disabled = true;
                            errorBox.textContent = '';
                            try {
                                const created = await app.api('/databases', {
                                    method: 'POST',
                                    data: {
                                        title,
                                        description: descInput.value.trim(),
                                        layout: layoutSelect.value,
                                    },
                                });
                                close();
                                app.notice(`Created "${created.database.title}".`, 'info');
                                await refreshCollectionsList();
                                app.go('database', created.database.id);
                            } catch (err) {
                                submitBtn.disabled = false;
                                errorBox.textContent = extractErrorMessage(err, 'Could not create database.');
                            }
                        },
                    },
                    [
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Name' }),
                            titleInput,
                        ]),
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Description' }),
                            descInput,
                        ]),
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Default layout' }),
                            layoutSelect,
                        ]),
                        errorBox,
                        el('div', { className: 'wm-db-modal-actions' }, [
                            el('button', { type: 'button', className: 'wm-db-btn', text: 'Cancel', onClick: close }),
                            submitBtn,
                        ]),
                    ],
                );
                return form;
            },
        });
    }

    /* ---------------------------------------------------------------------- *
     * Databases Directory Route (#/databases)
     * ---------------------------------------------------------------------- */

    function renderBreadcrumbs(parts) {
        const host = breadcrumbsHost();
        if (!host) {
            return;
        }
        host.innerHTML = '';
        parts.forEach((part, idx) => {
            if (idx > 0) {
                host.appendChild(el('span', { className: 'wm-db-crumb-sep', text: '/', 'aria-hidden': 'true' }));
            }
            if (part.onClick) {
                host.appendChild(
                    el('button', {
                        type: 'button',
                        className: 'wm-db-crumb-btn',
                        text: part.label,
                        onClick: part.onClick,
                    }),
                );
            } else {
                host.appendChild(el('span', { className: 'wm-db-crumb-current', text: part.label }));
            }
        });
    }

    function renderDatabasesDirectory() {
        const host = contentHost();
        if (!host) {
            return;
        }
        renderBreadcrumbs([
            { label: 'Home', onClick: () => app.go('home', 0) },
            { label: 'Databases' },
        ]);

        host.innerHTML = '';
        const wrap = el('section', { className: 'wm-db-directory' });
        wrap.appendChild(
            el('header', { className: 'wm-db-dir-head' }, [
                el('div', {}, [
                    el('h1', { className: 'wm-db-title', text: 'Databases' }),
                    el('p', {
                        className: 'wm-db-subtitle',
                        text: 'Structured collections whose records open as full WordPress pages.',
                    }),
                ]),
                state.canCreate
                    ? el(
                          'button',
                          {
                              type: 'button',
                              className: 'wm-db-btn wm-db-btn--primary',
                              onClick: (ev) => openCreateDatabaseDialog(ev.currentTarget),
                          },
                          [svgIcon('plus'), el('span', { text: 'New database' })],
                      )
                    : null,
            ]),
        );

        if (state.databases.length === 0) {
            wrap.appendChild(
                el('div', { className: 'wm-db-empty-state' }, [
                    el('p', { text: 'No accessible databases yet.' }),
                    state.canCreate
                        ? el('button', {
                              type: 'button',
                              className: 'wm-db-btn wm-db-btn--primary',
                              text: 'Create your first database',
                              onClick: (ev) => openCreateDatabaseDialog(ev.currentTarget),
                          })
                        : null,
                ]),
            );
        } else {
            const grid = el('div', { className: 'wm-db-dir-grid' });
            for (const db of state.databases) {
                const card = el('article', { className: 'wm-db-dir-card' }, [
                    el('div', { className: 'wm-db-dir-card-head' }, [
                        svgIcon('database'),
                        el('h2', { className: 'wm-db-dir-card-title', text: db.title }),
                        el('span', {
                            className: 'wm-db-pill',
                            text: `${db.recordCount ?? 0} records`,
                        }),
                    ]),
                    db.description
                        ? el('p', { className: 'wm-db-dir-card-desc', text: db.description })
                        : null,
                    el(
                        'div',
                        { className: 'wm-db-dir-card-views' },
                        (db.views || []).map((v) =>
                            el(
                                'button',
                                {
                                    type: 'button',
                                    className: 'wm-db-chip',
                                    onClick: () => {
                                        state.pendingViewByDb.set(db.id, v.id);
                                        app.go('database', db.id);
                                    },
                                },
                                [svgIcon(v.effectiveLayout || v.layout), el('span', { text: v.name })],
                            ),
                        ),
                    ),
                    el('div', { className: 'wm-db-dir-card-foot' }, [
                        el('button', {
                            type: 'button',
                            className: 'wm-db-btn',
                            text: 'Open database',
                            onClick: () => app.go('database', db.id),
                        }),
                    ]),
                ]);
                grid.appendChild(card);
            }
            wrap.appendChild(grid);
        }

        host.appendChild(wrap);
    }

    /* ---------------------------------------------------------------------- *
     * Full-Page Database View (#/database/:id)
     * ---------------------------------------------------------------------- */

    async function loadDatabaseView(dbId, opts = {}) {
        const seq = ++state.requestSeq;
        const viewId =
            opts.viewId !== undefined
                ? opts.viewId
                : state.pendingViewByDb.get(dbId) || (state.currentDbId === dbId ? state.activeView?.id : '') || '';
        state.pendingViewByDb.delete(dbId);

        const page = opts.page !== undefined ? opts.page : state.pagination.page || 1;
        const perPage = opts.perPage ?? (state.pagination.perPage || undefined);
        if (page === 1 && !opts.refresh) state.lanePages = {};

        const qs = buildQueryString({
            viewId,
            month: `${state.calendarYear}-${String(state.calendarMonth + 1).padStart(2, '0')}`,
            dateField: state.dateField,
            lanePages: state.lanePages,
            search: state.search.trim(),
            presetId: state.activePresetId,
            filters: [...state.adHocFilters, ...state.nativeFilters],
            sort: state.sortOverride ? state.sortOverride : undefined,
            page,
            perPage,
        });

        try {
            const data = await app.api(`/databases/${dbId}${qs}`);
            if (seq !== state.requestSeq) {
                return;
            }
            state.currentDbId = dbId;
            state.database = data.database;
            state.activeView = data.activeView;
            state.records = Array.isArray(data.records) ? data.records : [];
            state.pagination = data.pagination || {
                page: 1,
                perPage: 25,
                total: state.records.length,
                totalPages: 1,
                hasMore: false,
            };
            state.people = Array.isArray(data.people) ? data.people : [];
            state.expandedDbIds.add(dbId);

            if (opts.refresh && mountedView) {
                mountedView.render(viewProps());
            } else {
                renderSidebarCollections();
                renderDatabaseWorkspace();
            }
            emitDatabaseState();
        } catch (err) {
            if (seq !== state.requestSeq) {
                return;
            }
            mountedView?.destroy();
            mountedView = null;
            const host = contentHost();
            if (host) {
                host.innerHTML = '';
                host.appendChild(
                    el('div', { className: 'wm-db-empty-state wm-db-empty-state--error', role: 'alert' }, [
                        el('h2', { text: 'Unable to open database' }),
                        el('p', { text: extractErrorMessage(err, 'This database is unavailable or you do not have access.') }),
                        el('button', {
                            type: 'button',
                            className: 'wm-db-btn',
                            text: 'Back to Databases',
                            onClick: () => app.go('databases', 0),
                        }),
                    ]),
                );
            }
        }
    }

    function clearWindow() {
        state.lanePages = {};
        state.dateField = '';
        state.nativeFilters = [];
        state.pagination.page = 1;
        state.pagination.perPage = 0;
    }

    function switchActiveView(viewId) {
        clearWindow();
        state.activePresetId = '';
        state.adHocFilters = [];
        state.sortOverride = null;
        state.groupByOverride = null;
        state.pagination.page = 1;
        loadDatabaseView(state.currentDbId, { viewId, page: 1 });
    }

    /**
     * Save a field or title edit to the server and update local state via applySavedRecord.
     * On rejection, rolls back cleanly and preserves the prior record intact (#85, #45, #47, #48).
     */
    async function saveRecordPatch(dbId, recordId, patch, onError) {
        const previous = state.currentDbId === dbId && state.records.find((row) => row.id === recordId);
        if (previous && !patch.revision) patch = { ...patch, revision: previous.revision };
        try {
            const res = await app.api(`/databases/${dbId}/records/${recordId}`, {
                method: 'PATCH',
                data: patch,
            });
            const savedResult = { ok: true, record: res.record };
            if (state.currentDbId === dbId) {
                // A saved edit can change the filter, order, month or lane membership.
                await loadDatabaseView(dbId, { refresh: true });
            }
            app.emit('database-record-updated', { dbId, record: res.record });
            app.emit('pages-changed', { id: recordId });
            return savedResult;
        } catch (err) {
            const rejectedResult = {
                ok: false,
                record: err?.data?.record || { id: recordId },
            };
            if (state.currentDbId === dbId) {
                state.records = applySavedRecord({ records: state.records, result: rejectedResult });
                renderDatabaseWorkspace();
                emitDatabaseState();
            }
            const msg = extractErrorMessage(err, 'Update rejected; previous value restored.');
            app.notice(msg, 'error');
            if (typeof onError === 'function') {
                onError(msg, err?.data?.errors || {});
            }
            return rejectedResult;
        }
    }

    /* ---------------------------------------------------------------------- *
     * Shared Typed Field Editor Widget (used by Table, Record Header, Embeds)
     * ---------------------------------------------------------------------- */

    function personNameById(userId, peopleList) {
        if (!userId) {
            return '';
        }
        const found = (peopleList || []).find((p) => Number(p.id) === Number(userId));
        return found ? found.name : `User #${userId}`;
    }

    function createFieldCell({ dbId, record, field, people, canEdit, onCommit, compact = false }) {
        const value = record.fields ? record.fields[field.id] : null;
        const wrap = el('div', {
            className: `wm-db-cell wm-db-cell--${field.type}${compact ? ' is-compact' : ''}`,
            dataset: { fieldId: field.id, recordId: record.id },
        });
        const errorSpan = el('span', { className: 'wm-db-cell-error', role: 'alert' });

        const commitValue = async (nextVal) => {
            errorSpan.textContent = '';
            const check = validateFieldValue(field, nextVal);
            if (!check.ok) {
                errorSpan.textContent = check.error;
                app.notice(check.error, 'error');
                return false;
            }
            const res = await onCommit(field.id, check.value, (errMsg) => {
                errorSpan.textContent = errMsg;
            });
            return res?.ok === true;
        };

        // Read-only rendering
        if (!canEdit) {
            if (field.type === 'status') {
                wrap.appendChild(
                    value
                        ? el('span', {
                              className: `wm-db-badge wm-db-tone--${toneForOption(value, field.options)}`,
                              text: value,
                          })
                        : el('span', { className: 'wm-db-muted', text: '—' }),
                );
            } else if (field.type === 'tags') {
                const list = Array.isArray(value) ? value : [];
                if (list.length === 0) {
                    wrap.appendChild(el('span', { className: 'wm-db-muted', text: '—' }));
                } else {
                    const tagsEl = el('div', { className: 'wm-db-tags' });
                    for (const t of list) {
                        tagsEl.appendChild(
                            el('span', {
                                className: `wm-db-badge wm-db-tone--${toneForOption(t, field.options)}`,
                                text: t,
                            }),
                        );
                    }
                    wrap.appendChild(tagsEl);
                }
            } else if (field.type === 'person') {
                const label = personNameById(value, people);
                wrap.appendChild(
                    el('span', { className: label ? '' : 'wm-db-muted', text: label || 'Unassigned' }),
                );
            } else if (field.type === 'relation') {
                const resolved = record.resolvedRelations?.[field.id] || [];
                if (resolved.length === 0) {
                    wrap.appendChild(el('span', { className: 'wm-db-muted', text: '—' }));
                } else {
                    const relWrap = el('div', { className: 'wm-db-relations' });
                    for (const item of resolved) {
                        relWrap.appendChild(
                            el('button', {
                                type: 'button',
                                className: 'wm-db-rel-pill',
                                text: item.title,
                                onClick: () => app.go('read', item.id),
                            }),
                        );
                    }
                    wrap.appendChild(relWrap);
                }
            } else {
                const display = value === null || value === undefined || value === '' ? '—' : String(value);
                wrap.appendChild(el('span', { className: display === '—' ? 'wm-db-muted' : '', text: display }));
            }
            return wrap;
        }

        // Editable controls by typed field (#41, #45, #54, #55)
        if (field.type === 'boolean') {
            const checkbox = el('input', {
                type: 'checkbox',
                'aria-label': field.name + ' for ' + record.title,
                onChange: async () => {
                    checkbox.disabled = true;
                    try {
                        if (!await commitValue(checkbox.checked)) checkbox.checked = Boolean(value);
                    } finally {
                        checkbox.disabled = false;
                    }
                },
            });
            checkbox.checked = value === true;
            wrap.appendChild(checkbox);
        } else if (field.type === 'status') {
            const sel = el('select', {
                className: `wm-db-inline-select wm-db-tone--${toneForOption(value, field.options)}`,
                'aria-label': `${field.name} for ${record.title}`,
                onChange: async () => {
                    const ok = await commitValue(sel.value);
                    if (!ok) {
                        sel.value = value || '';
                    }
                },
            });
            sel.appendChild(el('option', { value: '', text: '— Unassigned —' }));
            for (const opt of field.options || []) {
                sel.appendChild(el('option', { value: opt, text: opt, selected: opt === value }));
            }
            sel.value = value || '';
            wrap.appendChild(sel);
        } else if (field.type === 'person') {
            const sel = el('select', {
                className: 'wm-db-inline-select',
                'aria-label': `${field.name} for ${record.title}`,
                onChange: async () => {
                    const nextVal = sel.value ? Number.parseInt(sel.value, 10) : null;
                    const ok = await commitValue(nextVal);
                    if (!ok) {
                        sel.value = value ? String(value) : '';
                    }
                },
            });
            sel.appendChild(el('option', { value: '', text: 'Unassigned' }));
            for (const person of people || []) {
                sel.appendChild(
                    el('option', {
                        value: String(person.id),
                        text: person.name,
                        selected: Number(person.id) === Number(value),
                    }),
                );
            }
            sel.value = value ? String(value) : '';
            wrap.appendChild(sel);
        } else if (field.type === 'date') {
            const inp = el('input', {
                type: 'date',
                className: 'wm-db-inline-input',
                value: value || '',
                'aria-label': `${field.name} for ${record.title}`,
                onChange: async () => {
                    const ok = await commitValue(inp.value);
                    if (!ok) {
                        inp.value = value || '';
                    }
                },
            });
            wrap.appendChild(inp);
        } else if (field.type === 'number') {
            const inp = el('input', {
                type: 'text',
                inputmode: 'decimal',
                className: 'wm-db-inline-input wm-db-inline-input--num',
                value: value === null || value === undefined ? '' : String(value),
                placeholder: '—',
                'aria-label': `${field.name} for ${record.title}`,
                onKeydown: (ev) => {
                    if (ev.key === 'Enter') {
                        ev.preventDefault();
                        inp.blur();
                    } else if (ev.key === 'Escape') {
                        inp.value = value === null || value === undefined ? '' : String(value);
                        inp.blur();
                    }
                },
                onBlur: async () => {
                    const currentStr = value === null || value === undefined ? '' : String(value);
                    if (inp.value.trim() === currentStr) {
                        return;
                    }
                    const ok = await commitValue(inp.value.trim());
                    if (!ok) {
                        inp.value = currentStr;
                    }
                },
            });
            wrap.appendChild(inp);
        } else if (field.type === 'tags') {
            const currentTags = Array.isArray(value) ? [...value] : [];
            const tagsBox = el('div', { className: 'wm-db-tags' });
            for (const tag of currentTags) {
                tagsBox.appendChild(
                    el('span', { className: `wm-db-badge wm-db-tone--${toneForOption(tag, field.options)}` }, [
                        el('span', { text: tag }),
                        el('button', {
                            type: 'button',
                            className: 'wm-db-badge-x',
                            'aria-label': `Remove tag ${tag}`,
                            text: '×',
                            onClick: () => commitValue(currentTags.filter((t) => t !== tag)),
                        }),
                    ]),
                );
            }
            const available = (field.options || []).filter((opt) => !currentTags.includes(opt));
            if (available.length > 0) {
                const adder = el('select', {
                    className: 'wm-db-tag-add',
                    'aria-label': `Add ${field.name}`,
                    onChange: () => {
                        if (adder.value) {
                            commitValue([...currentTags, adder.value]);
                        }
                    },
                });
                adder.appendChild(el('option', { value: '', text: '+' }));
                for (const opt of available) {
                    adder.appendChild(el('option', { value: opt, text: opt }));
                }
                tagsBox.appendChild(adder);
            }
            wrap.appendChild(tagsBox);
        } else if (field.type === 'relation') {
            const currentIds = Array.isArray(value) ? [...value] : [];
            const resolved = record.resolvedRelations?.[field.id] || [];
            const relBox = el('div', { className: 'wm-db-relations' });
            for (const item of resolved) {
                relBox.appendChild(
                    el('span', { className: 'wm-db-rel-pill-wrap' }, [
                        el('button', {
                            type: 'button',
                            className: 'wm-db-rel-pill',
                            text: item.title,
                            onClick: () => app.go('read', item.id),
                        }),
                        el('button', {
                            type: 'button',
                            className: 'wm-db-badge-x',
                            'aria-label': `Unlink ${item.title}`,
                            text: '×',
                            onClick: () => commitValue(currentIds.filter((id) => Number(id) !== Number(item.id))),
                        }),
                    ]),
                );
            }
            relBox.appendChild(
                el('button', {
                    type: 'button',
                    className: 'wm-db-rel-add',
                    text: '+ Link',
                    onClick: (ev) =>
                        openRelationPickerDialog({
                            field,
                            currentIds,
                            triggerEl: ev.currentTarget,
                            onSelect: (nextIds) => commitValue(nextIds),
                        }),
                }),
            );
            wrap.appendChild(relBox);
        } else {
            const inp = el('input', {
                type: 'text',
                className: 'wm-db-inline-input',
                value: value || '',
                placeholder: '—',
                'aria-label': `${field.name} for ${record.title}`,
                onKeydown: (ev) => {
                    if (ev.key === 'Enter') {
                        ev.preventDefault();
                        inp.blur();
                    } else if (ev.key === 'Escape') {
                        inp.value = value || '';
                        inp.blur();
                    }
                },
                onBlur: async () => {
                    if (inp.value === (value || '')) {
                        return;
                    }
                    const ok = await commitValue(inp.value);
                    if (!ok) {
                        inp.value = value || '';
                    }
                },
            });
            wrap.appendChild(inp);
        }

        wrap.appendChild(errorSpan);
        return wrap;
    }

    function openRelationPickerDialog({ field, currentIds, triggerEl, onSelect }) {
        openDialog({
            title: `Link records (${field.name})`,
            triggerEl,
            body: (close) => {
                const selected = new Set(currentIds.map((id) => Number(id)));
                const searchInput = el('input', {
                    type: 'search',
                    className: 'wm-db-input',
                    placeholder: 'Search accessible records in target database…',
                });
                const listHost = el('div', { className: 'wm-db-rel-picker-list', text: 'Loading…' });

                const loadOptions = async (q = '') => {
                    try {
                        const res = await app.api(
                            `/databases/${field.targetDb}/relation-options${buildQueryString({ search: q })}`,
                        );
                        const opts = Array.isArray(res?.options) ? res.options : [];
                        listHost.innerHTML = '';
                        if (opts.length === 0) {
                            listHost.appendChild(el('p', { className: 'wm-db-muted', text: 'No matching records found.' }));
                            return;
                        }
                        for (const opt of opts) {
                            const checked = selected.has(Number(opt.id));
                            const cb = el('input', {
                                type: 'checkbox',
                                checked,
                                onChange: () => {
                                    if (cb.checked) {
                                        selected.add(Number(opt.id));
                                    } else {
                                        selected.delete(Number(opt.id));
                                    }
                                },
                            });
                            listHost.appendChild(
                                el('label', { className: 'wm-db-check-row' }, [
                                    cb,
                                    el('span', { text: opt.title }),
                                ]),
                            );
                        }
                    } catch (err) {
                        listHost.textContent = extractErrorMessage(err, 'Could not load target records.');
                    }
                };

                let timer = null;
                searchInput.addEventListener('input', () => {
                    clearTimeout(timer);
                    timer = setTimeout(() => loadOptions(searchInput.value.trim()), 180);
                });
                loadOptions('');

                return el('div', { className: 'wm-db-form' }, [
                    searchInput,
                    listHost,
                    el('div', { className: 'wm-db-modal-actions' }, [
                        el('button', { type: 'button', className: 'wm-db-btn', text: 'Cancel', onClick: close }),
                        el('button', {
                            type: 'button',
                            className: 'wm-db-btn wm-db-btn--primary',
                            text: 'Save links',
                            onClick: async () => {
                                close();
                                await onSelect([...selected]);
                            },
                        }),
                    ]),
                ]);
            },
        });
    }

    /* ---------------------------------------------------------------------- *
     * New Record Dialog with Template Picker (#4, #57)
     * ---------------------------------------------------------------------- */

    function openNewRecordDialog({ presetFields = {}, triggerEl = null, record = null } = {}) {
        const db = state.database;
        if (!db || (record ? !record.canEdit : !db.canCreateRecord)) {
            app.notice('You do not have permission to add records here.', 'error');
            return;
        }

        openDialog({
            title: record ? `Edit properties in ${db.title}` : `New record in ${db.title}`,
            triggerEl,
            body: (close) => {
                const titleInput = el('input', {
                    type: 'text',
                    className: 'wm-db-input',
                    placeholder: 'Record title…',
                    value: record?.title || '',
                    required: true,
                });

                // Template picker: Blank page always listed first (#57)
                const tplSelect = el('select', { className: 'wm-db-select' }, [
                    el('option', { value: '', text: 'Blank page' }),
                    ...(db.templates || []).map((t) =>
                        el('option', {
                            value: t.id,
                            text: t.description ? `${t.name} — ${t.description}` : t.name,
                        }),
                    ),
                ]);

                let changes = { ...presetFields };
                const properties = el('div', { className: 'wm-db-dataform' });
                if (native) {
                    mountedForm = native.mountForm(properties, {
                        schema: db.fields, people: state.people,
                        record: record || { fields: presetFields },
                        loadOptions: (id) => app.api(`/databases/${id}/relation-options`),
                        changed: (patch) => Object.assign(changes, patch),
                    });
                    tplSelect.addEventListener('change', () => {
                        const template = db.templates.find((t) => t.id === tplSelect.value);
                        changes = { ...presetFields };
                        mountedForm.render({ fields: { ...template?.fields, ...changes } });
                    });
                }
                const openAfterCb = el('input', { type: 'checkbox', checked: false });
                const errorBox = el('div', { className: 'wm-db-form-error', role: 'alert' });
                const submitBtn = el('button', {
                    type: 'submit',
                    className: 'wm-db-btn wm-db-btn--primary',
                    text: record ? 'Save changes' : 'Add record',
                });

                return el(
                    'form',
                    {
                        className: 'wm-db-form',
                        onSubmit: async (ev) => {
                            ev.preventDefault();
                            const title = titleInput.value.trim();
                            if (!title) {
                                errorBox.textContent = 'Enter a title for this record.';
                                titleInput.focus();
                                return;
                            }
                            submitBtn.disabled = true;
                            errorBox.textContent = '';
                            try {
                                if (record) {
                                    const saved = await saveRecordPatch(db.id, record.id, {
                                        title, fields: changes, revision: record.revision,
                                    }, (message) => { errorBox.textContent = message; });
                                    if (saved.ok) close();
                                    submitBtn.disabled = false;
                                    return;
                                }
                                const res = await app.api(`/databases/${db.id}/records`, {
                                    method: 'POST',
                                    data: {
                                        title,
                                        templateId: tplSelect.value,
                                        fields: changes,
                                    },
                                });
                                close();
                                app.notice(`Added "${res.record.title}".`, 'info');
                                app.emit('pages-changed', { id: res.record.id });
                                refreshCollectionsList();
                                if (openAfterCb.checked) {
                                    app.go('edit', res.record.id);
                                } else {
                                    loadDatabaseView(db.id);
                                }
                            } catch (err) {
                                submitBtn.disabled = false;
                                errorBox.textContent = extractErrorMessage(err, 'Could not create record.');
                            }
                        },
                    },
                    [
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Title' }),
                            titleInput,
                        ]),
                        !record && el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Template' }),
                            tplSelect,
                        ]),
                        properties,
                        !record && el('label', { className: 'wm-db-check-row' }, [
                            openAfterCb,
                            el('span', { text: 'Open record page in editor immediately' }),
                        ]),
                        errorBox,
                        el('div', { className: 'wm-db-modal-actions' }, [
                            el('button', { type: 'button', className: 'wm-db-btn', text: 'Cancel', onClick: close }),
                            submitBtn,
                        ]),
                    ],
                );
            },
        });
    }

    /* ---------------------------------------------------------------------- *
     * Schema / Fields Manager Dialog (#41, #54, #55)
     * ---------------------------------------------------------------------- */

    function openSchemaDialog(triggerEl = null) {
        const db = state.database;
        if (!db || !db.canEdit) {
            return;
        }

        let workingFields = structuredClone(db.fields || []);

        openDialog({
            title: `Fields — ${db.title}`,
            triggerEl,
            body: (close) => {
                const container = el('div', { className: 'wm-db-schema-dialog' });
                const listEl = el('div', { className: 'wm-db-schema-list' });
                const errorBox = el('div', { className: 'wm-db-form-error', role: 'alert' });

                const renderList = () => {
                    listEl.innerHTML = '';
                    workingFields.forEach((f, idx) => {
                        const row = el('div', { className: 'wm-db-schema-row' }, [
                            el('div', { className: 'wm-db-schema-info' }, [
                                el('strong', { text: f.name }),
                                el('span', { className: 'wm-db-pill', text: f.type }),
                                f.options && f.options.length > 0
                                    ? el('span', { className: 'wm-db-muted', text: f.options.join(', ') })
                                    : null,
                                f.type === 'relation' && f.targetDb
                                    ? el('span', {
                                          className: 'wm-db-muted',
                                          text: `→ DB #${f.targetDb}${f.reciprocalFieldId ? ' (reciprocal)' : ''}`,
                                      })
                                    : null,
                            ]),
                            el('button', {
                                type: 'button',
                                className: 'wm-db-btn wm-db-btn--danger wm-db-btn--sm',
                                text: 'Remove',
                                onClick: () => {
                                    workingFields = workingFields.filter((_, i) => i !== idx);
                                    renderList();
                                },
                            }),
                        ]);
                        listEl.appendChild(row);
                    });
                };
                renderList();

                const nameInput = el('input', {
                    type: 'text',
                    className: 'wm-db-input',
                    placeholder: 'New field name (e.g. Effort, Project)',
                });
                const typeSelect = el(
                    'select',
                    { className: 'wm-db-select' },
                    FIELD_TYPES.map((t) => el('option', { value: t, text: t })),
                );
                const optionsInput = el('input', {
                    type: 'text',
                    className: 'wm-db-input',
                    placeholder: 'Comma-separated options (for status or tags)',
                });
                const targetDbSelect = el('select', { className: 'wm-db-select' }, [
                    el('option', { value: '', text: 'Select target database…' }),
                    ...state.databases.map((other) =>
                        el('option', { value: String(other.id), text: other.title }),
                    ),
                ]);
                const reciprocalInput = el('input', {
                    type: 'text',
                    className: 'wm-db-input',
                    placeholder: 'Optional reciprocal field name on target DB',
                });

                const optionsGroup = el('label', { className: 'wm-db-field-group' }, [
                    el('span', { className: 'wm-db-label', text: 'Options' }),
                    optionsInput,
                ]);
                const relationGroup = el('div', { className: 'wm-db-rel-config' }, [
                    el('label', { className: 'wm-db-field-group' }, [
                        el('span', { className: 'wm-db-label', text: 'Target database' }),
                        targetDbSelect,
                    ]),
                    el('label', { className: 'wm-db-field-group' }, [
                        el('span', { className: 'wm-db-label', text: 'Reciprocal field (optional)' }),
                        reciprocalInput,
                    ]),
                ]);

                const syncTypeVisibility = () => {
                    const t = typeSelect.value;
                    optionsGroup.hidden = t !== 'status' && t !== 'tags';
                    relationGroup.hidden = t !== 'relation';
                };
                typeSelect.addEventListener('change', syncTypeVisibility);
                syncTypeVisibility();

                const addBtn = el('button', {
                    type: 'button',
                    className: 'wm-db-btn',
                    text: '+ Add field',
                    onClick: () => {
                        errorBox.textContent = '';
                        const name = nameInput.value.trim();
                        if (!name) {
                            errorBox.textContent = 'Enter a field name.';
                            return;
                        }
                        const id = name
                            .toLowerCase()
                            .replace(/[^a-z0-9_-]+/g, '_')
                            .replace(/^_+|_+$/g, '');
                        if (!id || workingFields.some((f) => f.id === id)) {
                            errorBox.textContent = 'Choose a unique field name.';
                            return;
                        }
                        const type = typeSelect.value;
                        const def = { id, name, type, options: [] };
                        if (type === 'status' || type === 'tags') {
                            def.options = optionsInput.value
                                .split(',')
                                .map((s) => s.trim())
                                .filter(Boolean);
                        }
                        if (type === 'relation') {
                            const tid = Number.parseInt(targetDbSelect.value, 10);
                            if (!tid) {
                                errorBox.textContent = 'Select a target database for this relation.';
                                return;
                            }
                            def.targetDb = tid;
                            if (reciprocalInput.value.trim()) {
                                def.reciprocalName = reciprocalInput.value.trim();
                            }
                        }
                        workingFields.push(def);
                        nameInput.value = '';
                        optionsInput.value = '';
                        reciprocalInput.value = '';
                        renderList();
                    },
                });

                const saveBtn = el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--primary',
                    text: 'Save schema',
                    onClick: async () => {
                        saveBtn.disabled = true;
                        errorBox.textContent = '';
                        try {
                            await app.api(`/databases/${db.id}`, {
                                method: 'PATCH',
                                data: { fields: workingFields, schemaVersion: db.schemaVersion },
                            });
                            close();
                            app.notice('Schema saved.', 'info');
                            await loadDatabaseView(db.id);
                        } catch (err) {
                            saveBtn.disabled = false;
                            errorBox.textContent = extractErrorMessage(err, 'Could not save schema.');
                        }
                    },
                });

                container.append(
                    listEl,
                    el('div', { className: 'wm-db-schema-add' }, [
                        el('h3', { text: 'Add field' }),
                        el('div', { className: 'wm-db-schema-add-grid' }, [nameInput, typeSelect]),
                        optionsGroup,
                        relationGroup,
                        addBtn,
                    ]),
                    errorBox,
                    el('div', { className: 'wm-db-modal-actions' }, [
                        el('button', { type: 'button', className: 'wm-db-btn', text: 'Cancel', onClick: close }),
                        saveBtn,
                    ]),
                );
                return container;
            },
        });
    }

    /* ---------------------------------------------------------------------- *
     * Templates Manager Dialog (#56)
     * ---------------------------------------------------------------------- */

    function openTemplatesDialog(triggerEl = null) {
        const db = state.database;
        if (!db || !db.canEdit) {
            return;
        }

        openDialog({
            title: `Entry templates — ${db.title}`,
            triggerEl,
            body: (close) => {
                const container = el('div', { className: 'wm-db-form' });
                const listEl = el('div', { className: 'wm-db-schema-list' });
                const errorBox = el('div', { className: 'wm-db-form-error', role: 'alert' });

                const renderTemplates = () => {
                    listEl.innerHTML = '';
                    const templates = state.database?.templates || [];
                    if (templates.length === 0) {
                        listEl.appendChild(el('p', { className: 'wm-db-muted', text: 'No templates saved for this database yet.' }));
                        return;
                    }
                    for (const tpl of templates) {
                        listEl.appendChild(
                            el('div', { className: 'wm-db-schema-row' }, [
                                el('div', { className: 'wm-db-schema-info' }, [
                                    el('strong', { text: tpl.name }),
                                    tpl.description ? el('span', { className: 'wm-db-muted', text: tpl.description }) : null,
                                ]),
                                el('button', {
                                    type: 'button',
                                    className: 'wm-db-btn wm-db-btn--danger wm-db-btn--sm',
                                    text: 'Delete',
                                    onClick: async () => {
                                        try {
                                            const res = await app.api(`/databases/${db.id}/templates/${tpl.id}`, {
                                                method: 'DELETE',
                                            });
                                            state.database.templates = res.templates || [];
                                            renderTemplates();
                                            app.notice('Template deleted.', 'info');
                                        } catch (err) {
                                            errorBox.textContent = extractErrorMessage(err, 'Could not delete template.');
                                        }
                                    },
                                }),
                            ]),
                        );
                    }
                };
                renderTemplates();

                const nameInput = el('input', { type: 'text', className: 'wm-db-input', placeholder: 'e.g. Bug Report, Launch Brief' });
                const descInput = el('input', { type: 'text', className: 'wm-db-input', placeholder: 'Short description' });
                const statusField = (db.fields || []).find((f) => f.type === 'status');
                const defaultStatusSelect = statusField
                    ? el('select', { className: 'wm-db-select' }, [
                          el('option', { value: '', text: 'Default status (none)' }),
                          ...(statusField.options || []).map((o) => el('option', { value: o, text: o })),
                      ])
                    : null;
                const bodyTextarea = el('textarea', {
                    className: 'wm-db-textarea',
                    rows: 4,
                    placeholder: '<!-- wp:heading -->\n<h2>Overview</h2>\n<!-- /wp:heading -->\n<!-- wp:list -->\n<ul><li>Step 1</li></ul>\n<!-- /wp:list -->',
                });

                const addTplBtn = el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--primary',
                    text: 'Save template',
                    onClick: async () => {
                        errorBox.textContent = '';
                        const name = nameInput.value.trim();
                        if (!name) {
                            errorBox.textContent = 'Enter a template name.';
                            return;
                        }
                        const fields = {};
                        if (statusField && defaultStatusSelect && defaultStatusSelect.value) {
                            fields[statusField.id] = defaultStatusSelect.value;
                        }
                        addTplBtn.disabled = true;
                        try {
                            const res = await app.api(`/databases/${db.id}/templates`, {
                                method: 'POST',
                                data: {
                                    name,
                                    description: descInput.value.trim(),
                                    fields,
                                    content: bodyTextarea.value,
                                },
                            });
                            state.database.templates = res.templates || [];
                            nameInput.value = '';
                            descInput.value = '';
                            bodyTextarea.value = '';
                            addTplBtn.disabled = false;
                            renderTemplates();
                            app.notice(`Saved template "${res.template.name}".`, 'info');
                        } catch (err) {
                            addTplBtn.disabled = false;
                            errorBox.textContent = extractErrorMessage(err, 'Could not save template.');
                        }
                    },
                });

                container.append(
                    listEl,
                    el('div', { className: 'wm-db-schema-add' }, [
                        el('h3', { text: 'New template' }),
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Template name' }),
                            nameInput,
                        ]),
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Description' }),
                            descInput,
                        ]),
                        defaultStatusSelect
                            ? el('label', { className: 'wm-db-field-group' }, [
                                  el('span', { className: 'wm-db-label', text: `Default ${statusField.name}` }),
                                  defaultStatusSelect,
                              ])
                            : null,
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Page body blocks (HTML / WordPress blocks)' }),
                            bodyTextarea,
                        ]),
                        errorBox,
                        el('div', { className: 'wm-db-modal-actions' }, [
                            el('button', { type: 'button', className: 'wm-db-btn', text: 'Done', onClick: close }),
                            addTplBtn,
                        ]),
                    ]),
                );
                return container;
            },
        });
    }

    /* ---------------------------------------------------------------------- *
     * Create / Configure View Dialog (#49)
     * ---------------------------------------------------------------------- */

    function openCreateViewDialog(triggerEl = null) {
        const db = state.database;
        if (!db) {
            return;
        }
        const types = (db.fields || []).map((f) => f.type);

        openDialog({
            title: 'Create saved view',
            triggerEl,
            body: (close) => {
                const nameInput = el('input', {
                    type: 'text',
                    className: 'wm-db-input',
                    placeholder: 'e.g. Sprint Board, Backlog Table, Personal Queue',
                    required: true,
                });
                const layoutSelect = el('select', { className: 'wm-db-select' }, [
                    el('option', { value: 'table', text: 'Table' }),
                    native ? el('option', { value: 'grid', text: 'Gallery' }) : null,
                    el('option', { value: 'list', text: 'Compact list' }),
                    el('option', {
                        value: 'board',
                        text: types.includes('status') ? 'Status board (Kanban)' : 'Status board (requires a status field — falls back to Table)',
                    }),
                    el('option', {
                        value: 'calendar',
                        text: types.includes('date') ? 'Calendar' : 'Calendar (requires a date field — falls back to Table)',
                    }),
                ]);
                const visSelect = el('select', { className: 'wm-db-select' }, [
                    db.canEdit ? el('option', { value: 'shared', text: 'Shared with database readers' }) : null,
                    el('option', { value: 'private', text: 'Private (only visible to me)' }),
                ]);
                const errorBox = el('div', { className: 'wm-db-form-error', role: 'alert' });
                const submitBtn = el('button', {
                    type: 'submit',
                    className: 'wm-db-btn wm-db-btn--primary',
                    text: 'Create view',
                });

                return el(
                    'form',
                    {
                        className: 'wm-db-form',
                        onSubmit: async (ev) => {
                            ev.preventDefault();
                            const name = nameInput.value.trim();
                            if (!name) {
                                errorBox.textContent = 'Enter a view name.';
                                return;
                            }
                            submitBtn.disabled = true;
                            try {
                                const effective = chooseLayout({ layout: layoutSelect.value, types });
                                const res = await app.api(`/databases/${db.id}/views`, {
                                    method: 'POST',
                                    data: {
                                        name,
                                        layout: effective,
                                        visibility: visSelect.value,
                                    },
                                });
                                close();
                                app.notice(`Created view "${res.view.name}".`, 'info');
                                await refreshCollectionsList();
                                switchActiveView(res.view.id);
                            } catch (err) {
                                submitBtn.disabled = false;
                                errorBox.textContent = extractErrorMessage(err, 'Could not create view.');
                            }
                        },
                    },
                    [
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'View name' }),
                            nameInput,
                        ]),
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Layout' }),
                            layoutSelect,
                        ]),
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Visibility' }),
                            visSelect,
                        ]),
                        errorBox,
                        el('div', { className: 'wm-db-modal-actions' }, [
                            el('button', { type: 'button', className: 'wm-db-btn', text: 'Cancel', onClick: close }),
                            submitBtn,
                        ]),
                    ],
                );
            },
        });
    }

    async function persistActiveViewPatch(patch) {
        const db = state.database;
        const view = state.activeView;
        if (!db || !view) {
            return;
        }
        try {
            const res = await app.api(`/databases/${db.id}/views/${view.id}`, {
                method: 'PATCH',
                data: patch,
            });
            state.activeView = res.view;
            state.database.views = res.views || state.database.views;
            await loadDatabaseView(db.id, { viewId: view.id, page: 1 });
        } catch (err) {
            app.notice(extractErrorMessage(err, 'Could not save view configuration.'), 'error');
        }
    }

    function canModifyActiveView() {
        const db = state.database;
        const view = state.activeView;
        if (!db || !view) {
            return false;
        }
        if (view.visibility === 'private') {
            return Number(view.ownerId) === Number(app.config?.userId);
        }
        return Boolean(db.canEdit);
    }

    /* ---------------------------------------------------------------------- *
     * Render Active Full-Page Database Workspace
     * ---------------------------------------------------------------------- */

    function viewProps() {
        const db = state.database;
        const saved = state.activeView;
        const layout = chooseLayout({ layout: saved.layout, types: db.fields.map((f) => f.type) });
        const schema = new Map(db.fields.map((field) => [field.id, field]));
        return {
            db, saved, layout, records: state.records, people: state.people, pagination: state.pagination,
            search: state.search,
            scope: [app.config.siteId, db.id, db.schemaVersion, saved.id, layout].join('-'),
            callbacks: {
                query(next) {
                    if (state.currentDbId !== db.id || state.activeView?.id !== saved.id) return;
                    const order = state.sortOverride || saved.sort || [];
                    const sameSort = JSON.stringify(order.slice(0, 1)) === JSON.stringify(next.sort);
                    if (sameSort && next.search === state.search && next.page === state.pagination.page &&
                        next.perPage === state.pagination.perPage &&
                        JSON.stringify(next.filters) === JSON.stringify(state.nativeFilters)) return;
                    state.search = next.search;
                    state.nativeFilters = next.filters;
                    if (!sameSort) state.sortOverride = next.sort;
                    state.lanePages = {};
                    loadDatabaseView(db.id, { page: next.page, perPage: next.perPage, refresh: true });
                },
                open: (record) => app.go('read', record.id),
                edit: (record) => openNewRecordDialog({ record, triggerEl: document.activeElement }),
                async copy(records) {
                    const base = (app.config.workspaceUrl || location.href).split('#')[0];
                    try {
                        await navigator.clipboard.writeText(records.map((r) => `${base}#/read/${r.id}`).join('\n'));
                        app.notice('Record links copied.', 'info');
                    } catch {
                        app.notice('Clipboard access is unavailable.', 'error');
                    }
                },
                cell: (record, field, inline) => createFieldCell({
                    dbId: db.id, record, field, people: state.people, canEdit: inline && record.canEdit,
                    onCommit: (id, value, onError) => saveRecordPatch(db.id, record.id,
                        { fields: { [id]: value }, revision: record.revision }, onError),
                }),
                layout: (fields) => layout === 'board'
                    ? renderBoardView(db, saved, fields, schema)
                    : renderCalendarView(db, saved, schema),
            },
        };
    }

    function renderDatabaseWorkspace() {
        mountedView?.destroy();
        mountedView = null;
        const host = contentHost();
        const db = state.database;
        const view = state.activeView;
        if (!host || !db || !view) {
            return;
        }

        renderBreadcrumbs([
            { label: 'Home', onClick: () => app.go('home', 0) },
            { label: 'Databases', onClick: () => app.go('databases', 0) },
            { label: db.title },
        ]);

        const types = (db.fields || []).map((f) => f.type);
        const effectiveLayout = chooseLayout({ layout: view.layout, types });
        const schemaMap = new Map((db.fields || []).map((f) => [f.id, f]));
        const visibleFieldIds = Array.isArray(view.visibleFields) && view.visibleFields.length > 0
            ? view.visibleFields.filter((id) => schemaMap.has(id))
            : (db.fields || []).map((f) => f.id);
        const visibleFields = visibleFieldIds.map((id) => schemaMap.get(id)).filter(Boolean);

        host.innerHTML = '';
        const root = el('section', { className: 'wm-db-workspace' });

        // 1. Header
        const titleEl = db.canEdit
            ? el('input', {
                  type: 'text',
                  className: 'wm-db-title-input',
                  value: db.title,
                  'aria-label': 'Database title',
                  onKeydown: (ev) => {
                      if (ev.key === 'Enter') {
                          ev.preventDefault();
                          titleEl.blur();
                      }
                  },
                  onBlur: async () => {
                      const next = titleEl.value.trim();
                      if (!next || next === db.title) {
                          titleEl.value = db.title;
                          return;
                      }
                      try {
                          const res = await app.api(`/databases/${db.id}`, {
                              method: 'PATCH',
                              data: { title: next },
                          });
                          state.database.title = res.database.title;
                          refreshCollectionsList();
                          emitDatabaseState();
                          renderBreadcrumbs([
                              { label: 'Home', onClick: () => app.go('home', 0) },
                              { label: 'Databases', onClick: () => app.go('databases', 0) },
                              { label: res.database.title },
                          ]);
                      } catch (err) {
                          titleEl.value = db.title;
                          app.notice(extractErrorMessage(err, 'Could not rename database.'), 'error');
                      }
                  },
              })
            : el('h1', { className: 'wm-db-title', text: db.title });

        const headerActions = el('div', { className: 'wm-db-header-actions' }, [
            el(
                'button',
                {
                    type: 'button',
                    className: 'wm-db-btn',
                    title: 'Copy stable link to this database',
                    onClick: async () => {
                        const base = app.config?.workspaceUrl || `${window.location.origin}${window.location.pathname}?page=wp-mem`;
                        const url = `${base.replace(/#.*$/, '')}#/database/${db.id}`;
                        try {
                            if (navigator.clipboard?.writeText) {
                                await navigator.clipboard.writeText(url);
                            }
                            app.notice('Database link copied.', 'info');
                        } catch {
                            app.notice(`Link: ${url}`, 'info');
                        }
                    },
                },
                [svgIcon('link'), el('span', { text: 'Copy link' })],
            ),
            db.canEdit
                ? el(
                      'button',
                      {
                          type: 'button',
                          className: 'wm-db-btn',
                          onClick: (ev) => openSchemaDialog(ev.currentTarget),
                      },
                      [svgIcon('sliders'), el('span', { text: 'Fields' })],
                  )
                : null,
            db.canEdit
                ? el(
                      'button',
                      {
                          type: 'button',
                          className: 'wm-db-btn',
                          onClick: (ev) => openTemplatesDialog(ev.currentTarget),
                      },
                      [svgIcon('template'), el('span', { text: 'Templates' })],
                  )
                : null,
            db.canCreateRecord
                ? el(
                      'button',
                      {
                          type: 'button',
                          className: 'wm-db-btn wm-db-btn--primary',
                          onClick: (ev) => openNewRecordDialog({ triggerEl: ev.currentTarget }),
                      },
                      [svgIcon('plus'), el('span', { text: 'New record' })],
                  )
                : null,
        ]);

        root.appendChild(
            el('header', { className: 'wm-db-header' }, [
                el('div', { className: 'wm-db-header-main' }, [
                    titleEl,
                    db.description ? el('p', { className: 'wm-db-subtitle', text: db.description }) : null,
                ]),
                headerActions,
            ]),
        );

        // 2. Named Views Tab Bar (#49)
        const tabsBar = el('div', { className: 'wm-db-tabs', role: 'tablist', 'aria-label': 'Database views' });
        for (const v of db.views || []) {
            const active = v.id === view.id;
            const vLayout = chooseLayout({ layout: v.layout, types });
            tabsBar.appendChild(
                el(
                    'button',
                    {
                        type: 'button',
                        role: 'tab',
                        'aria-selected': active ? 'true' : 'false',
                        className: `wm-db-tab${active ? ' is-active' : ''}`,
                        onClick: () => {
                            if (!active) {
                                switchActiveView(v.id);
                            }
                        },
                    },
                    [
                        svgIcon(vLayout),
                        el('span', { text: v.name }),
                        v.visibility === 'private' ? svgIcon('lock') : null,
                    ],
                ),
            );
        }
        tabsBar.appendChild(
            el(
                'button',
                {
                    type: 'button',
                    className: 'wm-db-tab wm-db-tab--add',
                    onClick: (ev) => openCreateViewDialog(ev.currentTarget),
                },
                [svgIcon('plus'), el('span', { text: 'Add view' })],
            ),
        );

        // Active view layout switcher on the right of the tab bar
        if (canModifyActiveView()) {
            const layoutSwitcher = el('div', { className: 'wm-db-layout-switch' });
            const select = el('select', {
                className: 'wm-db-default-layout',
                'aria-label': 'Saved layout for ' + view.name,
                title: 'Change the saved layout for this view',
                onChange: () => persistActiveViewPatch({ layout: select.value }),
            });
            for (const opt of [
                { id: 'table', label: 'Table' },
                { id: 'list', label: 'List' },
                ...(native ? [{ id: 'grid', label: 'Gallery' }] : []),
                { id: 'board', label: 'Board', needs: 'status' },
                { id: 'calendar', label: 'Calendar', needs: 'date' },
            ]) {
                select.appendChild(el('option', {
                    value: opt.id, text: opt.label, selected: effectiveLayout === opt.id,
                    disabled: Boolean(opt.needs && !types.includes(opt.needs)),
                }));
            }
            layoutSwitcher.appendChild(el('label', { className: 'wm-db-default-label' }, [
                el('span', { text: 'Saved layout' }), select,
            ]));
            if ((db.views || []).length > 1) {
                layoutSwitcher.appendChild(
                    el('button', {
                        type: 'button',
                        className: 'wm-db-btn wm-db-btn--sm wm-db-btn--ghost',
                        text: 'Delete view',
                        onClick: async () => {
                            try {
                                const res = await app.api(`/databases/${db.id}/views/${view.id}`, { method: 'DELETE' });
                                state.database.views = res.views || [];
                                app.notice('View removed.', 'info');
                                refreshCollectionsList();
                                switchActiveView(res.views[0]?.id || '');
                            } catch (err) {
                                app.notice(extractErrorMessage(err, 'Could not delete view.'), 'error');
                            }
                        },
                    }),
                );
            }
            tabsBar.appendChild(layoutSwitcher);
        }

        root.appendChild(tabsBar);

        // 3. Toolbar: Search (#53), Quick Filter Presets (#51), Filters (#50), Sort/Group (#49), Visible Fields (#52)
        const toolbar = el('div', { className: 'wm-db-toolbar' });

        // Scoped search input (#53)
        let searchDebounce = null;
        const searchInput = el('input', {
            type: 'search',
            className: 'wm-db-search-input',
            value: state.search,
            placeholder: `Search in ${db.title}…`,
            'aria-label': `Search records in ${db.title}`,
            onInput: () => {
                state.search = searchInput.value;
                clearTimeout(searchDebounce);
                searchDebounce = setTimeout(() => {
                    state.pagination.page = 1;
                    loadDatabaseView(db.id, { page: 1 });
                }, 220);
            },
        });
        const searchBox = el('div', { className: 'wm-db-search-box' }, [
            svgIcon('search'),
            searchInput,
            state.search.trim()
                ? el('button', {
                      type: 'button',
                      className: 'wm-db-search-clear',
                      'aria-label': 'Clear search',
                      text: '×',
                      onClick: () => {
                          state.search = '';
                          state.pagination.page = 1;
                          loadDatabaseView(db.id, { page: 1 });
                      },
                  })
                : null,
        ]);

        const controls = el('div', { className: 'wm-db-toolbar-controls' }, [
            el('button', {
                type: 'button',
                className: `wm-db-chip${state.showFiltersPanel || state.adHocFilters.length > 0 || (view.filters || []).length > 0 ? ' is-active' : ''}`,
                text: `Filter${(view.filters || []).length + state.adHocFilters.length > 0 ? ` (${(view.filters || []).length + state.adHocFilters.length})` : ''}`,
                onClick: () => {
                    state.showFiltersPanel = !state.showFiltersPanel;
                    state.showSortPanel = false;
                    state.showFieldsPanel = false;
                    renderDatabaseWorkspace();
                },
            }),
            el('button', {
                type: 'button',
                className: `wm-db-chip${state.showSortPanel || (state.sortOverride || view.sort || []).length > 0 ? ' is-active' : ''}`,
                text: 'Sort & Group',
                onClick: () => {
                    state.showSortPanel = !state.showSortPanel;
                    state.showFiltersPanel = false;
                    state.showFieldsPanel = false;
                    renderDatabaseWorkspace();
                },
            }),
            el('button', {
                type: 'button',
                className: `wm-db-chip${state.showFieldsPanel ? ' is-active' : ''}`,
                text: `Fields (${visibleFields.length}/${(db.fields || []).length})`,
                onClick: () => {
                    state.showFieldsPanel = !state.showFieldsPanel;
                    state.showFiltersPanel = false;
                    state.showSortPanel = false;
                    renderDatabaseWorkspace();
                },
            }),
        ]);

        if (native) {
            // Keep the advanced builder for relative, empty and relation rules.
            controls.firstChild.textContent = 'Advanced filters' + (state.adHocFilters.length ? ` (${state.adHocFilters.length})` : '');
            while (controls.children.length > 1) controls.lastChild.remove();
            toolbar.appendChild(controls);
        } else {
            toolbar.append(searchBox, controls);
        }
        root.appendChild(toolbar);

        // Quick Filter Presets Row (#51)
        const presets = db.presets || [];
        if (presets.length > 0 || db.canEdit) {
            const presetBar = el('div', { className: 'wm-db-presets', role: 'group', 'aria-label': 'Quick filter presets' });
            for (const preset of presets) {
                const active = state.activePresetId === preset.id;
                presetBar.appendChild(
                    el('button', {
                        type: 'button',
                        className: `wm-db-preset-pill${active ? ' is-active' : ''}`,
                        'aria-pressed': active ? 'true' : 'false',
                        text: preset.name,
                        onClick: () => {
                            state.activePresetId = active ? '' : preset.id;
                            state.pagination.page = 1;
                            loadDatabaseView(db.id, { page: 1 });
                        },
                    }),
                );
            }
            if (state.activePresetId) {
                presetBar.appendChild(
                    el('button', {
                        type: 'button',
                        className: 'wm-db-preset-clear',
                        text: 'Clear preset',
                        onClick: () => {
                            state.activePresetId = '';
                            state.pagination.page = 1;
                            loadDatabaseView(db.id, { page: 1 });
                        },
                    }),
                );
            }
            if (native) toolbar.prepend(presetBar);
            else root.appendChild(presetBar);
        }

        // Expandable Filter Builder Panel (#50, #51)
        if (state.showFiltersPanel) {
            root.appendChild(renderFilterPanel(db, view));
        }

        // Expandable Sort & Group Panel (#49)
        if (state.showSortPanel) {
            root.appendChild(renderSortGroupPanel(db, view));
        }

        // Expandable Visible Fields Panel (#52)
        if (state.showFieldsPanel) {
            root.appendChild(renderVisibleFieldsPanel(db, view, visibleFieldIds));
        }

        // 4. Main Data View Surface (Table / List / Board / Calendar)
        const surface = el('div', { className: `wm-db-surface wm-db-surface--${effectiveLayout}` });
        if (native) {
            surface.classList.add('wm-db-dataviews');
            root.appendChild(surface);
            host.appendChild(root);
            mountedView = native.mountView(surface, viewProps());
            return;
        }
        if (effectiveLayout === 'board') {
            surface.appendChild(renderBoardView(db, view, visibleFields, schemaMap));
        } else if (effectiveLayout === 'calendar') {
            surface.appendChild(renderCalendarView(db, view, schemaMap));
        } else if (effectiveLayout === 'list') {
            surface.appendChild(renderCompactListView(db, view, visibleFields, schemaMap));
        } else {
            surface.appendChild(renderTableView(db, view, visibleFields, schemaMap));
        }
        root.appendChild(surface);

        // 5. Pagination Footer (#58)
        if (!['board', 'calendar'].includes(effectiveLayout)) root.appendChild(renderPaginationBar(db));

        host.appendChild(root);
    }

    function renderFilterPanel(db, view) {
        const schema = db.fields || [];
        const schemaMap = new Map(schema.map((f) => [f.id, f]));
        const currentRules = [...(view.filters || []), ...state.adHocFilters];
        const panel = el('div', { className: 'wm-db-panel' });

        if (currentRules.length > 0) {
            const list = el('div', { className: 'wm-db-rule-list' });
            currentRules.forEach((rule, idx) => {
                const f = schemaMap.get(rule.field);
                const isSavedRule = idx < (view.filters || []).length;
                list.appendChild(
                    el('div', { className: 'wm-db-rule-pill' }, [
                        el('span', {
                            text: `${f ? f.name : rule.field} ${OPERATOR_LABELS[rule.op] || rule.op}${rule.value ? ` "${rule.value}"` : ''}`,
                        }),
                        el('button', {
                            type: 'button',
                            className: 'wm-db-badge-x',
                            'aria-label': 'Remove filter',
                            text: '×',
                            onClick: () => {
                                if (isSavedRule && canModifyActiveView()) {
                                    const nextSaved = (view.filters || []).filter((_, i) => i !== idx);
                                    persistActiveViewPatch({ filters: nextSaved });
                                } else {
                                    const adHocIdx = idx - (view.filters || []).length;
                                    state.adHocFilters = state.adHocFilters.filter((_, i) => i !== adHocIdx);
                                    state.pagination.page = 1;
                                    loadDatabaseView(db.id, { page: 1 });
                                }
                            },
                        }),
                    ]),
                );
            });
            panel.appendChild(list);
        }

        if (schema.length > 0) {
            const fieldSelect = el(
                'select',
                { className: 'wm-db-select', 'aria-label': 'Filter field' },
                schema.map((f) => el('option', { value: f.id, text: `${f.name} (${f.type})` })),
            );
            const opSelect = el('select', { className: 'wm-db-select', 'aria-label': 'Filter operator' });
            const valHost = el('span', { className: 'wm-db-filter-val' });
            let getVal = () => '';

            const rebuildOpsAndVal = () => {
                const field = schemaMap.get(fieldSelect.value) || schema[0];
                const ops = getOperatorsForType(field.type);
                opSelect.innerHTML = '';
                for (const op of ops) {
                    opSelect.appendChild(el('option', { value: op, text: OPERATOR_LABELS[op] || op }));
                }
                rebuildValInput();
            };

            const rebuildValInput = () => {
                const field = schemaMap.get(fieldSelect.value) || schema[0];
                const op = opSelect.value;
                valHost.innerHTML = '';
                if (['is_empty', 'is_not_empty', 'is_me', 'is_not_me'].includes(op)) {
                    getVal = () => '';
                    return;
                }
                if (field.type === 'status' || field.type === 'tags') {
                    const sel = el(
                        'select',
                        { className: 'wm-db-select' },
                        (field.options || []).map((o) => el('option', { value: o, text: o })),
                    );
                    valHost.appendChild(sel);
                    getVal = () => sel.value;
                } else if (field.type === 'person') {
                    const sel = el(
                        'select',
                        { className: 'wm-db-select' },
                        (state.people || []).map((p) => el('option', { value: String(p.id), text: p.name })),
                    );
                    valHost.appendChild(sel);
                    getVal = () => sel.value;
                } else if (field.type === 'date') {
                    const inp = el('input', { type: 'date', className: 'wm-db-input' });
                    valHost.appendChild(inp);
                    getVal = () => inp.value;
                } else {
                    const inp = el('input', {
                        type: field.type === 'number' ? 'number' : 'text',
                        className: 'wm-db-input',
                        placeholder: 'Value…',
                    });
                    valHost.appendChild(inp);
                    getVal = () => inp.value;
                }
            };

            fieldSelect.addEventListener('change', rebuildOpsAndVal);
            opSelect.addEventListener('change', rebuildValInput);
            rebuildOpsAndVal();

            const applyRule = (saveToView) => {
                const rule = { field: fieldSelect.value, op: opSelect.value, value: getVal() };
                if (saveToView && canModifyActiveView()) {
                    persistActiveViewPatch({ filters: [...(view.filters || []), rule] });
                } else {
                    state.adHocFilters = [...state.adHocFilters, rule];
                    state.pagination.page = 1;
                    loadDatabaseView(db.id, { page: 1 });
                }
            };

            panel.appendChild(
                el('div', { className: 'wm-db-panel-row' }, [
                    fieldSelect,
                    opSelect,
                    valHost,
                    el('button', {
                        type: 'button',
                        className: 'wm-db-btn wm-db-btn--sm',
                        text: 'Apply filter',
                        onClick: () => applyRule(false),
                    }),
                    canModifyActiveView()
                        ? el('button', {
                              type: 'button',
                              className: 'wm-db-btn wm-db-btn--sm wm-db-btn--primary',
                              text: 'Save to view',
                              onClick: () => applyRule(true),
                          })
                        : null,
                    db.canEdit && currentRules.length > 0
                        ? el('button', {
                              type: 'button',
                              className: 'wm-db-btn wm-db-btn--sm',
                              text: 'Save as preset',
                              onClick: (ev) => openSavePresetDialog(currentRules, ev.currentTarget),
                          })
                        : null,
                ]),
            );
        }

        return panel;
    }

    function openSavePresetDialog(rules, triggerEl) {
        const db = state.database;
        openDialog({
            title: 'Save quick filter preset',
            triggerEl,
            body: (close) => {
                const nameInput = el('input', {
                    type: 'text',
                    className: 'wm-db-input',
                    placeholder: 'e.g. My Open Tasks, High Priority',
                    required: true,
                });
                const errorBox = el('div', { className: 'wm-db-form-error', role: 'alert' });
                return el(
                    'form',
                    {
                        className: 'wm-db-form',
                        onSubmit: async (ev) => {
                            ev.preventDefault();
                            const name = nameInput.value.trim();
                            if (!name) {
                                errorBox.textContent = 'Enter a preset name.';
                                return;
                            }
                            try {
                                const res = await app.api(`/databases/${db.id}/presets`, {
                                    method: 'POST',
                                    data: { name, filters: rules },
                                });
                                state.database.presets = res.presets || [];
                                close();
                                app.notice(`Saved preset "${res.preset.name}".`, 'info');
                                renderDatabaseWorkspace();
                            } catch (err) {
                                errorBox.textContent = extractErrorMessage(err, 'Could not save preset.');
                            }
                        },
                    },
                    [
                        el('label', { className: 'wm-db-field-group' }, [
                            el('span', { className: 'wm-db-label', text: 'Preset name' }),
                            nameInput,
                        ]),
                        errorBox,
                        el('div', { className: 'wm-db-modal-actions' }, [
                            el('button', { type: 'button', className: 'wm-db-btn', text: 'Cancel', onClick: close }),
                            el('button', { type: 'submit', className: 'wm-db-btn wm-db-btn--primary', text: 'Save preset' }),
                        ]),
                    ],
                );
            },
        });
    }

    function renderSortGroupPanel(db, view) {
        const currentSort = (state.sortOverride || view.sort || [])[0] || { field: '', direction: 'asc' };
        const currentGroup = state.groupByOverride !== null ? state.groupByOverride : view.groupBy || '';

        const sortField = el('select', { className: 'wm-db-select', 'aria-label': 'Sort by field' }, [
            el('option', { value: '', text: 'Default (ID)' }),
            el('option', { value: 'title', text: 'Title', selected: currentSort.field === 'title' }),
            el('option', { value: 'createdAt', text: 'Created date', selected: currentSort.field === 'createdAt' }),
            el('option', { value: 'modifiedAt', text: 'Modified date', selected: currentSort.field === 'modifiedAt' }),
            ...(db.fields || []).map((f) =>
                el('option', { value: f.id, text: f.name, selected: currentSort.field === f.id }),
            ),
        ]);
        const sortDir = el('select', { className: 'wm-db-select', 'aria-label': 'Sort direction' }, [
            el('option', { value: 'asc', text: 'Ascending', selected: currentSort.direction !== 'desc' }),
            el('option', { value: 'desc', text: 'Descending', selected: currentSort.direction === 'desc' }),
        ]);

        const groupField = el('select', { className: 'wm-db-select', 'aria-label': 'Group by field' }, [
            el('option', { value: '', text: 'No grouping' }),
            ...(db.fields || [])
                .filter((f) => ['status', 'person', 'date', 'text'].includes(f.type))
                .map((f) => el('option', { value: f.id, text: f.name, selected: currentGroup === f.id })),
        ]);

        const applySortGroup = (persist) => {
            const sortArr = sortField.value ? [{ field: sortField.value, direction: sortDir.value }] : [];
            const grp = groupField.value;
            if (persist && canModifyActiveView()) {
                state.sortOverride = null;
                state.groupByOverride = null;
                persistActiveViewPatch({ sort: sortArr, groupBy: grp });
            } else {
                state.sortOverride = sortArr;
                state.groupByOverride = grp;
                state.pagination.page = 1;
                loadDatabaseView(db.id, { page: 1 });
            }
        };

        return el('div', { className: 'wm-db-panel' }, [
            el('div', { className: 'wm-db-panel-row' }, [
                el('span', { className: 'wm-db-label', text: 'Sort:' }),
                sortField,
                sortDir,
                el('span', { className: 'wm-db-label', text: 'Group:' }),
                groupField,
                el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--sm',
                    text: 'Apply',
                    onClick: () => applySortGroup(false),
                }),
                canModifyActiveView()
                    ? el('button', {
                          type: 'button',
                          className: 'wm-db-btn wm-db-btn--sm wm-db-btn--primary',
                          text: 'Save to view',
                          onClick: () => applySortGroup(true),
                      })
                    : null,
            ]),
        ]);
    }

    function renderVisibleFieldsPanel(db, view, visibleFieldIds) {
        const selected = new Set(visibleFieldIds);
        const list = el('div', { className: 'wm-db-field-toggles' });

        for (const field of db.fields || []) {
            const cb = el('input', {
                type: 'checkbox',
                checked: selected.has(field.id),
                onChange: () => {
                    if (cb.checked) {
                        selected.add(field.id);
                    } else {
                        selected.delete(field.id);
                    }
                    const nextVisible = (db.fields || [])
                        .map((f) => f.id)
                        .filter((id) => selected.has(id));
                    if (canModifyActiveView()) {
                        persistActiveViewPatch({ visibleFields: nextVisible });
                    } else {
                        state.activeView.visibleFields = nextVisible;
                        renderDatabaseWorkspace();
                    }
                },
            });
            list.appendChild(
                el('label', { className: 'wm-db-check-pill' }, [
                    cb,
                    el('span', { text: field.name }),
                ]),
            );
        }

        return el('div', { className: 'wm-db-panel' }, [
            el('div', { className: 'wm-db-panel-head', text: `Visible fields for "${view.name}"` }),
            list,
        ]);
    }

    /* ---------------------------------------------------------------------- *
     * Layout 1: Editable Table View (#45, #49)
     * ---------------------------------------------------------------------- */

    function groupRowsByField(records, groupFieldId, schemaMap) {
        if (!groupFieldId || !schemaMap.has(groupFieldId)) {
            return [{ key: '__all__', label: '', records }];
        }
        const f = schemaMap.get(groupFieldId);
        const map = new Map();
        for (const rec of records) {
            const raw = rec.fields?.[groupFieldId];
            let label = 'Unassigned';
            if (f.type === 'person' && raw) {
                label = personNameById(raw, state.people);
            } else if (raw !== null && raw !== undefined && raw !== '') {
                label = Array.isArray(raw) ? raw.join(', ') : String(raw);
            }
            if (!map.has(label)) {
                map.set(label, []);
            }
            map.get(label).push(rec);
        }
        return [...map.entries()].map(([label, recs]) => ({ key: label, label, records: recs }));
    }

    function renderTableView(db, view, visibleFields, schemaMap) {
        if (state.records.length === 0) {
            return el('div', { className: 'wm-db-empty-state' }, [
                el('p', { text: 'No records match this view.' }),
                db.canCreateRecord
                    ? el('button', {
                          type: 'button',
                          className: 'wm-db-btn wm-db-btn--primary',
                          text: 'Add first record',
                          onClick: (ev) => openNewRecordDialog({ triggerEl: ev.currentTarget }),
                      })
                    : null,
            ]);
        }

        const groupFieldId = state.groupByOverride !== null ? state.groupByOverride : view.groupBy || '';
        const groups = groupRowsByField(state.records, groupFieldId, schemaMap);
        const wrap = el('div', { className: 'wm-db-table-wrap' });

        for (const group of groups) {
            if (group.label) {
                wrap.appendChild(
                    el('div', { className: 'wm-db-group-header' }, [
                        el('strong', { text: group.label }),
                        el('span', { className: 'wm-db-pill', text: String(group.records.length) }),
                    ]),
                );
            }

            const table = el('table', { className: 'wm-db-table' });
            const theadRow = el('tr', {}, [
                el('th', { scope: 'col', text: 'Title' }),
                ...visibleFields.map((f) => el('th', { scope: 'col', text: f.name })),
            ]);
            table.appendChild(el('thead', {}, [theadRow]));

            const tbody = el('tbody');
            for (const rec of group.records) {
                const tr = el('tr', { dataset: { recordId: rec.id } });
                const titleCell = el('td', { className: 'wm-db-title-cell' }, [
                    el('button', {
                        type: 'button',
                        className: 'wm-db-record-link',
                        text: rec.title,
                        onClick: () => app.go('read', rec.id),
                    }),
                    rec.canEdit
                        ? el('button', {
                              type: 'button',
                              className: 'wm-db-open-edit',
                              text: 'Open',
                              title: 'Open record page in editor',
                              onClick: () => app.go('edit', rec.id),
                          })
                        : null,
                ]);
                tr.appendChild(titleCell);

                for (const field of visibleFields) {
                    const td = el('td');
                    td.appendChild(
                        createFieldCell({
                            dbId: db.id,
                            record: rec,
                            field,
                            people: state.people,
                            canEdit: Boolean(rec.canEdit),
                            onCommit: (fid, val, onErr) =>
                                saveRecordPatch(db.id, rec.id, { fields: { [fid]: val } }, onErr),
                        }),
                    );
                    tr.appendChild(td);
                }
                tbody.appendChild(tr);
            }
            table.appendChild(tbody);
            wrap.appendChild(table);
        }

        return wrap;
    }

    /* ---------------------------------------------------------------------- *
     * Layout 2: Compact List View (#46)
     * ---------------------------------------------------------------------- */

    function renderCompactListView(db, view, visibleFields, schemaMap) {
        if (state.records.length === 0) {
            return el('div', { className: 'wm-db-empty-state' }, [
                el('p', { text: 'No records match this list.' }),
            ]);
        }

        const isCompactViewport = app.root.classList.contains('wm-compact');
        const shownFields = isCompactViewport ? visibleFields.slice(0, 2) : visibleFields;
        const groupFieldId = state.groupByOverride !== null ? state.groupByOverride : view.groupBy || '';
        const groups = groupRowsByField(state.records, groupFieldId, schemaMap);
        const container = el('div', { className: 'wm-db-list-wrap' });

        for (const group of groups) {
            if (group.label) {
                container.appendChild(
                    el('div', { className: 'wm-db-group-header' }, [
                        el('strong', { text: group.label }),
                        el('span', { className: 'wm-db-pill', text: String(group.records.length) }),
                    ]),
                );
            }

            const ul = el('ul', { className: 'wm-db-compact-list' });
            for (const rec of group.records) {
                const meta = el('div', { className: 'wm-db-compact-meta' });
                for (const field of shownFields) {
                    meta.appendChild(
                        createFieldCell({
                            dbId: db.id,
                            record: rec,
                            field,
                            people: state.people,
                            canEdit: Boolean(rec.canEdit),
                            compact: true,
                            onCommit: (fid, val, onErr) =>
                                saveRecordPatch(db.id, rec.id, { fields: { [fid]: val } }, onErr),
                        }),
                    );
                }

                ul.appendChild(
                    el('li', { className: 'wm-db-compact-row', dataset: { recordId: rec.id } }, [
                        el('div', { className: 'wm-db-compact-title-wrap' }, [
                            el('button', {
                                type: 'button',
                                className: 'wm-db-record-link',
                                text: rec.title,
                                onClick: () => app.go('read', rec.id),
                            }),
                        ]),
                        meta,
                    ]),
                );
            }
            container.appendChild(ul);
        }

        return container;
    }

    /* ---------------------------------------------------------------------- *
     * Layout 3: Kanban Status Board View (#47)
     * ---------------------------------------------------------------------- */

    function lanePager(info, name, calendar = false) {
        const nav = el('nav', { className: 'wm-db-lane-pages', 'aria-label': `${name} pages` });
        const move = (page) => {
            if (!calendar) state.lanePages = { ...state.lanePages, [info.key]: page };
            loadDatabaseView(state.currentDbId, { refresh: true, page: calendar ? page : 1 });
        };
        nav.append(
            el('button', { type: 'button', className: 'wm-db-btn', text: 'Previous', disabled: info.page <= 1,
                onClick: () => move(info.page - 1) }),
            el('span', { text: `${info.page} / ${info.totalPages}` }),
            el('button', { type: 'button', className: 'wm-db-btn', text: 'Next', disabled: info.page >= info.totalPages,
                onClick: () => move(info.page + 1) }),
        );
        return nav;
    }

    function renderBoardView(db, view, visibleFields, schemaMap) {
        const statusFields = (db.fields || []).filter((f) => f.type === 'status');
        const statusField =
            (view.statusField && schemaMap.get(view.statusField)) || statusFields[0] || null;
        if (!statusField) {
            return renderTableView(db, view, visibleFields, schemaMap);
        }

        const lanes = groupRecordsForBoard(state.records, statusField);
        const cardFields = visibleFields.filter((f) => f.id !== statusField.id);
        let draggedRecordId = null;

        const board = el('div', { className: 'wm-db-board' });

        for (const lane of lanes) {
            const info = state.pagination.lanes?.find((item) => item.key === lane.key);
            const laneEl = el('section', {
                className: 'wm-db-lane',
                dataset: { laneStatus: lane.key },
                'aria-label': `${lane.label} (${info?.total ?? lane.records.length})`,
                onDragover: (ev) => {
                    if (!lane.isUnassigned) {
                        ev.preventDefault();
                        laneEl.classList.add('is-drop-target');
                    }
                },
                onDragleave: () => laneEl.classList.remove('is-drop-target'),
                onDrop: async (ev) => {
                    ev.preventDefault();
                    laneEl.classList.remove('is-drop-target');
                    const recId = draggedRecordId || Number.parseInt(ev.dataTransfer?.getData('text/plain') || '0', 10);
                    draggedRecordId = null;
                    if (!recId || lane.isUnassigned) {
                        return;
                    }
                    const rec = state.records.find((r) => Number(r.id) === Number(recId));
                    if (!rec || !rec.canEdit) {
                        app.notice('You do not have permission to move this card.', 'error');
                        return;
                    }
                    if ((rec.fields?.[statusField.id] || '') === lane.key) {
                        return;
                    }
                    await saveRecordPatch(db.id, rec.id, { fields: { [statusField.id]: lane.key } });
                },
            });

            laneEl.appendChild(
                el('header', { className: 'wm-db-lane-head' }, [
                    el('span', {
                        className: `wm-db-badge wm-db-tone--${lane.isUnassigned ? 'slate' : toneForOption(lane.key, statusField.options)}`,
                        text: lane.label,
                    }),
                    el('span', { className: 'wm-db-lane-count', text: String(info?.total ?? lane.records.length) }),
                ]),
            );

            const cardsHost = el('div', { className: 'wm-db-lane-cards' });
            for (const rec of lane.records) {
                const card = el('article', {
                    className: 'wm-db-card',
                    draggable: rec.canEdit ? 'true' : undefined,
                    dataset: { recordId: rec.id },
                    onDragstart: (ev) => {
                        draggedRecordId = rec.id;
                        if (ev.dataTransfer) {
                            ev.dataTransfer.setData('text/plain', String(rec.id));
                            ev.dataTransfer.effectAllowed = 'move';
                        }
                        card.classList.add('is-dragging');
                    },
                    onDragend: () => {
                        draggedRecordId = null;
                        card.classList.remove('is-dragging');
                    },
                });

                card.appendChild(
                    el('button', {
                        type: 'button',
                        className: 'wm-db-card-title',
                        text: rec.title,
                        onClick: () => app.go('read', rec.id),
                    }),
                );

                if (cardFields.length > 0) {
                    const meta = el('div', { className: 'wm-db-card-meta' });
                    for (const f of cardFields) {
                        const rawVal = rec.fields?.[f.id];
                        const isEmpty =
                            rawVal === null || rawVal === undefined || rawVal === '' || (Array.isArray(rawVal) && rawVal.length === 0);
                        if (isEmpty) {
                            continue;
                        }
                        meta.appendChild(
                            el('div', { className: 'wm-db-card-prop' }, [
                                el('span', { className: 'wm-db-card-prop-label', text: f.name }),
                                createFieldCell({
                                    dbId: db.id,
                                    record: rec,
                                    field: f,
                                    people: state.people,
                                    canEdit: false,
                                    compact: true,
                                    onCommit: () => Promise.resolve({ ok: false }),
                                }),
                            ]),
                        );
                    }
                    if (meta.childNodes.length > 0) {
                        card.appendChild(meta);
                    }
                }

                // Accessible keyboard move control (mirrors drag-and-drop via same validated endpoint)
                if (rec.canEdit) {
                    const moveSel = el('select', {
                        className: 'wm-db-card-move',
                        'aria-label': `Move ${rec.title} to status`,
                        onChange: async () => {
                            const nextStatus = moveSel.value;
                            const res = await saveRecordPatch(db.id, rec.id, {
                                fields: { [statusField.id]: nextStatus },
                            });
                            if (!res.ok) {
                                moveSel.value = lane.key;
                            }
                        },
                    });
                    if (lane.isUnassigned) {
                        moveSel.appendChild(el('option', { value: '', text: 'Unassigned', selected: true }));
                    }
                    for (const opt of statusField.options || []) {
                        moveSel.appendChild(el('option', { value: opt, text: opt, selected: opt === lane.key }));
                    }
                    card.appendChild(moveSel);
                }

                cardsHost.appendChild(card);
            }

            laneEl.appendChild(cardsHost);
            if (info?.totalPages > 1) laneEl.appendChild(lanePager(info, lane.label));

            if (db.canCreateRecord && !lane.isUnassigned) {
                laneEl.appendChild(
                    el(
                        'button',
                        {
                            type: 'button',
                            className: 'wm-db-lane-add',
                            onClick: (ev) =>
                                openNewRecordDialog({
                                    presetFields: { [statusField.id]: lane.key },
                                    triggerEl: ev.currentTarget,
                                }),
                        },
                        [svgIcon('plus'), el('span', { text: 'Add card' })],
                    ),
                );
            }

            board.appendChild(laneEl);
        }

        return board;
    }

    /* ---------------------------------------------------------------------- *
     * Layout 4: Calendar View (#48)
     * ---------------------------------------------------------------------- */

    function renderCalendarView(db, view, schemaMap) {
        const dateFields = (db.fields || []).filter((f) => f.type === 'date');
        const dateField =
            (view.dateField && schemaMap.get(view.dateField)) || dateFields[0] || null;
        if (!dateField) {
            return renderTableView(db, view, db.fields || [], schemaMap);
        }

        const matrix = buildCalendarMonth(
            state.records,
            dateField.id,
            state.calendarYear,
            state.calendarMonth,
        );
        const monthLabel = new Date(Date.UTC(matrix.year, matrix.month, 1)).toLocaleDateString(
            undefined,
            { month: 'long', year: 'numeric', timeZone: 'UTC' },
        );

        let draggedRecId = null;
        const wrap = el('div', { className: 'wm-db-calendar-wrap' });

        // Calendar header controls
        const nav = el('div', { className: 'wm-db-cal-head' }, [
            el('div', { className: 'wm-db-cal-nav' }, [
                el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--sm',
                    text: '‹ Prev',
                    onClick: () => {
                        if (state.calendarMonth === 0) {
                            state.calendarMonth = 11;
                            state.calendarYear -= 1;
                        } else {
                            state.calendarMonth -= 1;
                        }
                        loadDatabaseView(db.id, { refresh: true, page: 1 });
                    },
                }),
                el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--sm',
                    text: 'Today',
                    onClick: () => {
                        const now = new Date();
                        state.calendarYear = now.getFullYear();
                        state.calendarMonth = now.getMonth();
                        loadDatabaseView(db.id, { refresh: true, page: 1 });
                    },
                }),
                el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--sm',
                    text: 'Next ›',
                    onClick: () => {
                        if (state.calendarMonth === 11) {
                            state.calendarMonth = 0;
                            state.calendarYear += 1;
                        } else {
                            state.calendarMonth += 1;
                        }
                        loadDatabaseView(db.id, { refresh: true, page: 1 });
                    },
                }),
                el('h2', { className: 'wm-db-cal-month', text: monthLabel }),
            ]),
            dateFields.length > 1
                ? el('label', { className: 'wm-db-cal-field-pick' }, [
                      el('span', { className: 'wm-db-muted', text: 'Date field:' }),
                      el(
                          'select',
                          {
                              className: 'wm-db-select',
                              onChange: (ev) => {
                                  if (canModifyActiveView()) {
                                      persistActiveViewPatch({ dateField: ev.target.value });
                                  } else {
                                      state.dateField = ev.target.value;
                                      loadDatabaseView(db.id, { refresh: true, page: 1 });
                                  }
                              },
                          },
                          dateFields.map((f) =>
                              el('option', { value: f.id, text: f.name, selected: f.id === dateField.id }),
                          ),
                      ),
                  ])
                : el('span', { className: 'wm-db-muted', text: `Plotted by ${dateField.name}` }),
        ]);

        wrap.appendChild(nav);

        // Weekday headers + day cells
        const grid = el('div', { className: 'wm-db-cal-grid' });
        for (const dayName of ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']) {
            grid.appendChild(el('div', { className: 'wm-db-cal-dow', text: dayName }));
        }

        const todayIso = new Date().toISOString().slice(0, 10);
        for (const cell of matrix.days) {
            const cellEl = el('div', {
                className: `wm-db-cal-cell${cell.inMonth ? '' : ' is-outside'}${cell.iso === todayIso ? ' is-today' : ''}`,
                dataset: { date: cell.iso },
                onDragover: (ev) => {
                    ev.preventDefault();
                    cellEl.classList.add('is-drop-target');
                },
                onDragleave: () => cellEl.classList.remove('is-drop-target'),
                onDrop: async (ev) => {
                    ev.preventDefault();
                    cellEl.classList.remove('is-drop-target');
                    const recId = draggedRecId || Number.parseInt(ev.dataTransfer?.getData('text/plain') || '0', 10);
                    draggedRecId = null;
                    if (!recId) {
                        return;
                    }
                    const rec = state.records.find((r) => Number(r.id) === Number(recId));
                    if (!rec || !rec.canEdit) {
                        app.notice('You do not have permission to reschedule this record.', 'error');
                        return;
                    }
                    if ((rec.fields?.[dateField.id] || '') === cell.iso) {
                        return;
                    }
                    await saveRecordPatch(db.id, rec.id, { fields: { [dateField.id]: cell.iso } });
                },
            });

            cellEl.appendChild(
                el('div', { className: 'wm-db-cal-day-head' }, [
                    el('span', { className: 'wm-db-cal-day-num', text: String(cell.day) }),
                    db.canCreateRecord
                        ? el('button', {
                              type: 'button',
                              className: 'wm-db-cal-day-add',
                              title: `Add record on ${cell.iso}`,
                              'aria-label': `Add record on ${cell.iso}`,
                              text: '+',
                              onClick: (ev) =>
                                  openNewRecordDialog({
                                      presetFields: { [dateField.id]: cell.iso },
                                      triggerEl: ev.currentTarget,
                                  }),
                          })
                        : null,
                ]),
            );

            const items = el('div', { className: 'wm-db-cal-items' });
            for (const rec of cell.records) {
                items.appendChild(
                    el('button', {
                        type: 'button',
                        className: 'wm-db-cal-pill',
                        draggable: rec.canEdit ? 'true' : undefined,
                        text: rec.title,
                        onDragstart: (ev) => {
                            draggedRecId = rec.id;
                            if (ev.dataTransfer) {
                                ev.dataTransfer.setData('text/plain', String(rec.id));
                            }
                        },
                        onClick: () => app.go('read', rec.id),
                    }),
                );
            }
            cellEl.appendChild(items);
            grid.appendChild(cellEl);
        }

        wrap.appendChild(grid);

        // Undated records kept separate (#48)
        if (matrix.undated.length > 0) {
            const info = state.pagination.lanes?.[0];
            const undatedBox = el('details', { className: 'wm-db-undated', open: true }, [
                el('summary', {
                    className: 'wm-db-undated-summary',
                    text: `Undated records (${info?.total ?? matrix.undated.length}) — not plotted on the calendar`,
                }),
                el(
                    'div',
                    { className: 'wm-db-undated-list' },
                    matrix.undated.map((rec) =>
                        el('div', { className: 'wm-db-undated-row' }, [
                            el('button', {
                                type: 'button',
                                className: 'wm-db-record-link',
                                text: rec.title,
                                onClick: () => app.go('read', rec.id),
                            }),
                            rec.canEdit
                                ? createFieldCell({
                                      dbId: db.id,
                                      record: rec,
                                      field: dateField,
                                      people: state.people,
                                      canEdit: true,
                                      compact: true,
                                      onCommit: (fid, val, onErr) =>
                                          saveRecordPatch(db.id, rec.id, { fields: { [fid]: val } }, onErr),
                                  })
                                : null,
                        ]),
                    ),
                ),
            ]);
            if (info?.totalPages > 1) undatedBox.appendChild(lanePager(info, 'Undated', true));
            wrap.appendChild(undatedBox);
        }

        return wrap;
    }

    /* ---------------------------------------------------------------------- *
     * Pagination Bar (#58)
     * ---------------------------------------------------------------------- */

    function renderPaginationBar(db) {
        const p = state.pagination;
        const start = p.total === 0 ? 0 : (p.page - 1) * p.perPage + 1;
        const end = Math.min(p.total, p.page * p.perPage);

        const sizeSelect = el('select', {
            className: 'wm-db-select wm-db-select--sm',
            'aria-label': 'Records per page',
            onChange: () => {
                const nextSize = Number.parseInt(sizeSelect.value, 10) || 25;
                state.pagination.perPage = nextSize;
                state.pagination.page = 1;
                loadDatabaseView(db.id, { page: 1, perPage: nextSize });
            },
        });
        for (const n of [10, 25, 50, 100]) {
            sizeSelect.appendChild(el('option', { value: String(n), text: `${n} / page`, selected: p.perPage === n }));
        }

        return el('footer', { className: 'wm-db-pagination', 'aria-label': 'Pagination' }, [
            el('span', {
                className: 'wm-db-muted',
                text: p.total === 0 ? '0 records' : `Showing ${start}–${end} of ${p.total} records`,
            }),
            el('div', { className: 'wm-db-page-controls' }, [
                sizeSelect,
                el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--sm',
                    disabled: p.page <= 1,
                    text: 'Previous',
                    onClick: () => loadDatabaseView(db.id, { page: Math.max(1, p.page - 1) }),
                }),
                el('span', { className: 'wm-db-page-num', text: `Page ${p.page} of ${p.totalPages}` }),
                el('button', {
                    type: 'button',
                    className: 'wm-db-btn wm-db-btn--sm',
                    disabled: !p.hasMore,
                    text: 'Next',
                    onClick: () => loadDatabaseView(db.id, { page: p.page + 1 }),
                }),
            ]),
        ]);
    }

    /* ---------------------------------------------------------------------- *
     * Record Page Properties Bar (#40) & Embedded Database Hydration (#43, #44)
     * ---------------------------------------------------------------------- */

    async function mountRecordPropertiesForPage(pageId) {
        const host = contentHost();
        if (!host || !pageId) {
            return;
        }
        try {
            const ctx = await app.api(`/records/${pageId}/context`);
            // Verify user hasn't navigated away while fetching
            if (app.route?.view !== 'read' || Number(app.route?.id) !== Number(pageId)) {
                return;
            }
            if (!ctx || !ctx.isRecord || !ctx.database || !ctx.record) {
                return;
            }
            const existing = host.querySelector('.wm-db-record-props');
            if (existing) {
                existing.remove();
            }

            const db = ctx.database;
            let rec = ctx.record;
            const people = ctx.people || [];

            const bar = el('section', {
                className: 'wm-db-record-props',
                'aria-label': `${db.title} record properties`,
            });

            const renderBar = () => {
                bar.innerHTML = '';
                bar.appendChild(
                    el('div', { className: 'wm-db-record-props-head' }, [
                        el(
                            'button',
                            {
                                type: 'button',
                                className: 'wm-db-back-link',
                                onClick: () => app.go('database', db.id),
                            },
                            [svgIcon('database'), el('span', { text: db.title })],
                        ),
                        el('span', {
                            className: 'wm-db-record-meta',
                            text: `Created by ${rec.creator?.name || 'Unknown'} · Last edited by ${rec.lastEditor?.name || 'Unknown'}`,
                        }),
                    ]),
                );

                const grid = el('div', { className: 'wm-db-props-grid' });
                for (const field of db.fields || []) {
                    grid.appendChild(
                        el('div', { className: 'wm-db-prop-row' }, [
                            el('div', { className: 'wm-db-prop-label', text: field.name }),
                            createFieldCell({
                                dbId: db.id,
                                record: rec,
                                field,
                                people,
                                canEdit: Boolean(rec.canEdit),
                                onCommit: async (fid, val, onErr) => {
                                    const res = await saveRecordPatch(
                                        db.id,
                                        rec.id,
                                        { fields: { [fid]: val }, revision: rec.revision },
                                        onErr,
                                    );
                                    if (res.ok && res.record) {
                                        rec = res.record;
                                    }
                                    renderBar();
                                    return res;
                                },
                            }),
                        ]),
                    );
                }
                bar.appendChild(grid);
            };

            renderBar();
            host.insertBefore(bar, host.firstChild);
        } catch {
            // Standalone page or unavailable context — leave page untouched.
        }
    }

    async function hydrateEmbeddedDatabases() {
        const host = contentHost();
        if (!host) {
            return;
        }
        const embeds = [...host.querySelectorAll('[data-wp-mem-embed-db]')];
        for (const container of embeds) {
            const dbId = Number.parseInt(container.dataset.dbId || '0', 10);
            const viewId = container.dataset.viewId || '';
            if (!dbId) {
                continue;
            }
            hydrateSingleEmbed(container, dbId, viewId);
        }
    }

    async function hydrateSingleEmbed(container, dbId, viewId) {
        try {
            const data = await app.api(
                `/databases/${dbId}${buildQueryString({ viewId, page: 1, perPage: 25 })}`,
            );
            if (!container.isConnected) {
                return;
            }
            const db = data.database;
            const activeView = data.activeView;
            const people = data.people || [];
            let records = Array.isArray(data.records) ? data.records : [];
            const schemaMap = new Map((db.fields || []).map((f) => [f.id, f]));
            const visibleFields = (activeView?.visibleFields || (db.fields || []).map((f) => f.id))
                .map((id) => schemaMap.get(id))
                .filter(Boolean);

            const renderEmbed = () => {
                container.innerHTML = '';
                container.appendChild(
                    el('div', { className: 'wm-db-embed-head' }, [
                        el('div', { className: 'wm-db-embed-title-group' }, [
                            svgIcon('database'),
                            el('button', {
                                type: 'button',
                                className: 'wm-db-embed-title-btn',
                                text: db.title,
                                onClick: () => app.go('database', db.id),
                            }),
                            activeView?.name
                                ? el('span', { className: 'wm-db-pill', text: activeView.name })
                                : null,
                        ]),
                        el('button', {
                            type: 'button',
                            className: 'wm-db-btn wm-db-btn--sm',
                            text: 'Open full database',
                            onClick: () => app.go('database', db.id),
                        }),
                    ]),
                );

                if (records.length === 0) {
                    container.appendChild(el('p', { className: 'wm-db-embed-empty', text: 'No records match this view.' }));
                    return;
                }

                const table = el('table', { className: 'wm-db-table wm-db-table--embed' });
                table.appendChild(
                    el('thead', {}, [
                        el('tr', {}, [
                            el('th', { scope: 'col', text: 'Title' }),
                            ...visibleFields.map((f) => el('th', { scope: 'col', text: f.name })),
                        ]),
                    ]),
                );

                const tbody = el('tbody');
                for (const rec of records) {
                    const tr = el('tr', { dataset: { recordId: rec.id } });
                    tr.appendChild(
                        el('td', {}, [
                            el('button', {
                                type: 'button',
                                className: 'wm-db-record-link',
                                text: rec.title,
                                onClick: () => app.go('read', rec.id),
                            }),
                        ]),
                    );
                    for (const field of visibleFields) {
                        const td = el('td');
                        td.appendChild(
                            createFieldCell({
                                dbId: db.id,
                                record: rec,
                                field,
                                people,
                                canEdit: Boolean(rec.canEdit),
                                compact: true,
                                onCommit: async (fid, val, onErr) => {
                                    const res = await saveRecordPatch(
                                        db.id,
                                        rec.id,
                                        { fields: { [fid]: val } },
                                        onErr,
                                    );
                                    if (res.ok) {
                                        // Re-query this embedded view so filter membership updates cleanly (#44)
                                        await hydrateSingleEmbed(container, dbId, viewId);
                                    } else {
                                        records = applySavedRecord({ records, result: res });
                                        renderEmbed();
                                    }
                                    return res;
                                },
                            }),
                        );
                        tr.appendChild(td);
                    }
                    tbody.appendChild(tr);
                }
                table.appendChild(tbody);
                container.appendChild(el('div', { className: 'wm-db-table-wrap' }, [table]));
            };

            renderEmbed();
        } catch {
            // Keep server-rendered fallback intact if live hydration fails.
        }
    }

    /* ---------------------------------------------------------------------- *
     * Register Workspace Routes, Actions, and Event Subscriptions
     * ---------------------------------------------------------------------- */

    app.register('databases', async () => {
        if (!state.loadedList) {
            await refreshCollectionsList();
        }
        renderDatabasesDirectory();
    });

    app.register('database', async ({ id }) => {
        const dbId = Number.parseInt(String(id || '0'), 10);
        if (!dbId) {
            app.go('databases', 0);
            return;
        }
        clearWindow();
        state.search = '';
        state.activePresetId = '';
        state.adHocFilters = [];
        state.sortOverride = null;
        state.groupByOverride = null;
        state.showFiltersPanel = false;
        state.showFieldsPanel = false;
        state.showSortPanel = false;
        state.pagination.page = 1;

        const host = contentHost();
        if (host) {
            host.innerHTML = '';
            host.appendChild(el('div', { className: 'wm-db-loading', text: 'Loading database…' }));
        }
        await loadDatabaseView(dbId, { page: 1 });
    });

    app.action('new-database', (triggerEl) => {
        openCreateDatabaseDialog(triggerEl);
    });

    app.on('route', () => {
        ++state.requestSeq;
        mountedView?.destroy();
        mountedView = null;
        mountedForm?.destroy();
        mountedForm = null;
        state.currentDbId = 0;
        clearWindow();
        renderSidebarCollections();
    });

    app.on('pages-changed', () => {
        refreshCollectionsList();
    });

    app.on('page', (detail) => {
        if (detail && detail.id) {
            mountRecordPropertiesForPage(detail.id);
        }
        hydrateEmbeddedDatabases();
    });

    // Keep sibling embedded views on the same page in sync when a record updates (#44)
    app.on('database-record-updated', ({ dbId }) => {
        const host = contentHost();
        if (!host) {
            return;
        }
        for (const container of host.querySelectorAll(`[data-wp-mem-embed-db][data-db-id="${dbId}"]`)) {
            hydrateSingleEmbed(container, dbId, container.dataset.viewId || '');
        }
    });

    // Render initial sidebar state synchronously; fetch collections asynchronously (never block mount!)
    renderSidebarCollections();
    refreshCollectionsList();
}
