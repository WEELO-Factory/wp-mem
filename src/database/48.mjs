import { canEditDatabase, canViewRecord } from './40.mjs';
import { isValidDateString } from './41.mjs';

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Plots database records for a single calendar month using the selected date field
 * (never falling back to publication dates). Records without a valid date in that field
 * are excluded from day cells and listed in `undatedIds`.
 */
export function buildCalendarMonth({ dateField, year, month, records = [], viewerId } = /** @type {any} */ ({})) {
    if (typeof dateField !== 'string' || dateField.length === 0) {
        throw new TypeError('dateField must be a non-empty string.');
    }
    if (!Number.isInteger(year) || !Number.isInteger(month) || month < 1 || month > 12) {
        throw new RangeError('year must be an integer and month must be an integer between 1 and 12.');
    }

    const monthPrefix = `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-`;
    const grouped = new Map();
    const undatedIds = [];

    for (const record of Array.isArray(records) ? records : []) {
        if (!isPlainObject(record)) {
            continue;
        }
        if (!canViewRecord(record, viewerId)) {
            continue;
        }

        const rawDate = isPlainObject(record.fields) ? record.fields[dateField] : undefined;

        if (rawDate === null || rawDate === undefined || rawDate === '') {
            undatedIds.push(record.id);
            continue;
        }

        if (!isValidDateString(rawDate)) {
            undatedIds.push(record.id);
            continue;
        }

        if (!rawDate.startsWith(monthPrefix)) {
            continue;
        }

        if (!grouped.has(rawDate)) {
            grouped.set(rawDate, []);
        }
        grouped.get(rawDate).push({
            id: record.id,
            title: record.title,
            date: rawDate,
        });
    }

    const days = {};
    for (const dayKey of [...grouped.keys()].sort()) {
        days[dayKey] = grouped.get(dayKey);
    }

    return {
        year,
        month,
        dateField,
        days,
        undatedIds,
    };
}

/**
 * Reschedules a record's selected date field and refreshes the visible calendar month
 * while preserving publication dates and all other fields. Rejects impossible dates.
 */
export function rescheduleCalendarRecord({
    dateField,
    year,
    month,
    records = [],
    recordId,
    newDate,
    permissions,
    viewerId,
} = /** @type {any} */ ({})) {
    const clonedRecords = Array.isArray(records) ? structuredClone(records) : [];

    if (permissions !== undefined && !canEditDatabase({ permissions }, viewerId)) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            records: clonedRecords,
            calendar: buildCalendarMonth({ dateField, year, month, records: clonedRecords, viewerId }),
        };
    }

    if (newDate !== null && !isValidDateString(newDate)) {
        return {
            ok: false,
            code: 'INVALID_DATE',
            records: clonedRecords,
            calendar: buildCalendarMonth({ dateField, year, month, records: clonedRecords, viewerId }),
        };
    }

    const index = clonedRecords.findIndex((record) => record && record.id === recordId);
    if (index === -1) {
        return {
            ok: false,
            code: 'RECORD_NOT_FOUND',
            records: clonedRecords,
            calendar: buildCalendarMonth({ dateField, year, month, records: clonedRecords, viewerId }),
        };
    }

    if (!canViewRecord(clonedRecords[index], viewerId)) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            records: clonedRecords,
            calendar: buildCalendarMonth({ dateField, year, month, records: clonedRecords, viewerId }),
        };
    }

    const targetRecord = clonedRecords[index];
    clonedRecords[index] = {
        ...targetRecord,
        fields: {
            ...(isPlainObject(targetRecord.fields) ? targetRecord.fields : {}),
            [dateField]: newDate,
        },
    };

    return {
        ok: true,
        records: clonedRecords,
        calendar: buildCalendarMonth({ dateField, year, month, records: clonedRecords, viewerId }),
    };
}
