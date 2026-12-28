const VALID_LAYOUTS = new Set(['table', 'board', 'list', 'gallery', 'grid', 'calendar', 'timeline']);
const VALID_DIRECTIONS = new Set(['asc', 'desc']);
const UNSAFE_KEYS = new Set(['__proto__', 'prototype', 'constructor']);

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

export function isSafeFieldName(value) {
    return isNonEmptyString(value) && !UNSAFE_KEYS.has(value);
}

export function cloneValue(value) {
    if (value === null || typeof value !== 'object') {
        return value;
    }
    return structuredClone(value);
}

export function canAccessDatabaseRecord(record, viewerId) {
    if (!isPlainObject(record)) {
        return false;
    }
    const allowed = record.allowedViewerIds;
    if (allowed === null || allowed === undefined) {
        return true;
    }
    if (!Array.isArray(allowed)) {
        return false;
    }
    if (!isNonEmptyString(viewerId)) {
        return false;
    }
    return allowed.includes(viewerId);
}

function isValidSortRule(rule) {
    return (
        isPlainObject(rule) &&
        isSafeFieldName(rule.field) &&
        VALID_DIRECTIONS.has(rule.direction)
    );
}

function normalizeSortRules(sort) {
    if (sort === null || sort === undefined) {
        return [];
    }
    if (Array.isArray(sort)) {
        return sort;
    }
    return [sort];
}

export function isValidSortConfig(sort) {
    if (sort === null || sort === undefined) {
        return true;
    }
    if (Array.isArray(sort)) {
        return sort.every(isValidSortRule);
    }
    return isValidSortRule(sort);
}

function isEmptySortValue(value) {
    return value === null || value === undefined || value === '';
}

function compareDefinedValues(a, b) {
    if (typeof a === 'number' && typeof b === 'number') {
        if (Number.isNaN(a) && Number.isNaN(b)) {
            return 0;
        }
        if (Number.isNaN(a)) {
            return 1;
        }
        if (Number.isNaN(b)) {
            return -1;
        }
        return a - b;
    }
    if (typeof a === 'boolean' && typeof b === 'boolean') {
        return Number(a) - Number(b);
    }
    const strA = String(a);
    const strB = String(b);
    if (strA < strB) {
        return -1;
    }
    if (strA > strB) {
        return 1;
    }
    return 0;
}

export function sortDatabaseRecords(records, sort) {
    const rules = normalizeSortRules(sort);
    const cloned = records.map((record) => cloneValue(record));
    if (rules.length === 0) {
        return cloned;
    }

    return cloned.sort((left, right) => {
        for (const rule of rules) {
            const leftVal = left.fields?.[rule.field];
            const rightVal = right.fields?.[rule.field];
            const leftEmpty = isEmptySortValue(leftVal);
            const rightEmpty = isEmptySortValue(rightVal);

            if (leftEmpty && rightEmpty) {
                continue;
            }
            if (leftEmpty) {
                return 1;
            }
            if (rightEmpty) {
                return -1;
            }

            const cmp = compareDefinedValues(leftVal, rightVal);
            if (cmp !== 0) {
                return rule.direction === 'desc' ? -cmp : cmp;
            }
        }

        const leftId = left.id ?? '';
        const rightId = right.id ?? '';
        return compareDefinedValues(leftId, rightId);
    });
}

function canAccessView(view, viewerId) {
    if (view.shared === true) {
        return true;
    }
    return isNonEmptyString(viewerId) && view.ownerId === viewerId;
}

