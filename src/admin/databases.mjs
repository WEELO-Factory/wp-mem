import { formatPropertyLabel } from '../../scripts/dataviews/fields.mjs';
import { normalizeCalendarMonth } from './calendar.mjs';
import { normalizeLayout, resolveLayout, routeRegex } from './shared.mjs';

export { normalizeCalendarMonth };

export function recordReference(context, databaseId, recordId) {
    if (!context?.isRecord || context.database?.id !== databaseId || context.record?.id !== recordId) return null;
    const { database, record, people } = context;
    return {
        title: record.title,
        properties: database.fields.map((field) => ({
            id: field.id,
            name: field.name,
            value: formatPropertyLabel(record, field, people),
        })),
    };
}

export const OPERATORS_BY_TYPE = Object.freeze({
    text: ['contains', 'not_contains', 'eq', 'neq', 'is_empty', 'is_not_empty'],
    boolean: ['eq', 'neq', 'is_empty', 'is_not_empty'],
    number: ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_empty', 'is_not_empty'],
    date: ['on', 'before', 'after', 'on_or_before', 'on_or_after', 'is_empty', 'is_not_empty'],
    person: ['is_me', 'is_not_me', 'eq', 'neq', 'is_empty', 'is_not_empty'],
    status: ['eq', 'neq', 'in', 'not_in', 'is_empty', 'is_not_empty'],
    tags: ['contains', 'not_contains', 'is_empty', 'is_not_empty'],
    relation: ['contains', 'not_contains', 'is_empty', 'is_not_empty'],
});

export const OPERATOR_LABELS = {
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
    not_in: 'is none of',
    is_empty: 'is empty',
    is_not_empty: 'is not empty',
};

export const FIELD_TYPES = ['text', 'number', 'date', 'boolean', 'person', 'status', 'tags', 'relation'];

const SAFE_VIEW_ID = routeRegex('savedView');

export function assignmentDatabases(databases) {
    return (databases ?? []).filter(({ fields }) =>
        fields?.some((field) => field.id === 'owner' && field.type === 'person') &&
        fields.some((field) => field.id === 'status' && field.type === 'status' && field.options?.includes('Done'))
    );
}

export function assignmentPage(page, resource, last, revision) {
    const { pending, data, error } = resource;
    const rewind = !pending && page > 1 && data?.records.length === 0 &&
        (data.pagination.total > 0 || data.pagination.page > 1);
    const busy = Boolean(pending || rewind);
    const retryable = Number(error?.data?.status ?? error?.status) >= 500 || error?.code === 'fetch_error';
    const previous = last?.revision === revision ? last?.data : null;
    const visible = busy || retryable ? previous : data ?? null;
    return { busy, rewind, visible, pagination: visible?.pagination ?? (busy ? last?.data.pagination : null) };
}

export function quickFilterChoices(presets) {
    const mine = presets.find((preset) => preset.id === 'preset_my_open');
    const choices = mine ? [mine, ...presets.filter((preset) => preset !== mine)] : presets;
    return { shortcuts: choices.slice(0, 3), more: choices.slice(3) };
}

/**
 * Normalize an embedded database block layout attribute (#43, #471).
 *
 * @param {any} layout
 * @returns {'' | 'table' | 'list' | 'grid' | 'board' | 'calendar'}
 */
export function normalizeEmbedLayout(layout) {
    return normalizeLayout(layout);
}

/**
 * Normalize an embedded database block page size within safe bounds 1–100 (#43).
 *
 * @param {any} raw
 * @param {number|null} fallback
 * @returns {number|null}
 */
export function normalizeEmbedPerPage(raw, fallback = null) {
    if (raw === null || raw === undefined || raw === '' || typeof raw === 'boolean') {
        return fallback;
    }
    const num = Number(raw);
    if (!Number.isFinite(num)) {
        return fallback;
    }
    return Math.min(100, Math.max(1, Math.trunc(num)));
}

/**
 * Parse sanitized server dataset attributes from a rendered wp-mem/database block container (#43, #44).
 *
 * @param {Record<string, string | undefined>} dataset
 */
