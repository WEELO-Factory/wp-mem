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

export function linkRelatedRecords({
    records,
    sourceRecordId,
    relationField,
    targetDatabaseId,
    targetRecordIds,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (!isNonEmptyString(sourceRecordId)) {
        return { ok: false, error: 'invalid_source_record_id' };
    }
    if (!isSafeFieldName(relationField)) {
        return { ok: false, error: 'invalid_relation_field' };
    }
    if (!isNonEmptyString(targetDatabaseId)) {
        return { ok: false, error: 'invalid_target_database_id' };
    }
    if (!Array.isArray(targetRecordIds)) {
        return { ok: false, error: 'invalid_target_record_ids' };
    }

    const byId = new Map();
    for (const record of records) {
        if (isPlainObject(record) && isNonEmptyString(record.id)) {
            byId.set(record.id, record);
        }
    }

    const sourceRecord = byId.get(sourceRecordId);
    if (!sourceRecord) {
        return { ok: false, error: 'source_record_not_found' };
    }
    if (!canAccessDatabaseRecord(sourceRecord, viewerId)) {
        return { ok: false, error: 'forbidden' };
    }

    const existingFieldVal = sourceRecord.fields?.[relationField];
    if (
        existingFieldVal !== undefined &&
        existingFieldVal !== null &&
        !Array.isArray(existingFieldVal)
    ) {
        return { ok: false, error: 'invalid_relation_field' };
    }

    for (const targetId of targetRecordIds) {
        if (!isNonEmptyString(targetId)) {
            return { ok: false, error: 'invalid_target_record' };
        }
        const target = byId.get(targetId);
        if (!target || target.databaseId !== targetDatabaseId) {
            return { ok: false, error: 'invalid_target_record' };
        }
        if (!canAccessDatabaseRecord(target, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const existingIds = Array.isArray(existingFieldVal) ? existingFieldVal : [];
    const mergedIds = dedupeIds([...existingIds, ...targetRecordIds]);

    const nextRecords = records.map((record) => {
        const copy = cloneValue(record);
        if (copy.id === sourceRecordId) {
            copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
            copy.fields[relationField] = mergedIds;
        }
        return copy;
    });

    return { ok: true, records: nextRecords };
}

export function resolveRelatedRecords({
    records,
    sourceRecordId,
    relationField,
    targetDatabaseId,
    viewerId,
} = /** @type {any} */ ({})) {
    if (
        !Array.isArray(records) ||
        !isNonEmptyString(sourceRecordId) ||
        !isNonEmptyString(relationField)
    ) {
        return [];
    }

    const byId = new Map();
    for (const record of records) {
        if (isPlainObject(record) && isNonEmptyString(record.id)) {
            byId.set(record.id, record);
        }
    }

    const sourceRecord = byId.get(sourceRecordId);
    if (!sourceRecord || !canAccessDatabaseRecord(sourceRecord, viewerId)) {
        return [];
    }

    const linkedIds = sourceRecord.fields?.[relationField];
    if (!Array.isArray(linkedIds)) {
        return [];
    }

    const resolved = [];
    for (const targetId of dedupeIds(linkedIds)) {
        const target = byId.get(targetId);
        if (!target) {
            continue;
        }
        if (isNonEmptyString(targetDatabaseId) && target.databaseId !== targetDatabaseId) {
            continue;
        }
        if (!canAccessDatabaseRecord(target, viewerId)) {
            continue;
        }
        resolved.push({
            id: target.id,
            databaseId: target.databaseId,
            title: typeof target.fields?.title === 'string' ? target.fields.title : '',
        });
    }

    return resolved;
}

export function unlinkRelatedRecords({
    records,
    sourceRecordId,
    relationField,
    targetRecordIds,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (!isNonEmptyString(sourceRecordId)) {
        return { ok: false, error: 'invalid_source_record_id' };
    }
    if (!isSafeFieldName(relationField)) {
        return { ok: false, error: 'invalid_relation_field' };
    }
    if (!Array.isArray(targetRecordIds)) {
        return { ok: false, error: 'invalid_target_record_ids' };
    }

    const sourceRecord = records.find((record) => record && record.id === sourceRecordId);
    if (!sourceRecord) {
        return { ok: false, error: 'source_record_not_found' };
    }
    if (!canAccessDatabaseRecord(sourceRecord, viewerId)) {
        return { ok: false, error: 'forbidden' };
    }

    const existingFieldVal = sourceRecord.fields?.[relationField];
    if (
        existingFieldVal !== undefined &&
        existingFieldVal !== null &&
        !Array.isArray(existingFieldVal)
    ) {
        return { ok: false, error: 'invalid_relation_field' };
    }

    const byId = new Map();
    for (const record of records) {
        if (isPlainObject(record) && isNonEmptyString(record.id)) {
            byId.set(record.id, record);
        }
    }

    for (const targetId of targetRecordIds) {
        const target = byId.get(targetId);
        if (target && !canAccessDatabaseRecord(target, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const removeSet = new Set(targetRecordIds);
    const existingIds = Array.isArray(existingFieldVal) ? existingFieldVal : [];
    const remainingIds = dedupeIds(existingIds.filter((id) => !removeSet.has(id)));

    const nextRecords = records.map((record) => {
        const copy = cloneValue(record);
        if (copy.id === sourceRecordId) {
            copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
            copy.fields[relationField] = remainingIds;
        }
        return copy;
    });

    return { ok: true, records: nextRecords };
}

export function updateRelatedRecords({
    records,
    sourceRecordId,
    relationField,
    targetDatabaseId,
    visibleTargetRecordIds,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (!isNonEmptyString(sourceRecordId)) {
        return { ok: false, error: 'invalid_source_record_id' };
    }
    if (!isSafeFieldName(relationField)) {
        return { ok: false, error: 'invalid_relation_field' };
    }
    if (!isNonEmptyString(targetDatabaseId)) {
        return { ok: false, error: 'invalid_target_database_id' };
    }
    if (!Array.isArray(visibleTargetRecordIds)) {
        return { ok: false, error: 'invalid_target_record_ids' };
    }

    const byId = new Map();
    for (const record of records) {
        if (isPlainObject(record) && isNonEmptyString(record.id)) {
            byId.set(record.id, record);
        }
    }

    const sourceRecord = byId.get(sourceRecordId);
    if (!sourceRecord) {
        return { ok: false, error: 'source_record_not_found' };
    }
    if (!canAccessDatabaseRecord(sourceRecord, viewerId)) {
        return { ok: false, error: 'forbidden' };
    }

    const existingFieldVal = sourceRecord.fields?.[relationField];
    if (
        existingFieldVal !== undefined &&
        existingFieldVal !== null &&
        !Array.isArray(existingFieldVal)
    ) {
        return { ok: false, error: 'invalid_relation_field' };
    }

    for (const targetId of visibleTargetRecordIds) {
        if (!isNonEmptyString(targetId)) {
            return { ok: false, error: 'invalid_target_record' };
        }
        const target = byId.get(targetId);
        if (!target || target.databaseId !== targetDatabaseId) {
            return { ok: false, error: 'invalid_target_record' };
        }
        if (!canAccessDatabaseRecord(target, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const submittedIds = dedupeIds(visibleTargetRecordIds);
    const submittedSet = new Set(submittedIds);
    const existingIds = Array.isArray(existingFieldVal) ? dedupeIds(existingFieldVal) : [];
    const preservedHidden = [];

    for (const existingId of existingIds) {
        if (submittedSet.has(existingId)) {
            continue;
        }
        const target = byId.get(existingId);
        if (target && target.databaseId === targetDatabaseId && !canAccessDatabaseRecord(target, viewerId)) {
            preservedHidden.push(existingId);
        }
    }

    const mergedIds = dedupeIds([...submittedIds, ...preservedHidden]);
    const nextRecords = records.map((record) => {
        const copy = cloneValue(record);
        if (copy.id === sourceRecordId) {
            copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
            copy.fields[relationField] = mergedIds;
        }
        return copy;
    });

    return { ok: true, records: nextRecords };
}
