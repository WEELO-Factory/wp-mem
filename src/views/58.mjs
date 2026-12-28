import {
    canAccessDatabaseRecord,
    cloneValue,
    isSafeFieldName,
    isValidSortConfig,
    sortDatabaseRecords,
} from './49.mjs';
import { filterDatabaseRecords } from './50.mjs';

const DEFAULT_PAGE_SIZE = 25;
const MAX_PAGE_SIZE = 200;

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

export function loadDatabaseViewPage({
    records,
    sort = null,
    filters = [],
    schema,
    databaseId,
    viewerId,
    visibleFields,
    offset = 0,
    pageSize = null,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (!isValidSortConfig(sort)) {
        return { ok: false, error: 'invalid_sort' };
    }

    const effectiveOffset = offset === null || offset === undefined ? 0 : offset;
    if (!Number.isInteger(effectiveOffset) || effectiveOffset < 0) {
        return { ok: false, error: 'invalid_offset' };
    }

    let effectivePageSize;
    if (pageSize === null || pageSize === undefined) {
        effectivePageSize = DEFAULT_PAGE_SIZE;
    } else if (Number.isInteger(pageSize) && pageSize > 0) {
        effectivePageSize = Math.min(pageSize, MAX_PAGE_SIZE);
    } else {
        return { ok: false, error: 'invalid_page_size' };
    }

    const scopedRecords = records.filter((record) => {
        if (!canAccessDatabaseRecord(record, viewerId)) {
            return false;
        }
        if (isNonEmptyString(databaseId) && record.databaseId !== databaseId) {
            return false;
        }
        return true;
    });

    const filtered = filterDatabaseRecords({
        schema,
        records: scopedRecords,
        filters,
        viewerId,
    });
    if (!filtered.ok) {
        return filtered;
    }

    const sorted = sortDatabaseRecords(filtered.records, sort);
    const totalCount = sorted.length;
    const rawPage = sorted.slice(effectiveOffset, effectiveOffset + effectivePageSize);

    const pageRecords = Array.isArray(visibleFields)
        ? rawPage.map((record) => {
              const sourceFields = isPlainObject(record.fields) ? record.fields : {};
              const nextFields = {};
              for (const field of visibleFields) {
                  if (isSafeFieldName(field) && Object.hasOwn(sourceFields, field)) {
                      nextFields[field] = cloneValue(sourceFields[field]);
                  }
              }
              return {
                  ...record,
                  fields: nextFields,
              };
          })
        : rawPage;

    const loadedCount = pageRecords.length;
    const hasMore = effectiveOffset + loadedCount < totalCount;
    const nextOffset = hasMore ? effectiveOffset + loadedCount : null;

    return {
        records: pageRecords,
        totalCount,
        loadedCount,
        offset: effectiveOffset,
        pageSize: effectivePageSize,
        nextOffset,
        hasMore,
    };
}