export function parseEmbedDataset(dataset = {}) {
    const dbId = Number.parseInt(String(dataset.dbId || '0'), 10) || 0;
    const rawRequested = dataset.requestedViewId !== undefined ? dataset.requestedViewId : dataset.viewId || '';
    const viewId = typeof rawRequested === 'string' && SAFE_VIEW_ID.test(rawRequested.trim()) ? rawRequested.trim() : '';
    const layout =
        dataset.layoutOverride !== undefined
            ? normalizeEmbedLayout(dataset.layoutOverride)
            : normalizeEmbedLayout(dataset.layout);
    const perPage = normalizeEmbedPerPage(dataset.perPage, null);
    const unavailable = dataset.embedState === 'unavailable';
    const canEditPage = dataset.canEditPage === '1';
    return {
        dbId: dbId > 0 ? dbId : 0,
        viewId,
        layout,
        perPage,
        unavailable,
        canEditPage,
    };
}

/**
 * Identify server errors that indicate a referenced saved view is missing, deleted, invalid, or private (#44).
 *
 * @param {any} error
 * @returns {boolean}
 */
export function isUnavailableViewError(error) {
    const code = error?.code || '';
    return code === 'wp_mem_view_not_found' || code === 'wp_mem_view_forbidden' || code === 'invalid_view_id';
}

// Single-line controls already submit through the native form. A text cell
// also needs Shift+Enter for newlines and Enter for IME composition.
export function shouldSubmitTextCell(event) {
    return (
        event.target?.tagName === 'TEXTAREA' &&
        event.key === 'Enter' &&
        !event.defaultPrevented &&
        !event.shiftKey &&
        !event.ctrlKey &&
        !event.altKey &&
        !event.metaKey &&
        !event.isComposing &&
        !event.nativeEvent?.isComposing &&
        event.keyCode !== 229
    );
}

/**
 * Per-record write coordinator that serializes consecutive edits to the same record,
 * chains only this client's own server-acknowledged revisions so rapid edits never conflict
 * with themselves, reconciles out-of-order fetches, and preserves real 409 conflict detection (#45).
 */
export function createRecordSaver() {
    const entries = new Map();

    function getEntry(dbId, recordId) {
        const key = `${Number(dbId)}:${Number(recordId)}`;
        let entry = entries.get(key);
        if (!entry) {
            entry = {
                tail: Promise.resolve(),
                latestRecord: null,
                acknowledgedFrom: new Set(),
            };
            entries.set(key, entry);
        }
        return entry;
    }

    function save({ dbId, recordId, baseRevision }, send, { onSaved = undefined, onConflict = undefined } = {}) {
        const entry = getEntry(dbId, recordId);
        const startRev = Number(baseRevision);

        const run = entry.tail.then(async () => {
            const revisionToSend =
                entry.latestRecord &&
                Number.isFinite(startRev) &&
                entry.acknowledgedFrom.has(startRev) &&
                Number(entry.latestRecord.revision) > startRev
                    ? Number(entry.latestRecord.revision)
                    : startRev;

            try {
                const response = await send(revisionToSend);
                const savedRecord = response?.record || null;
                if (savedRecord && Number.isFinite(Number(savedRecord.revision))) {
                    const nextRev = Number(savedRecord.revision);
                    if (!entry.latestRecord || nextRev >= Number(entry.latestRecord.revision)) {
                        if (Number.isFinite(revisionToSend)) {
                            entry.acknowledgedFrom.add(revisionToSend);
                        }
                        if (Number.isFinite(startRev)) {
                            entry.acknowledgedFrom.add(startRev);
                        }
                        entry.latestRecord = structuredClone(savedRecord);
                    }
                    onSaved?.(savedRecord);
                }
                return response;
            } catch (error) {
                const isConflict =
                    error?.code === 'wp_mem_revision_conflict' || Number(error?.data?.status) === 409;
                if (isConflict) {
                    entry.acknowledgedFrom.clear();
                    const serverRecord = error?.data?.record || null;
                    if (
                        serverRecord &&
                        (!entry.latestRecord ||
                            Number(serverRecord.revision) >= Number(entry.latestRecord.revision))
                    ) {
                        entry.latestRecord = structuredClone(serverRecord);
                    }
                    onConflict?.(serverRecord, error);
                }
                throw error;
            }
        });

        entry.tail = run.catch(() => {});
        return run;
    }

    function reconcile(dbId, records) {
        if (!Array.isArray(records)) return records;
        return records.map((record) => {
            if (!record || record.id == null) return record;
            const entry = entries.get(`${Number(dbId)}:${Number(record.id)}`);
            if (!entry?.latestRecord) return record;
            const fetchedRev = Number(record.revision) || 0;
            const latestRev = Number(entry.latestRecord.revision) || 0;
            if (fetchedRev < latestRev) {
                return structuredClone(entry.latestRecord);
            }
            if (fetchedRev > latestRev) {
                entry.acknowledgedFrom.clear();
                entry.latestRecord = structuredClone(record);
            }
            return record;
        });
    }

    function reconcileSingle(dbId, record) {
        if (!record || record.id == null) return record;
        return reconcile(dbId, [record])[0];
    }

    return { save, reconcile, reconcileSingle };
}

