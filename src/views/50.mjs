import { canAccessDatabaseRecord, cloneValue, isSafeFieldName } from './49.mjs';

const FIELD_FILTER_OPERATORS = Object.freeze({
    date: Object.freeze(['before', 'onOrBefore', 'on', 'onOrAfter', 'after', 'isEmpty']),
    person: Object.freeze(['is', 'isNot', 'isCurrentUser', 'isEmpty']),
    number: Object.freeze(['eq', 'gt', 'gte', 'lt', 'lte', 'isEmpty']),
    status: Object.freeze(['is', 'isNot', 'isEmpty']),
    text: Object.freeze(['is', 'isNot', 'contains', 'notContains', 'startsWith', 'endsWith', 'isEmpty']),
    boolean: Object.freeze(['is', 'isEmpty']),
    relation: Object.freeze(['contains', 'notContains', 'isEmpty']),
});

const ALL_OPERATORS = new Set(Object.values(FIELD_FILTER_OPERATORS).flat());
const DATE_ONLY_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function isEmptyFieldValue(value) {
    if (value === null || value === undefined || value === '') {
        return true;
    }
    if (Array.isArray(value)) {
        return value.length === 0;
    }
    return false;
}

function parseDateValue(value) {
    if (value instanceof Date) {
        const ms = value.getTime();
        return Number.isFinite(ms) ? ms : null;
    }
    if (typeof value !== 'string') {
        return null;
    }
    const trimmed = value.trim();
    if (trimmed.length === 0) {
        return null;
    }
    const match = DATE_ONLY_PATTERN.exec(trimmed);
    if (match) {
        const year = Number(match[1]);
        const month = Number(match[2]);
        const day = Number(match[3]);
        const ms = Date.UTC(year, month - 1, day);
        const check = new Date(ms);
        if (
            check.getUTCFullYear() !== year ||
            check.getUTCMonth() !== month - 1 ||
            check.getUTCDate() !== day
        ) {
            return null;
        }
        return ms;
    }
    const parsed = Date.parse(trimmed);
    return Number.isFinite(parsed) ? parsed : null;
}

function getSchemaFieldType(schema, field) {
    if (!isPlainObject(schema) || !Object.hasOwn(schema, field)) {
        return null;
    }
    const entry = schema[field];
    if (typeof entry === 'string') {
        return entry;
    }
    if (isPlainObject(entry) && typeof entry.type === 'string') {
        return entry.type;
    }
    return null;
}

function inferFieldTypeFromOperator(operator) {
    if (['before', 'onOrBefore', 'on', 'onOrAfter', 'after'].includes(operator)) {
        return 'date';
    }
    if (['eq', 'gt', 'gte', 'lt', 'lte'].includes(operator)) {
        return 'number';
    }
    if (operator === 'isCurrentUser') {
        return 'person';
    }
    if (['contains', 'notContains', 'startsWith', 'endsWith'].includes(operator)) {
        return 'text';
    }
    return 'status';
}

export function validateFilterRules(filters, schema) {
    if (filters === null || filters === undefined) {
        return { ok: true, rules: [] };
    }
    if (!Array.isArray(filters)) {
        return { ok: false, error: 'invalid_filters' };
    }
    if (schema !== null && schema !== undefined && !isPlainObject(schema)) {
        return { ok: false, error: 'invalid_schema' };
    }

    const validated = [];
    for (const rule of filters) {
        if (!isPlainObject(rule) || !isSafeFieldName(rule.field) || !isNonEmptyString(rule.operator)) {
            return { ok: false, error: 'invalid_filter_rule' };
        }

        let fieldType;
        if (isPlainObject(schema)) {
            fieldType = getSchemaFieldType(schema, rule.field);
            if (!fieldType) {
                return { ok: false, error: 'unknown_field' };
            }
            const allowedOperators = FIELD_FILTER_OPERATORS[fieldType];
            if (!allowedOperators || !allowedOperators.includes(rule.operator)) {
                return { ok: false, error: 'invalid_operator' };
            }
        } else {
            if (!ALL_OPERATORS.has(rule.operator)) {
                return { ok: false, error: 'invalid_operator' };
            }
            fieldType = inferFieldTypeFromOperator(rule.operator);
        }

        if (rule.operator !== 'isEmpty' && rule.operator !== 'isCurrentUser') {
            if (fieldType === 'date') {
                if (parseDateValue(rule.value) === null) {
                    return { ok: false, error: 'invalid_value' };
                }
            } else if (fieldType === 'number') {
                if (typeof rule.value !== 'number' || !Number.isFinite(rule.value)) {
                    return { ok: false, error: 'invalid_value' };
                }
            } else if (fieldType === 'boolean') {
                if (typeof rule.value !== 'boolean') {
                    return { ok: false, error: 'invalid_value' };
                }
            } else if (rule.value === null || rule.value === undefined) {
                return { ok: false, error: 'invalid_value' };
            }
        }

        validated.push({ ...rule, fieldType });
    }

    return { ok: true, rules: validated };
}

