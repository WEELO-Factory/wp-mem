/**
 * WordPress workspace import, export, and recovery module (#87).
 *
 * Pure exports are Node-safe (no top-level DOM/window reads).
 */

export const MAX_TEXT_BYTES = 2 * 1024 * 1024;
export const MAX_ZIP_BYTES = 20 * 1024 * 1024;
export const CSV_FIELD_TYPES = ['text', 'number', 'date', 'boolean'];

const IMPORT_EXTENSION_MAP = Object.freeze({
	zip: 'zip',
	md: 'markdown',
	markdown: 'markdown',
	txt: 'text',
	text: 'text',
	csv: 'csv',
});

/**
 * Determine available download formats for the current workspace surface.
 *
 * @param {{ kind?: string, canRead?: boolean }} input
 * @returns {string[]}
 */
export function availableDownloads(input) {
	if (!input || input.canRead !== true) {
		return [];
	}

	const kind = typeof input.kind === 'string' ? input.kind.trim().toLowerCase() : '';
	if (kind === 'page' || kind === 'document') {
		return ['markdown', 'html'];
	}
	if (kind === 'view' || kind === 'database') {
		return ['csv'];
	}
	return [];
}

/**
 * Determine the importer kind for a filename, or null when unsupported.
 *
 * @param {{ filename?: string }} input
 * @returns {'zip' | 'markdown' | 'text' | 'csv' | null}
 */
export function importKind(input) {
	const raw = input && typeof input.filename === 'string' ? input.filename.trim() : '';
	if (!raw || raw.includes('\0')) {
		return null;
	}

	const basename = raw.replace(/^.*[/\\]/, '');
	const lastDot = basename.lastIndexOf('.');
	if (lastDot <= 0 || lastDot === basename.length - 1) {
		return null;
	}

	const ext = basename.slice(lastDot + 1).toLowerCase();
	return Object.hasOwn(IMPORT_EXTENSION_MAP, ext)
		? IMPORT_EXTENSION_MAP[ext]
		: null;
}

/**
 * Parse UTF-8 CSV text using RFC 4180 rules (quoted commas, embedded newlines, escaped quotes).
 *
 * @param {string} text
 * @param {number} [maxSampleRows=10]
 * @returns {{ headers: string[], rows: Record<string, string>[], sampleRows: Record<string, string>[], totalRows: number, inferredTypes: Record<string, string>, error?: string }}
 */
export function parseCsvPreview(text, maxSampleRows = 10) {
	const source = typeof text === 'string' ? text.replace(/^\uFEFF/, '') : '';
	const rawRows = [];
	let row = [];
	let field = '';
	let inQuotes = false;

	for (let i = 0; i < source.length; i++) {
		const ch = source[i];
		if (inQuotes) {
			if (ch === '"') {
				if (i + 1 < source.length && source[i + 1] === '"') {
					field += '"';
					i++;
				} else {
					inQuotes = false;
				}
			} else {
				field += ch;
			}
			continue;
		}

		if (ch === '"' && field === '') {
			inQuotes = true;
			continue;
		}
		if (ch === ',') {
			row.push(field);
			field = '';
			continue;
		}
		if (ch === '\r' || ch === '\n') {
			row.push(field);
			field = '';
			rawRows.push(row);
			row = [];
			if (ch === '\r' && i + 1 < source.length && source[i + 1] === '\n') {
				i++;
			}
			continue;
		}
		field += ch;
	}

	if (inQuotes) {
		return {
			headers: [],
			rows: [],
			sampleRows: [],
			totalRows: 0,
			inferredTypes: {},
			error: 'CSV contains an unclosed quoted field.',
		};
	}

	if (field !== '' || row.length > 0) {
		row.push(field);
		rawRows.push(row);
	}

	while (rawRows.length > 0 && rawRows[rawRows.length - 1].length === 1 && rawRows[rawRows.length - 1][0] === '') {
		rawRows.pop();
	}

	if (rawRows.length === 0) {
		return {
			headers: [],
			rows: [],
			sampleRows: [],
			totalRows: 0,
			inferredTypes: {},
			error: 'CSV file has no header row.',
		};
	}

	const headerRow = rawRows.shift();
	const seen = new Set();
	const headers = headerRow.map((rawHeader, idx) => {
		let name = String(rawHeader ?? '').trim() || `Column ${idx + 1}`;
		const base = name;
		let suffix = 2;
		while (seen.has(name.toLowerCase())) {
			name = `${base} ${suffix}`;
			suffix++;
		}
		seen.add(name.toLowerCase());
		return name;
	});

	const rows = rawRows.map((cells) => {
		const record = {};
		for (let c = 0; c < headers.length; c++) {
			record[headers[c]] = c < cells.length ? cells[c] : '';
		}
		return record;
	});

	const inferredTypes = inferCsvColumnTypes(headers, rows);

	return {
		headers,
		rows,
		sampleRows: rows.slice(0, Math.max(0, maxSampleRows)),
		totalRows: rows.length,
		inferredTypes,
	};
}

