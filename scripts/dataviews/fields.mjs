// Property IDs have their own namespace so e.g. a user-defined "title" cannot
// overwrite the record title or one of the fields used for authorization.
export const propertyId = (id) => 'property_' + id;
const fromId = (id) => id.startsWith('property_') ? id.slice(9) : id;

const operators = {
    is: 'eq', isNot: 'neq', contains: 'contains', notContains: 'not_contains',
    isAny: 'in', greaterThan: 'gt', greaterThanOrEqual: 'gte',
    lessThan: 'lt', lessThanOrEqual: 'lte', on: 'on', before: 'before',
    after: 'after', beforeInc: 'on_or_before', afterInc: 'on_or_after',
};

const byType = {
    text: ['contains', 'notContains', 'is', 'isNot'],
    number: ['is', 'isNot', 'greaterThan', 'greaterThanOrEqual', 'lessThan', 'lessThanOrEqual'],
    status: ['is', 'isNot', 'isAny'],
    person: ['is', 'isNot'],
    date: ['on', 'before', 'after', 'beforeInc', 'afterInc'],
    boolean: ['is', 'isNot'],
};

export function describeProperty(property, people = []) {
    const { id, name, type, options = [] } = property;
    const field = {
        id: propertyId(id),
        label: name,
        type: ({ tags: 'array', relation: 'array', status: 'text', person: 'integer' })[type] || type,
        enableSorting: !['tags', 'relation'].includes(type),
        enableGlobalSearch: type === 'text',
        filterBy: byType[type] ? { operators: byType[type] } : false,
    };
    if (type === 'status' || type === 'tags') {
        field.elements = options.map((value) => ({ label: value, value }));
    }
    if (type === 'person') field.elements = people.map(({ id, name }) => ({ label: name, value: id }));
    return field;
}

export function asItem(record, schema) {
    const item = { id: record.id, title: record.title, record };
    for (const field of schema) {
        item[propertyId(field.id)] = Object.hasOwn(record.fields, field.id)
            ? record.fields[field.id] : field.default;
    }
    return item;
}

export function changedProperties(changes, schema) {
    return Object.fromEntries(schema.filter(({ id }) => Object.hasOwn(changes, propertyId(id)))
        .map(({ id }) => [id, changes[propertyId(id)]]));
}

export function viewQuery(view) {
    const filters = (view.filters || [])
        .filter((rule) => rule.operator in operators && rule.value != null && rule.value !== '')
        .map(({ field, operator, value }) => ({ field: fromId(field), op: operators[operator], value }));
    return {
        filters,
        sort: view.sort?.field ? [{ field: fromId(view.sort.field), direction: view.sort.direction }] : [],
        search: view.search || '',
        page: view.page || 1,
        perPage: Math.min(100, Math.max(1, view.perPage || 25)),
    };
}

function isValidCalendarDate(value) {
    if (typeof value !== 'string') return false;
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value.trim());
    if (!match) return false;
    const year = Number.parseInt(match[1], 10);
    const month = Number.parseInt(match[2], 10);
    const day = Number.parseInt(match[3], 10);
    if (month < 1 || month > 12 || day < 1 || day > 31) return false;
    const date = new Date(Date.UTC(year, month - 1, day));
    return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
}

export function normalizeTagTokens(tokens) {
    const raw = Array.isArray(tokens)
        ? tokens
        : typeof tokens === 'string'
          ? tokens.split(',')
          : [];
    const seen = new Set();
    const clean = [];
    for (const item of raw) {
        const value = typeof item === 'object' && item !== null && 'value' in item ? item.value : item;
        if (value == null) continue;
        const text = String(value).trim();
        if (!text || seen.has(text)) continue;
        seen.add(text);
        clean.push(text);
    }
    return clean;
}

export function validateTagsValue(value, allowedOptions = []) {
    const tags = normalizeTagTokens(value);
    const allowed = Array.isArray(allowedOptions)
        ? allowedOptions.map((option) => String(option).trim()).filter(Boolean)
        : [];
    if (!allowed.length) return { valid: true, invalid: [], message: '' };
    const allowedSet = new Set(allowed);
    const invalid = tags.filter((tag) => !allowedSet.has(tag));
    if (!invalid.length) return { valid: true, invalid: [], message: '' };
    const quoted = invalid.map((tag) => `"${tag}"`).join(', ');
    const choices = allowed.join(', ');
    const message =
        invalid.length === 1
            ? `Unlisted tag ${quoted} is not allowed. Remove it and choose from: ${choices}.`
            : `Unlisted tags ${quoted} are not allowed. Remove them and choose from: ${choices}.`;
    return { valid: false, invalid, message };
}

export function tagTokens(value, allowedOptions = []) {
    const tags = normalizeTagTokens(value);
    const allowed = Array.isArray(allowedOptions)
        ? allowedOptions.map((option) => String(option).trim()).filter(Boolean)
        : [];
    const allowedSet = new Set(allowed);
    return tags.map((tag) =>
        allowedSet.size && !allowedSet.has(tag)
            ? { value: tag, status: 'error', title: `Unlisted tag "${tag}" is not allowed.` }
            : { value: tag }
    );
}

export function validateRecordValues(schema = [], values = {}) {
    const errors = {};
    for (const field of schema) {
        if (!field?.id || !Object.hasOwn(values, field.id)) continue;
        const value = values[field.id];
        if (value === null || value === undefined || value === '') continue;
        switch (field.type) {
            case 'tags': {
                const checked = validateTagsValue(value, field.options);
                if (!checked.valid) errors[field.id] = checked.message;
                break;
            }
            case 'status': {
                if (typeof value !== 'string' && typeof value !== 'number') {
                    errors[field.id] = 'Select a valid status option.';
                    break;
                }
                const text = String(value).trim();
                const opts = Array.isArray(field.options) ? field.options : [];
                if (opts.length && !opts.includes(text)) {
                    errors[field.id] = `Invalid status "${text}". Choose from: ${opts.join(', ')}.`;
                }
                break;
            }
            case 'number': {
                if (typeof value === 'boolean' || !Number.isFinite(Number(value))) {
                    errors[field.id] = 'Enter a valid number.';
                }
                break;
            }
            case 'date': {
                if (!isValidCalendarDate(value)) {
                    errors[field.id] = 'Enter a valid calendar date (YYYY-MM-DD).';
                }
                break;
            }
            case 'person': {
                const raw = typeof value === 'object' && value !== null && 'id' in value ? value.id : value;
                if (typeof raw === 'boolean' || !/^\d+$/.test(String(raw).trim())) {
                    errors[field.id] = 'Select a valid person.';
                }
                break;
            }
            case 'boolean': {
                if (![true, false, 1, 0, 'true', 'false', '1', '0'].includes(value)) {
                    errors[field.id] = 'Choose true or false.';
                }
                break;
            }
            case 'relation': {
                const validRelation =
                    Array.isArray(value) &&
                    value.every((item) => {
                        const raw = typeof item === 'object' && item !== null && 'id' in item ? item.id : item;
                        return /^\d+$/.test(String(raw).trim()) && Number.parseInt(String(raw), 10) > 0;
                    });
                if (!validRelation) errors[field.id] = 'Relation must be a list of record IDs.';
                break;
            }
            default: {
                if (typeof value !== 'string' && typeof value !== 'number') {
                    errors[field.id] = 'Expected text value.';
                }
                break;
            }
        }
    }
    return { valid: Object.keys(errors).length === 0, errors };
}
