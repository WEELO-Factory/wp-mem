import { canAccessDatabaseRecord, cloneValue, isSafeFieldName } from './49.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function dedupeIds(ids) {
    const seen = new Set();
    const result = [];
    for (const id of ids) {
        if (isNonEmptyString(id) && !seen.has(id)) {
            seen.add(id);
            result.push(id);
        }
    }
    return result;
}

export function syncReciprocalRelation({
    records,
    relation,
    recordId,
    field,
    nextLinkedIds,
    viewerId,
} = {}) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (
        !isPlainObject(relation) ||
        !isNonEmptyString(relation.sourceDatabaseId) ||
        !isSafeFieldName(relation.sourceField) ||
        !isNonEmptyString(relation.targetDatabaseId) ||
        !isSafeFieldName(relation.targetField)
    ) {
        return { ok: false, error: 'invalid_relation' };
    }
    if (!isNonEmptyString(recordId) || !isSafeFieldName(field)) {
        return { ok: false, error: 'invalid_record_reference' };
    }
    if (!Array.isArray(nextLinkedIds)) {
        return { ok: false, error: 'invalid_linked_ids' };
    }

    const byId = new Map();
    for (const record of records) {
        if (isPlainObject(record) && isNonEmptyString(record.id)) {
            byId.set(record.id, record);
        }
    }

    const activeRecord = byId.get(recordId);
    if (!activeRecord) {
        return { ok: false, error: 'record_not_found' };
    }

    let oppositeDatabaseId;
    let oppositeField;
    if (
        activeRecord.databaseId === relation.sourceDatabaseId &&
        field === relation.sourceField
    ) {
        oppositeDatabaseId = relation.targetDatabaseId;
        oppositeField = relation.targetField;
    } else if (
        activeRecord.databaseId === relation.targetDatabaseId &&
        field === relation.targetField
    ) {
        oppositeDatabaseId = relation.sourceDatabaseId;
        oppositeField = relation.sourceField;
    } else {
        return { ok: false, error: 'invalid_relation' };
    }

    if (!canAccessDatabaseRecord(activeRecord, viewerId)) {
        return { ok: false, error: 'forbidden' };
    }

    for (const rawId of nextLinkedIds) {
        if (!isNonEmptyString(rawId)) {
            return { ok: false, error: 'invalid_target_record' };
        }
        const target = byId.get(rawId);
        if (!target || target.databaseId !== oppositeDatabaseId) {
            return { ok: false, error: 'invalid_target_record' };
        }
        if (!canAccessDatabaseRecord(target, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const normalizedNextIds = dedupeIds(nextLinkedIds);
    const nextSet = new Set(normalizedNextIds);

    // Check permissions on any previously linked opposite records that would be modified.
    for (const record of records) {
        if (!isPlainObject(record) || record.databaseId !== oppositeDatabaseId) {
            continue;
        }
        if (record.id === recordId && field === oppositeField) {
            continue;
        }
        const oppositeLinks = record.fields?.[oppositeField];
        const currentlyPointsBack =
            Array.isArray(oppositeLinks) && oppositeLinks.includes(recordId);
        const shouldPointBack = nextSet.has(record.id);
        if (currentlyPointsBack !== shouldPointBack && !canAccessDatabaseRecord(record, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const nextRecords = records.map((record) => {
        const copy = cloneValue(record);

        if (copy.id === recordId) {
            copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
            copy.fields[field] = [...normalizedNextIds];
            if (oppositeDatabaseId !== copy.databaseId || oppositeField === field) {
                return copy;
            }
        }

        if (copy.databaseId === oppositeDatabaseId) {
            if (copy.id === recordId && oppositeField === field) {
                return copy;
            }
            const existingRaw = copy.fields?.[oppositeField];
            const existingLinks = Array.isArray(existingRaw) ? dedupeIds(existingRaw) : [];
            const hasBacklink = existingLinks.includes(recordId);
            const shouldHaveBacklink = nextSet.has(copy.id);

            if (shouldHaveBacklink) {
                copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
                copy.fields[oppositeField] = hasBacklink
                    ? existingLinks
                    : [...existingLinks, recordId];
            } else if (hasBacklink) {
                copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
                copy.fields[oppositeField] = existingLinks.filter((id) => id !== recordId);
            }
        }

        return copy;
    });

    return { ok: true, records: nextRecords };
}