/**
 * Validate a single calendar date string in YYYY-MM-DD format.
 *
 * @param {string} value
 * @returns {boolean}
 */
function isValidCalendarDate(value) {
	const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
	if (!match) {
		return false;
	}
	const year = Number(match[1]);
	const month = Number(match[2]);
	const day = Number(match[3]);
	if (month < 1 || month > 12 || day < 1 || day > 31) {
		return false;
	}
	const dt = new Date(Date.UTC(year, month - 1, day));
	return dt.getUTCFullYear() === year && dt.getUTCMonth() === month - 1 && dt.getUTCDate() === day;
}

/**
 * Infer column types from parsed CSV rows.
 *
 * @param {string[]} headers
 * @param {Record<string, string>[]} rows
 * @returns {Record<string, 'text' | 'number' | 'date' | 'boolean'>}
 */
export function inferCsvColumnTypes(headers, rows) {
	const result = {};
	const sampleLimit = Math.min(rows.length, 50);

	for (const header of headers) {
		let nonEmpty = 0;
		let allDate = true;
		let allBool = true;
		let allNumber = true;

		for (let i = 0; i < sampleLimit; i++) {
			const val = String(rows[i]?.[header] ?? '').trim();
			if (!val) {
				continue;
			}
			nonEmpty++;
			if (!isValidCalendarDate(val)) {
				allDate = false;
			}
			const lower = val.toLowerCase();
			if (lower !== 'true' && lower !== 'false' && lower !== 'yes' && lower !== 'no') {
				allBool = false;
			}
			if (!/^-?(?:\d+\.?\d*|\.\d+)$/.test(val)) {
				allNumber = false;
			}
		}

		if (nonEmpty === 0) {
			result[header] = 'text';
		} else if (allDate) {
			result[header] = 'date';
		} else if (allBool) {
			result[header] = 'boolean';
		} else if (allNumber) {
			result[header] = 'number';
		} else {
			result[header] = 'text';
		}
	}

	return result;
}

/**
 * Validate parsed CSV rows against a user-selected column type mapping.
 *
 * @param {string[]} headers
 * @param {Record<string, string>[]} rows
 * @param {Record<string, string>} columnTypes
 * @returns {Array<{ row: number, column: string, value: string, expectedType: string, message: string }>}
 */
export function validateCsvCells(headers, rows, columnTypes) {
	const errors = [];

	for (let r = 0; r < rows.length; r++) {
		const rowNum = r + 2;
		for (const col of headers) {
			const raw = String(rows[r]?.[col] ?? '');
			const trimmed = raw.trim();
			if (trimmed === '') {
				continue;
			}
			const type = columnTypes[col] || 'text';
			if (type === 'number' && !/^-?(?:\d+\.?\d*|\.\d+)$/.test(trimmed)) {
				errors.push({
					row: rowNum,
					column: col,
					value: raw,
					expectedType: 'number',
					message: 'Value is not a valid number.',
				});
			} else if (type === 'date' && !isValidCalendarDate(trimmed)) {
				errors.push({
					row: rowNum,
					column: col,
					value: raw,
					expectedType: 'date',
					message: 'Value is not a valid YYYY-MM-DD date.',
				});
			} else if (type === 'boolean') {
				const lower = trimmed.toLowerCase();
				if (!['true', 'false', 'yes', 'no', '1', '0'].includes(lower)) {
					errors.push({
						row: rowNum,
						column: col,
						value: raw,
						expectedType: 'boolean',
						message: 'Value must be true, false, yes, no, 1, or 0.',
					});
				}
			}
		}
	}

	return errors;
}

/**
 * Identify valid CSV values whose literal text formatting will change under a selected target type
 * (e.g. leading zeros or trailing decimals mapped to number, yes/no/1/0 mapped to boolean).
 *
 * @param {string[]} headers
 * @param {Record<string, string>[]} rows
 * @param {Record<string, string>} columnTypes
 * @returns {Array<{ row: number, column: string, value: string, expectedType: string, code: string, message: string }>}
 */
