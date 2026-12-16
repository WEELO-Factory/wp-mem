import { parseCsvRows } from './70.mjs';

const SUPPORTED_COLUMN_TYPES = new Set(['text', 'number', 'date', 'boolean']);
const STRICT_NUMBER_RE = /^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/;
const ISO_DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;

function convertCellValue(rawValue, expectedType) {
    if (rawValue === undefined || rawValue === null || rawValue === '') {
        return { ok: true, value: null };
    }

    if (expectedType === 'text') {
        return { ok: true, value: rawValue };
    }

    const trimmed = rawValue.trim();
    if (trimmed === '') {
        return { ok: true, value: null };
    }

    if (expectedType === 'number') {
        if (!STRICT_NUMBER_RE.test(trimmed)) {
            return { ok: false, value: null };
        }
        const parsed = Number(trimmed);
        if (!Number.isFinite(parsed)) {
            return { ok: false, value: null };
        }
        return { ok: true, value: parsed };
    }

    if (expectedType === 'date') {
        const match = ISO_DATE_RE.exec(trimmed);
        if (!match) {
            return { ok: false, value: null };
        }
        const year = Number(match[1]);
        const month = Number(match[2]);
        const day = Number(match[3]);
        if (month < 1 || month > 12 || day < 1 || day > 31) {
            return { ok: false, value: null };
        }
        const date = new Date(Date.UTC(year, month - 1, day));
        if (
            date.getUTCFullYear() !== year ||
            date.getUTCMonth() !== month - 1 ||
            date.getUTCDate() !== day
        ) {
            return { ok: false, value: null };
        }
        return { ok: true, value: trimmed };
    }

    if (expectedType === 'boolean') {
        const lower = trimmed.toLowerCase();
        if (lower === 'true') {
            return { ok: true, value: true };
        }
        if (lower === 'false') {
            return { ok: true, value: false };
        }
        return { ok: false, value: null };
    }

    return { ok: false, value: null };
}

/**
 * Import CSV text into a typed database schema and validated records.
 * Rows with cell conversion errors are excluded from records and reported by 1-based CSV row and column.
 */
export function importCsvDatabase(input) {
    const dbName = typeof input?.name === 'string' && input.name.trim() ? input.name.trim() : 'Untitled Database';
    const columnTypes =
        input?.columnTypes && typeof input.columnTypes === 'object' ? input.columnTypes : {};

    const parsed = parseCsvRows(input?.csv ?? '');
    if (parsed.error) {
        return {
            name: dbName,
            schema: [],
            records: [],
            errors: [{ row: 1, column: null, expectedType: 'csv', value: parsed.error }],
        };
    }

    if (parsed.rows.length === 0) {
        return {
            name: dbName,
            schema: [],
            records: [],
            errors: [],
        };
    }

    const headers = parsed.rows[0];
    const schema = [];
    const errors = [];

    for (const header of headers) {
        const requestedType = columnTypes[header] ?? 'text';
        if (!SUPPORTED_COLUMN_TYPES.has(requestedType)) {
            errors.push({
                row: 1,
                column: header,
                expectedType: 'text|number|date|boolean',
                value: String(requestedType),
            });
            schema.push({ name: header, type: 'text' });
        } else {
            schema.push({ name: header, type: requestedType });
        }
    }

    const records = [];

    for (let rowIndex = 1; rowIndex < parsed.rows.length; rowIndex += 1) {
        const rawRow = parsed.rows[rowIndex];
        const csvRowNumber = rowIndex + 1;
        const values = {};
        let rowHasError = false;

        for (let colIndex = 0; colIndex < schema.length; colIndex += 1) {
            const { name: columnName, type: expectedType } = schema[colIndex];
            const rawCell = colIndex < rawRow.length ? rawRow[colIndex] : '';
            const converted = convertCellValue(rawCell, expectedType);

            if (!converted.ok) {
                rowHasError = true;
                errors.push({
                    row: csvRowNumber,
                    column: columnName,
                    expectedType,
                    value: rawCell,
                });
            } else {
                values[columnName] = converted.value;
            }
        }

        if (rawRow.length > schema.length) {
            rowHasError = true;
            errors.push({
                row: csvRowNumber,
                column: null,
                expectedType: 'column_count',
                value: String(rawRow.length),
            });
        }

        if (!rowHasError) {
            records.push({
                row: csvRowNumber,
                values,
            });
        }
    }

    return {
        name: dbName,
        schema,
        records,
        errors,
    };
}