export function saveDatabaseView({ views, view, viewerId } = /** @type {any} */ ({})) {
    if (!Array.isArray(views)) {
        return { ok: false, error: 'invalid_views' };
    }
    if (
        !isPlainObject(view) ||
        !isNonEmptyString(view.id) ||
        !isNonEmptyString(view.databaseId) ||
        !isNonEmptyString(view.name)
    ) {
        return { ok: false, error: 'invalid_view' };
    }
    if (!VALID_LAYOUTS.has(view.layout)) {
        return { ok: false, error: 'invalid_layout' };
    }
    if (!isValidSortConfig(view.sort)) {
        return { ok: false, error: 'invalid_sort' };
    }
    if (
        view.groupBy !== null &&
        view.groupBy !== undefined &&
        !isSafeFieldName(view.groupBy)
    ) {
        return { ok: false, error: 'invalid_group_by' };
    }
    if (view.shared !== undefined && typeof view.shared !== 'boolean') {
        return { ok: false, error: 'invalid_visibility' };
    }

    const existingIndex = views.findIndex((item) => item && item.id === view.id);
    if (existingIndex !== -1) {
        const existing = views[existingIndex];
        if (!canAccessView(existing, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
        if (existing.databaseId && existing.databaseId !== view.databaseId) {
            return { ok: false, error: 'database_mismatch' };
        }
        const isNonOwner =
            isNonEmptyString(existing.ownerId) &&
            isNonEmptyString(viewerId) &&
            existing.ownerId !== viewerId;
        if (isNonOwner) {
            if (isNonEmptyString(view.ownerId) && view.ownerId !== existing.ownerId) {
                return { ok: false, error: 'forbidden' };
            }
            if (existing.shared === true && view.shared === false) {
                return { ok: false, error: 'forbidden' };
            }
        }
        const nextView = cloneValue(view);
        if (existing.ownerId && !nextView.ownerId) {
            nextView.ownerId = existing.ownerId;
        }
        const nextViews = views.map((item, idx) =>
            idx === existingIndex ? nextView : cloneValue(item),
        );
        return { ok: true, views: nextViews };
    }

    const ownerId = isNonEmptyString(view.ownerId)
        ? view.ownerId
        : isNonEmptyString(viewerId)
          ? viewerId
          : null;
    if (!ownerId) {
        return { ok: false, error: 'invalid_owner' };
    }
    if (view.shared === false && isNonEmptyString(viewerId) && ownerId !== viewerId) {
        return { ok: false, error: 'forbidden' };
    }

    const nextView = cloneValue({
        ...view,
        shared: Boolean(view.shared),
        ownerId,
    });
    const nextViews = [...views.map((item) => cloneValue(item)), nextView];
    return { ok: true, views: nextViews };
}

function formatGroupKeyLabel(key, people) {
    if (isEmptySortValue(key)) {
        return 'Unassigned';
    }
    if (people) {
        if (Array.isArray(people)) {
            const match = people.find((person) => person && String(person.id) === String(key));
            if (match?.name) {
                return match.name;
            }
        } else if (isPlainObject(people) && Object.hasOwn(people, String(key))) {
            return String(people[String(key)]);
        }
    }
    return String(key);
}

export function renderDatabaseView({ views, viewId, records, viewerId, people } = /** @type {any} */ ({})) {
    if (!Array.isArray(views)) {
        return { ok: false, error: 'invalid_views' };
    }
    if (!isNonEmptyString(viewId)) {
        return { ok: false, error: 'invalid_view_id' };
    }
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }

    const view = views.find((item) => item && item.id === viewId);
    if (!view) {
        return { ok: false, error: 'view_not_found' };
    }
    if (!canAccessView(view, viewerId)) {
        return { ok: false, error: 'forbidden' };
    }
    if (!isValidSortConfig(view.sort)) {
        return { ok: false, error: 'invalid_sort' };
    }

    const accessibleRecords = records.filter((record) => {
        if (!canAccessDatabaseRecord(record, viewerId)) {
            return false;
        }
        if (isNonEmptyString(view.databaseId) && record.databaseId !== view.databaseId) {
            return false;
        }
        return true;
    });

    const grouped = new Map();
    const groupBy = isNonEmptyString(view.groupBy) ? view.groupBy : null;

    if (groupBy === null) {
        const sorted = sortDatabaseRecords(accessibleRecords, view.sort);
        const groups = sorted.length > 0 ? [{ key: null, records: sorted }] : [];
        return {
            ok: true,
            view: {
                id: view.id,
                name: view.name,
                layout: view.layout,
                sort: cloneValue(view.sort ?? null),
                groupBy: null,
            },
            groups,
        };
    }

    for (const record of accessibleRecords) {
        const rawKey = record.fields?.[groupBy];
        const key = rawKey === undefined ? null : rawKey;
        if (!grouped.has(key)) {
            grouped.set(key, []);
        }
        grouped.get(key).push(record);
    }

    const sortedKeys = Array.from(grouped.keys()).sort((a, b) => {
        const aEmpty = isEmptySortValue(a);
        const bEmpty = isEmptySortValue(b);
        if (aEmpty && bEmpty) {
            return 0;
        }
        if (aEmpty) {
            return 1;
        }
        if (bEmpty) {
            return -1;
        }
        return compareDefinedValues(a, b);
    });

    const groups = sortedKeys.map((key) => ({
        key,
        ...(people !== undefined ? { label: formatGroupKeyLabel(key, people) } : {}),
        records: sortDatabaseRecords(grouped.get(key), view.sort),
    }));

    return {
        ok: true,
        view: {
            id: view.id,
            name: view.name,
            layout: view.layout,
            sort: cloneValue(view.sort ?? null),
            groupBy,
        },
        groups,
    };
}