export function collectCsvPreservationWarnings(headers, rows, columnTypes) {
	const warnings = [];

	for (let r = 0; r < rows.length; r++) {
		const rowNum = r + 2;
		for (const col of headers) {
			const raw = String(rows[r]?.[col] ?? '');
			const trimmed = raw.trim();
			if (trimmed === '') {
				continue;
			}
			const type = columnTypes[col] || 'text';
			if (type === 'number' && /^-?(?:\d+\.?\d*|\.\d+)$/.test(trimmed)) {
				const num = Number(trimmed);
				const normalized = String(num);
				if (
					/^-?0\d/.test(trimmed) ||
					/\.\d*0$/.test(trimmed) ||
					/^-?\./.test(trimmed) ||
					/\.$/.test(trimmed) ||
					normalized !== trimmed
				) {
					warnings.push({
						row: rowNum,
						column: col,
						value: raw,
						expectedType: 'number',
						code: 'value_not_preserved',
						message: `Value "${trimmed}" will be stored as ${normalized} under number. Choose text to preserve exact formatting.`,
					});
				}
			} else if (type === 'boolean') {
				const lower = trimmed.toLowerCase();
				if (['true', 'false', 'yes', 'no', '1', '0'].includes(lower) && trimmed !== 'true' && trimmed !== 'false') {
					const normalized = ['true', 'yes', '1'].includes(lower) ? 'true' : 'false';
					warnings.push({
						row: rowNum,
						column: col,
						value: raw,
						expectedType: 'boolean',
						code: 'value_not_preserved',
						message: `Value "${trimmed}" will be stored as ${normalized} under boolean. Choose text to keep literal text.`,
					});
				}
			}
		}
	}

	return warnings;
}

/**
 * Format records as RFC 4180 UTF-8 CSV.
 *
 * @param {{ columns?: string[], records?: Array<{ title?: string, fields?: Record<string, unknown> }> }} input
 * @returns {string}
 */
