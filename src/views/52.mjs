import { canAccessDatabaseRecord, cloneValue, isSafeFieldName } from './49.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function getAvailableFieldSet(availableFields) {
    if (Array.isArray(availableFields)) {
        return new Set(availableFields.filter(isNonEmptyString));
    }
    if (isPlainObject(availableFields)) {
        return new Set(Object.keys(availableFields));
    }
    return null;
}

export function setViewVisibleFields({
    views,
    viewId,
    visibleFields,
    availableFields,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(views)) {
        return { ok: false, error: 'invalid_views' };
    }
    if (!isNonEmptyString(viewId)) {
        return { ok: false, error: 'invalid_view_id' };
    }
    if (!Array.isArray(visibleFields)) {
        return { ok: false, error: 'invalid_visible_fields' };
    }

    const viewIndex = views.findIndex((item) => item && item.id === viewId);
    if (viewIndex === -1) {
        return { ok: false, error: 'view_not_found' };
    }

    const targetView = views[viewIndex];
    if (
        targetView.shared === false &&
        isNonEmptyString(targetView.ownerId) &&
        viewerId !== undefined &&
        targetView.ownerId !== viewerId
    ) {
        return { ok: false, error: 'forbidden' };
    }

    const allowedSet = getAvailableFieldSet(availableFields);
    if (!allowedSet) {
        return { ok: false, error: 'invalid_available_fields' };
    }

    const normalizedFields = [];
    const seen = new Set();
    for (const field of visibleFields) {
        if (!isSafeFieldName(field) || !allowedSet.has(field)) {
            return { ok: false, error: 'unknown_field' };
        }
        if (!seen.has(field)) {
            seen.add(field);
            normalizedFields.push(field);
        }
    }

    const nextViews = views.map((item, idx) => {
        const copy = cloneValue(item);
        if (idx === viewIndex) {
            copy.visibleFields = normalizedFields;
        }
        return copy;
    });

    return { ok: true, views: nextViews };
}

export function projectViewRecords({ views, viewId, records, viewerId } = /** @type {any} */ ({})) {
    if (!Array.isArray(views) || !isNonEmptyString(viewId) || !Array.isArray(records)) {
        return [];
    }

    const view = views.find((item) => item && item.id === viewId);
    if (!view || !Array.isArray(view.visibleFields)) {
        return [];
    }

    if (
        view.shared === false &&
        isNonEmptyString(view.ownerId) &&
        viewerId !== undefined &&
        view.ownerId !== viewerId
    ) {
        return [];
    }

    const visibleFields = view.visibleFields.filter(isSafeFieldName);
    const projected = [];

    for (const record of records) {
        if (!isPlainObject(record) || !canAccessDatabaseRecord(record, viewerId)) {
            continue;
        }
        if (isNonEmptyString(view.databaseId) && record.databaseId !== view.databaseId) {
            continue;
        }
        const sourceFields = isPlainObject(record.fields) ? record.fields : {};
        const nextFields = {};
        for (const field of visibleFields) {
            if (Object.hasOwn(sourceFields, field)) {
                nextFields[field] = cloneValue(sourceFields[field]);
            }
        }
        projected.push({
            id: record.id,
            fields: nextFields,
        });
    }

    return projected;
}
