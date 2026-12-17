/**
 * WordPress workspace database management module (#85, #4, #40–58).
 *
 * State and query helpers for the WordPress components in databases.jsx.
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
    is_empty: 'is empty',
    is_not_empty: 'is not empty',
};

export const FIELD_TYPES = ['text', 'number', 'date', 'boolean', 'person', 'status', 'tags', 'relation'];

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