export function formatCsvExport(input) {
	const columns = Array.isArray(input?.columns) ? input.columns : [];
	const records = Array.isArray(input?.records) ? input.records : [];

	const escapeCell = (value) => {
		const str = value === null || value === undefined ? '' : String(value);
		return /[,"\r\n]/.test(str) ? `"${str.replace(/"/g, '""')}"` : str;
	};

	const lines = [columns.map(escapeCell).join(',')];
	for (const rec of records) {
		const fields = rec?.fields && typeof rec.fields === 'object' ? rec.fields : {};
		const row = columns.map((col) => {
			if (Object.hasOwn(fields, col)) {
				return escapeCell(fields[col]);
			}
			if (col.toLowerCase() === 'title') {
				return escapeCell(rec?.title ?? '');
			}
			return '';
		});
		lines.push(row.join(','));
	}

	return `${lines.join('\n')}\n`;
}

/**
 * Format byte sizes into a readable string.
 *
 * @param {number} bytes
 * @returns {string}
 */
export function formatByteSize(bytes) {
	const value = Number(bytes) || 0;
	if (value < 1024) {
		return `${value} B`;
	}
	if (value < 1024 * 1024) {
		return `${(value / 1024).toFixed(1)} KB`;
	}
	return `${(value / (1024 * 1024)).toFixed(1)} MB`;
}

const PREVIEW_URL_ORIGIN = 'https://wp-mem.invalid';
const PREVIEW_URL_BASE = `${PREVIEW_URL_ORIGIN}/workspace/import/`;

/**
 * Validate a link or image URL for import preview rendering (#551).
 *
 * Rejects protocol-relative URLs (`//...`), backslash-authority forms (`/\...`,
 * `\/...`, `\\...`, `\...`), ASCII control characters, malformed `http:`/`https:`
 * URLs, and unsafe schemes.
 *
 * @param {string|null|undefined} rawValue
 * @param {{ allowMailto?: boolean, allowHash?: boolean }} [options]
 * @returns {boolean}
 */
export function isSafePreviewUrl(rawValue, options = {}) {
	const { allowMailto = false, allowHash = false } = options || {};
	const value = String(rawValue || '').trim();
	if (!value) {
		return false;
	}
	// biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII control characters in preview URLs
	if (/[\u0000-\u001F\u007F]/.test(value)) {
		return false;
	}
	if (value.startsWith('\\') || /^[/\\]{2}/.test(value)) {
		return false;
	}
	if (allowHash && value.startsWith('#')) {
		return true;
	}
	if (value.startsWith('/')) {
		try {
			const resolved = new URL(value, PREVIEW_URL_BASE);
			return resolved.origin === PREVIEW_URL_ORIGIN;
		} catch {
			return false;
		}
	}
	const lower = value.toLowerCase();
	if (lower.startsWith('http:') || lower.startsWith('https:')) {
		if (!/^https?:\/\/[^/\\]/i.test(value)) {
			return false;
		}
		try {
			const parsed = new URL(value);
			return (
				(parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
				Boolean(parsed.hostname)
			);
		} catch {
			return false;
		}
	}
	if (allowMailto && lower.startsWith('mailto:')) {
		try {
			return new URL(value).protocol === 'mailto:';
		} catch {
			return false;
		}
	}
	return false;
}

// ---------------------------------------------------------------------------
export function sanitizePreviewFragment(html) {
	const frag = document.createDocumentFragment();
	if (!html || typeof DOMParser === 'undefined') {
		return frag;
	}

	const parser = new DOMParser();
	const parsed = parser.parseFromString(`<div>${html}</div>`, 'text/html');
	const allowedTags = new Set([
		'P', 'BR', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6',
		'UL', 'OL', 'LI', 'STRONG', 'B', 'EM', 'I', 'S', 'DEL', 'CODE',
		'PRE', 'BLOCKQUOTE', 'HR', 'A', 'IMG', 'FIGURE', 'FIGCAPTION', 'SPAN', 'DIV',
		'TABLE', 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TH', 'TD', 'INPUT',
	]);

	const walk = (sourceNode) => {
		const out = document.createDocumentFragment();
		for (const child of Array.from(sourceNode.childNodes)) {
			if (child.nodeType === 3) {
				out.appendChild(document.createTextNode(child.nodeValue || ''));
				continue;
			}
			if (child.nodeType !== 1) {
				continue;
			}
			const tag = child.tagName.toUpperCase();
			if (!allowedTags.has(tag)) {
				if (tag !== 'SCRIPT' && tag !== 'STYLE' && tag !== 'IFRAME' && tag !== 'OBJECT' && tag !== 'EMBED') {
					out.appendChild(walk(child));
				}
				continue;
			}
			if (tag === 'INPUT') {
				if ((child.getAttribute('type') || '').toLowerCase() !== 'checkbox') {
					continue;
				}
				const checkbox = document.createElement('input');
				checkbox.setAttribute('type', 'checkbox');
				checkbox.setAttribute('disabled', 'disabled');
				if (child.hasAttribute('checked')) {
					checkbox.setAttribute('checked', 'checked');
				}
				out.appendChild(checkbox);
				continue;
			}
			const clean = document.createElement(tag.toLowerCase());
			if (tag === 'A') {
				const href = (child.getAttribute('href') || '').trim();
				if (isSafePreviewUrl(href, { allowMailto: true, allowHash: true })) {
					clean.setAttribute('href', href);
					clean.setAttribute('rel', 'noopener noreferrer');
					clean.setAttribute('target', '_blank');
				}
			} else if (tag === 'IMG') {
				const src = (child.getAttribute('src') || '').trim();
				if (isSafePreviewUrl(src, { allowMailto: false, allowHash: false })) {
					clean.setAttribute('src', src);
				}
				clean.setAttribute('alt', child.getAttribute('alt') || '');
			} else if (tag === 'TH' || tag === 'TD') {
				const align = (child.getAttribute('data-align') || '').toLowerCase();
				if (align === 'left' || align === 'center' || align === 'right') {
					clean.setAttribute('data-align', align);
				}
			}
			clean.appendChild(walk(child));
			out.appendChild(clean);
		}
		return out;
	};

	const wrapper = parsed.body.firstElementChild;
	if (wrapper) {
		frag.appendChild(walk(wrapper));
	}
	return frag;
}

export function triggerFileDownload(filename, mimeType, content) {
	const blob = new Blob([content], { type: mimeType || 'text/plain; charset=utf-8' });
	const url = URL.createObjectURL(blob);
	const link = document.createElement('a');
	link.href = url;
	link.download = filename;
	link.style.display = 'none';
	document.body.appendChild(link);
	link.click();
	link.remove();
	setTimeout(() => URL.revokeObjectURL(url), 1000);
}