/**
 * Validate whether moving a Kanban card to a target status (including Unassigned / "") is allowed (#47).
 *
 * @param {{ record?: Record<string, any> | null, field?: Record<string, any> | null, targetStatus?: any }} input
 * @returns {{ allowed: boolean, value?: string, code?: string, reason?: string }}
 */
export function canMoveBoardCard({ record, field, targetStatus } = {}) {
    if (!record?.canEdit) {
        return {
            allowed: false,
            code: 'FORBIDDEN',
            reason: 'You do not have permission to edit this record.',
        };
    }
    if (!field || field.type !== 'status') {
        return {
            allowed: false,
            code: 'INVALID_FIELD',
            reason: 'Board lanes only support status fields.',
        };
    }
    const normalized = targetStatus === null || targetStatus === undefined ? '' : String(targetStatus).trim();
    if (normalized === '') {
        if (field.required) {
            return {
                allowed: false,
                code: 'REQUIRED_FIELD',
                reason: `${field.name || 'Status'} is required and cannot be moved to Unassigned.`,
            };
        }
        return { allowed: true, value: '' };
    }
    const opts = Array.isArray(field.options) ? field.options : [];
    if (opts.length > 0 && !opts.includes(normalized)) {
        return {
            allowed: false,
            code: 'INVALID_STATUS',
            reason: `Invalid status "${normalized}".`,
        };
    }
    return { allowed: true, value: normalized };
}

/**
 * Convert a validated YYYY-MM string to a timezone-safe local Date on the 1st of that month (#48).
 *
 * @param {any} monthKey
 * @param {Date} [fallback]
 * @returns {Date}
 */
export function monthKeyToDate(monthKey, fallback = new Date()) {
    const normalized = normalizeCalendarMonth(monthKey);
    if (!normalized) {
        return new Date(fallback.getFullYear(), fallback.getMonth(), 1);
    }
    const [year, month] = normalized.split('-').map(Number);
    return new Date(year, month - 1, 1);
}

/**
 * Resolve the destination database route when returning from a record page (#46, #48).
 * Restores the originating saved view (and calendar month when applicable) only if that view
 * still exists and is accessible; otherwise falls back cleanly to the database default view.
 *
 * @param {{ dbId?: number, savedView?: string, month?: string } | null | undefined} origin
 * @param {{ id: number, views?: Array<Record<string, any>>, defaultViewId?: string, fields?: Array<Record<string, any>> }} db
 * @returns {{ dbId: number, savedView: string, month: string }}
 */
export function resolveRecordReturnRoute(origin, db) {
    const dbId = Number(db?.id || 0);
    if (!origin || Number(origin.dbId) !== dbId || dbId <= 0) {
        return { dbId, savedView: '', month: '' };
    }
    const views = Array.isArray(db?.views) ? db.views : [];
    const types = Array.isArray(db?.fields) ? db.fields.map((f) => f.type) : [];
    const normalizedMonth = normalizeCalendarMonth(origin.month);

    if (origin.savedView) {
        const matched = views.find((view) => view && view.id === origin.savedView);
        if (!matched) {
            return { dbId, savedView: '', month: '' };
        }
        const effLayout = chooseLayout({ layout: matched.effectiveLayout || matched.layout, types });
        return {
            dbId,
            savedView: matched.id,
            month: effLayout === 'calendar' ? normalizedMonth : '',
        };
    }

    const defaultView = views.find((view) => view && view.id === db?.defaultViewId) || views[0];
    const effLayout = defaultView
        ? chooseLayout({ layout: defaultView.effectiveLayout || defaultView.layout, types })
        : 'table';
    return {
        dbId,
        savedView: '',
        month: effLayout === 'calendar' ? normalizedMonth : '',
    };
}