function matchesRule(record, rule, viewerId, accessibleTargets) {
    const fieldValue = record.fields?.[rule.field];
    const { operator, value, fieldType } = rule;

    if (operator === 'isEmpty') {
        if (fieldType === 'number') {
            return (
                fieldValue === null ||
                fieldValue === undefined ||
                (typeof fieldValue === 'number' && Number.isNaN(fieldValue))
            );
        }
        if (fieldType === 'relation' && accessibleTargets) {
            const visibleLinks = (Array.isArray(fieldValue) ? fieldValue : []).filter((id) =>
                accessibleTargets.has(id),
            );
            return visibleLinks.length === 0;
        }
        return isEmptyFieldValue(fieldValue);
    }

    if (fieldType === 'date') {
        const rawRecordMs = parseDateValue(fieldValue);
        const targetMs = parseDateValue(value);
        if (rawRecordMs === null || targetMs === null) {
            return false;
        }
        const targetIsDateOnly =
            typeof value === 'string' && DATE_ONLY_PATTERN.test(value.trim());
        const recordMs = targetIsDateOnly
            ? Math.floor(rawRecordMs / 86_400_000) * 86_400_000
            : rawRecordMs;
        switch (operator) {
            case 'before':
                return recordMs < targetMs;
            case 'onOrBefore':
                return recordMs <= targetMs;
            case 'on':
                return recordMs === targetMs;
            case 'onOrAfter':
                return recordMs >= targetMs;
            case 'after':
                return recordMs > targetMs;
            default:
                return false;
        }
    }

    if (fieldType === 'number') {
        if (typeof fieldValue !== 'number' || !Number.isFinite(fieldValue)) {
            return false;
        }
        switch (operator) {
            case 'eq':
                return fieldValue === value;
            case 'gt':
                return fieldValue > value;
            case 'gte':
                return fieldValue >= value;
            case 'lt':
                return fieldValue < value;
            case 'lte':
                return fieldValue <= value;
            default:
                return false;
        }
    }

    if (fieldType === 'person') {
        if (operator === 'isCurrentUser') {
            if (!isNonEmptyString(viewerId) || isEmptyFieldValue(fieldValue)) {
                return false;
            }
            return Array.isArray(fieldValue)
                ? fieldValue.includes(viewerId)
                : fieldValue === viewerId;
        }
        if (operator === 'is') {
            if (isEmptyFieldValue(fieldValue)) {
                return false;
            }
            return Array.isArray(fieldValue) ? fieldValue.includes(value) : fieldValue === value;
        }
        if (operator === 'isNot') {
            if (isEmptyFieldValue(fieldValue)) {
                return true;
            }
            return Array.isArray(fieldValue) ? !fieldValue.includes(value) : fieldValue !== value;
        }
        return false;
    }

    if (fieldType === 'text') {
        if (operator === 'is') {
            return !isEmptyFieldValue(fieldValue) && String(fieldValue) === String(value);
        }
        if (operator === 'isNot') {
            return isEmptyFieldValue(fieldValue) || String(fieldValue) !== String(value);
        }
        if (typeof fieldValue !== 'string') {
            return operator === 'notContains';
        }
        const hay = fieldValue.toLowerCase();
        const needle = String(value).toLowerCase();
        switch (operator) {
            case 'contains':
                return hay.includes(needle);
            case 'notContains':
                return !hay.includes(needle);
            case 'startsWith':
                return hay.startsWith(needle);
            case 'endsWith':
                return hay.endsWith(needle);
            default:
                return false;
        }
    }

    if (fieldType === 'relation') {
        const rawLinked = Array.isArray(fieldValue) ? fieldValue : [];
        const linked = accessibleTargets
            ? rawLinked.filter((id) => accessibleTargets.has(id))
            : rawLinked;
        if (operator === 'contains') {
            if (accessibleTargets && !accessibleTargets.has(value)) {
                return false;
            }
            return linked.includes(value);
        }
        if (operator === 'notContains') {
            if (accessibleTargets && !accessibleTargets.has(value)) {
                return true;
            }
            return !linked.includes(value);
        }
        return false;
    }

    if (fieldType === 'boolean') {
        return operator === 'is' && fieldValue === value;
    }

    // Default / status
    if (operator === 'is') {
        if (Array.isArray(value)) {
            return !isEmptyFieldValue(fieldValue) && value.includes(fieldValue);
        }
        return !isEmptyFieldValue(fieldValue) && fieldValue === value;
    }
    if (operator === 'isNot') {
        if (Array.isArray(value)) {
            return !value.includes(fieldValue);
        }
        return fieldValue !== value;
    }
    return false;
}

export function listFieldFilterOperators({ fieldTypes } = /** @type {any} */ ({})) {
    const requested = Array.isArray(fieldTypes) ? fieldTypes : Object.keys(FIELD_FILTER_OPERATORS);
    const result = {};
    for (const type of requested) {
        if (typeof type === 'string') {
            const operators = FIELD_FILTER_OPERATORS[type];
            result[type] = operators ? [...operators] : [];
        }
    }
    return result;
}

export function filterDatabaseRecords({ schema, records, filters, viewerId, relatedRecords } = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }

    const validation = validateFilterRules(filters, schema);
    if (!validation.ok) {
        return validation;
    }

    const accessibleTargets = Array.isArray(relatedRecords)
        ? new Set(
              relatedRecords
                  .filter((target) => canAccessDatabaseRecord(target, viewerId))
                  .map((target) => target.id),
          )
        : null;

    const matched = records
        .filter((record) => {
            if (!canAccessDatabaseRecord(record, viewerId)) {
                return false;
            }
            return validation.rules.every((rule) =>
                matchesRule(record, rule, viewerId, accessibleTargets),
            );
        })
        .map((record) => cloneValue(record));

    return { ok: true, records: matched };
}