/**
 * Choose an effective database view layout given the requested layout and available
 * schema field types. Falls back to "table" for unknown layouts or when a required
 * field type (status for board, date for calendar) is absent.
 *
 * @param {{ layout?: unknown, types?: unknown[] }} input
 * @returns {'table' | 'list' | 'grid' | 'board' | 'calendar'}
 */
export function chooseLayout({ layout, types = [] } = {}) {
    return resolveLayout(layout, types);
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
export function groupRecordsForBoard(records, statusField, { includeEmptyUnassigned = false } = {}) {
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

    if (unassigned.length > 0 || includeEmptyUnassigned) {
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

export function buildQueryString(params) {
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

const UNARY_FILTER_OPS = new Set(['is_me', 'is_not_me', 'is_empty', 'is_not_empty']);

export function normalizeBooleanFilterValue(value) {
    if (value === true || value === 1) return true;
    if (typeof value === 'string') {
        const lower = value.trim().toLowerCase();
        if (lower === 'true' || lower === '1') return true;
        if (lower === 'false' || lower === '0') return false;
    }
    return false;
}

export function normalizeFilterRule(rule, schema = []) {
    if (!rule || typeof rule !== 'object') return rule;
    const field = Array.isArray(schema) ? schema.find((f) => f && f.id === rule.field) : null;
    const op = String(rule.op || '');
    if (UNARY_FILTER_OPS.has(op)) {
        return { field: rule.field, op, value: '' };
    }
    if (op === 'in' || op === 'not_in') {
        const list = Array.isArray(rule.value)
            ? rule.value.map((v) => String(v).trim()).filter(Boolean)
            : typeof rule.value === 'string'
              ? rule.value
                    .split(',')
                    .map((v) => v.trim())
                    .filter(Boolean)
              : [];
        return { field: rule.field, op, value: list };
    }
    if (field?.type === 'boolean') {
        return { field: rule.field, op, value: normalizeBooleanFilterValue(rule.value) };
    }
    return { field: rule.field, op, value: rule.value ?? '' };
}

export function compatiblePresetFilters(extraFilters = [], barFilters = [], schema = []) {
    const fieldMap = new Map((schema || []).map((field) => [field.id, field]));
    const combined = [...(extraFilters || []), ...(barFilters || [])];
    const clean = [];
    for (const raw of combined) {
        if (!raw || typeof raw !== 'object') continue;
        const field = fieldMap.get(raw.field);
        if (!field) continue;
        const allowed = getOperatorsForType(field.type);
        if (!allowed.includes(raw.op)) continue;
        const rule = normalizeFilterRule(raw, schema);
        if (UNARY_FILTER_OPS.has(rule.op)) {
            clean.push(rule);
            continue;
        }
        if (rule.op === 'in' || rule.op === 'not_in') {
            if (Array.isArray(rule.value) && rule.value.length > 0) clean.push(rule);
            continue;
        }
        if (field.type === 'boolean') {
            clean.push(rule);
            continue;
        }
        if (rule.value !== '' && rule.value !== null && rule.value !== undefined) {
            clean.push(rule);
        }
    }
    return clean;
}

export function formatFilterSummary(rule, schema = [], people = [], relationLabels = {}) {
    const field = schema.find((f) => f.id === rule?.field);
    if (!field) return '';
    const opLabel = OPERATOR_LABELS[rule.op] || rule.op;
    if (UNARY_FILTER_OPS.has(rule.op)) {
        return `${field.name} ${opLabel}`;
    }
    if (rule.op === 'in' || rule.op === 'not_in') {
        const list = Array.isArray(rule.value) ? rule.value : [rule.value].filter(Boolean);
        return `${field.name} ${opLabel} ${list.join(', ')}`;
    }
    if (field.type === 'boolean') {
        return `${field.name} ${opLabel} ${normalizeBooleanFilterValue(rule.value) ? 'Yes' : 'No'}`;
    }
    if (field.type === 'person') {
        const uid = Number(rule.value);
        const match = people.find((p) => Number(p.id) === uid);
        return `${field.name} ${opLabel} ${match?.name || (uid > 0 ? `User #${uid}` : '')}`;
    }
    if (field.type === 'relation') {
        const key = String(rule.value ?? '');
        const label = Object.hasOwn(relationLabels, key) ? relationLabels[key] : 'Unavailable record';
        return `${field.name} ${opLabel} ${label}`;
    }
    return `${field.name} ${opLabel} ${String(rule.value ?? '')}`;
}

export function updateSortRule(sortRules = [], index = 0, patch = {}) {
    const list = Array.isArray(sortRules) ? sortRules.map((rule) => ({ ...rule })) : [];
    const hasField = Object.hasOwn(patch, 'field');
    if (index < list.length) {
        if (hasField && !patch.field) {
            list.splice(index, 1);
            return list;
        }
        list[index] = {
            field: hasField ? patch.field : list[index].field,
            direction: Object.hasOwn(patch, 'direction') ? patch.direction : list[index].direction || 'asc',
        };
        return list;
    }
    if (hasField && patch.field) {
        list.push({ field: patch.field, direction: patch.direction || 'asc' });
    }
    return list;
}

export function mergePrimarySort(existingSort = [], nextSort = []) {
    if (!Array.isArray(nextSort) || nextSort.length !== 1) return nextSort;
    if (!Array.isArray(existingSort) || existingSort.length <= 1) return nextSort;
    if (existingSort[0]?.field === nextSort[0]?.field) {
        return [nextSort[0], ...existingSort.slice(1)];
    }
    return nextSort;
}

export function viewVisibilityOptions({ creating = false, canEditDb = false, saved = null, views = [], currentUserId = 0 } = {}) {
    if (creating) {
        return {
            canChooseShared: Boolean(canEditDb),
            canChoosePrivate: true,
            disabled: !canEditDb,
            help: canEditDb ? '' : 'Only database editors can create shared views.',
        };
    }
    const isPrivate = saved?.visibility === 'private';
    const isOwner = Number(saved?.ownerId) === Number(currentUserId) && Number(currentUserId) > 0;
    const sharedCount = (views || []).filter((v) => v && v.visibility !== 'private').length;
    const isLastShared = !isPrivate && sharedCount <= 1;
    const canChooseShared = !isPrivate || Boolean(canEditDb);
    const canChoosePrivate = isPrivate || (isOwner && !isLastShared);
    let help = '';
    if (!canChooseShared) help = 'Only database editors can share views.';
    else if (!canChoosePrivate) {
        help = isLastShared
            ? 'Keep at least one shared view on this database.'
            : 'Only the view owner can make a shared view private.';
    }
    return {
        canChooseShared,
        canChoosePrivate,
        disabled: !canChooseShared || !canChoosePrivate,
        help,
    };
}

export function canModifyPreset(preset, canEditDb = false, currentUserId = 0) {
    if (!preset) return false;
    if (preset.visibility === 'private') {
        return Number(preset.ownerId) === Number(currentUserId) && Number(currentUserId) > 0;
    }
    return Boolean(canEditDb);
}

export function presetVisibilityOptions({ creating = false, canEditDb = false, preset = null, currentUserId = 0 } = {}) {
    if (creating) {
        return {
            canChooseShared: Boolean(canEditDb),
            canChoosePrivate: true,
            disabled: !canEditDb,
            help: canEditDb ? '' : 'Only database editors can create shared quick filters.',
        };
    }
    const isPrivate = preset?.visibility === 'private';
    const isOwner = Number(preset?.ownerId) === Number(currentUserId) && Number(currentUserId) > 0;
    const canChooseShared = !isPrivate || Boolean(canEditDb);
    const canChoosePrivate = isPrivate || isOwner;
    let help = '';
    if (!canChooseShared) help = 'Only database editors can share quick filters.';
    else if (!canChoosePrivate) help = 'Only the preset owner can make a shared quick filter private.';
    return {
        canChooseShared,
        canChoosePrivate,
        disabled: !canChooseShared || !canChoosePrivate,
        help,
    };
}
