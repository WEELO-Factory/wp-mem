/**
 * WordPress workspace import, export, and recovery module (#87).
 *
 * Pure exports are Node-safe (no top-level DOM/window reads).
 * Browser UI mounts inside #wm-tools, #wm-context-actions, and #wm-panels.
 */

const MAX_TEXT_BYTES = 2 * 1024 * 1024;
const MAX_ZIP_BYTES = 20 * 1024 * 1024;
const CSV_FIELD_TYPES = ['text', 'number', 'date', 'boolean'];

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
	return Object.prototype.hasOwnProperty.call(IMPORT_EXTENSION_MAP, ext)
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
			if (Object.prototype.hasOwnProperty.call(fields, col)) {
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

// ---------------------------------------------------------------------------
// DOM & SVG helpers (only invoked inside mount() in a browser environment)
// ---------------------------------------------------------------------------

function el(tag, attrs = {}, children = []) {
	const node = document.createElement(tag);
	for (const [key, val] of Object.entries(attrs)) {
		if (val === undefined || val === null || val === false) {
			continue;
		}
		if (key === 'className') {
			node.className = String(val);
		} else if (key === 'text') {
			node.textContent = String(val);
		} else if (key === 'dataset' && typeof val === 'object') {
			for (const [dk, dv] of Object.entries(val)) {
				if (dv !== undefined && dv !== null) {
					node.dataset[dk] = String(dv);
				}
			}
		} else if (key.startsWith('on') && typeof val === 'function') {
			node.addEventListener(key.slice(2).toLowerCase(), val);
		} else if (val === true) {
			node.setAttribute(key, '');
		} else {
			node.setAttribute(key, String(val));
		}
	}
	const list = Array.isArray(children) ? children : [children];
	for (const child of list) {
		if (child === null || child === undefined || child === false) {
			continue;
		}
		node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
	}
	return node;
}

function makeIcon(name) {
	const ns = 'http://www.w3.org/2000/svg';
	const svg = document.createElementNS(ns, 'svg');
	svg.setAttribute('viewBox', '0 0 16 16');
	svg.setAttribute('width', '16');
	svg.setAttribute('height', '16');
	svg.setAttribute('fill', 'none');
	svg.setAttribute('stroke', 'currentColor');
	svg.setAttribute('stroke-width', '1.5');
	svg.setAttribute('stroke-linecap', 'round');
	svg.setAttribute('stroke-linejoin', 'round');
	svg.setAttribute('aria-hidden', 'true');
	svg.setAttribute('class', 'wm-transfer-icon');

	const paths = {
		upload: ['M8 10V3', 'M5.25 5.75L8 3l2.75 2.75', 'M3 11.5v1a1.5 1.5 0 0 0 1.5 1.5h7a1.5 1.5 0 0 0 1.5-1.5v-1'],
		download: ['M8 3v7', 'M5.25 7.25L8 10l2.75-2.75', 'M3 11.5v1a1.5 1.5 0 0 0 1.5 1.5h7a1.5 1.5 0 0 0 1.5-1.5v-1'],
		trash: ['M3 4.5h10', 'M6 4.5V3.25A1.25 1.25 0 0 1 7.25 2h1.5A1.25 1.25 0 0 1 10 3.25V4.5', 'M4.5 4.5l.6 8.2a1.25 1.25 0 0 0 1.25 1.15h3.3a1.25 1.25 0 0 0 1.25-1.15l.6-8.2'],
		history: ['M3.2 8a4.8 4.8 0 1 0 1.2-3.2', 'M3 2.75v2.5h2.5', 'M8 5.25V8l2 1.25'],
		close: ['M4 4l8 8', 'M12 4l-8 8'],
		chevron: ['M4.5 6.25L8 9.75l3.5-3.5'],
		alert: ['M8 2.5L14 13H2L8 2.5z', 'M8 6.5v3', 'M8 11.25h.01'],
		file: ['M4.5 2.25h4.75L12.5 5.5v8.25a.75.75 0 0 1-.75.75h-7.25a.75.75 0 0 1-.75-.75V3a.75.75 0 0 1 .75-.75z', 'M9 2.25V5.5h3.5'],
		restore: ['M4 6.5A4.5 4.5 0 1 1 4.5 11', 'M3.5 3.75v3h3'],
	};

	for (const d of paths[name] || paths.file) {
		const path = document.createElementNS(ns, 'path');
		path.setAttribute('d', d);
		svg.appendChild(path);
	}

	return svg;
}

/**
 * Safely sanitize an HTML fragment returned by server preview before mounting in DOM.
 *
 * @param {string} html
 * @returns {DocumentFragment}
 */
function sanitizePreviewFragment(html) {
	const frag = document.createDocumentFragment();
	if (!html || typeof DOMParser === 'undefined') {
		return frag;
	}

	const parser = new DOMParser();
	const parsed = parser.parseFromString(`<div>${html}</div>`, 'text/html');
	const allowedTags = new Set([
		'P', 'BR', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6',
		'UL', 'OL', 'LI', 'STRONG', 'B', 'EM', 'I', 'CODE',
		'PRE', 'BLOCKQUOTE', 'HR', 'A', 'IMG', 'FIGURE', 'FIGCAPTION', 'SPAN', 'DIV',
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
			const clean = document.createElement(tag.toLowerCase());
			if (tag === 'A') {
				const href = (child.getAttribute('href') || '').trim();
				if (/^(https?:|mailto:|\/|#)/i.test(href)) {
					clean.setAttribute('href', href);
					clean.setAttribute('rel', 'noopener noreferrer');
					clean.setAttribute('target', '_blank');
				}
			} else if (tag === 'IMG') {
				const src = (child.getAttribute('src') || '').trim();
				if (/^(https?:|\/)/i.test(src)) {
					clean.setAttribute('src', src);
				}
				clean.setAttribute('alt', child.getAttribute('alt') || '');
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

function triggerFileDownload(filename, mimeType, content) {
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

function formatDateTime(isoString) {
	if (!isoString) {
		return '';
	}
	const date = new Date(isoString);
	if (Number.isNaN(date.getTime())) {
		return isoString;
	}
	try {
		return new Intl.DateTimeFormat(undefined, {
			dateStyle: 'medium',
			timeStyle: 'short',
		}).format(date);
	} catch {
		return date.toISOString().slice(0, 16).replace('T', ' ');
	}
}

function extractErrorMessage(err, fallback) {
	if (!err) {
		return fallback;
	}
	if (typeof err === 'string' && err.trim()) {
		return err.trim();
	}
	if (typeof err.message === 'string' && err.message.trim()) {
		return err.message.trim();
	}
	if (err.data && typeof err.data.message === 'string' && err.data.message.trim()) {
		return err.data.message.trim();
	}
	return fallback;
}

/**
 * Send multipart/form-data to a wp-mem/v1 REST endpoint using WP REST nonce authentication.
 *
 * @param {object} app
 * @param {string} path
 * @param {FormData} formData
 */
async function postMultipart(app, path, formData) {
	const restRoot = (app?.config?.restRoot || '/wp-json/').replace(/\/?$/, '/');
	const normalizedPath = path.replace(/^\/+/, '');
	const url = `${restRoot}wp-mem/v1/${normalizedPath}`;
	const headers = {};
	if (app?.config?.nonce) {
		headers['X-WP-Nonce'] = app.config.nonce;
	}

	const response = await fetch(url, {
		method: 'POST',
		credentials: 'same-origin',
		headers,
		body: formData,
	});

	let payload = null;
	try {
		payload = await response.json();
	} catch {
		payload = null;
	}

	if (!response.ok) {
		const message = payload?.message || `Request failed (${response.status}).`;
		const error = new Error(message);
		error.status = response.status;
		error.code = payload?.code || 'request_failed';
		error.data = payload;
		throw error;
	}

	return payload;
}

/**
 * Mount the workspace import, export, and recovery UI (#87).
 *
 * @param {object} app
 * @returns {() => void}
 */
export function mount(app) {
	if (!app || !app.root || typeof document === 'undefined') {
		return () => {};
	}

	const root = app.root;
	if (root.querySelector('#wm-transfer-tools')) {
		return () => {};
	}

	const state = {
		route: app.route || { view: 'home', id: 0 },
		page: null, // { id, title, canRead, canEdit }
		database: null, // { id, title, viewTitle, canRead, records, columns }
		menuOpen: false,
		activeDialog: null,
		lastOpener: null,
	};

	const disposers = [];

	// 1. Mount sidebar tools in #wm-tools
	const toolsContainer = root.querySelector('#wm-tools');
	if (toolsContainer) {
		const toolsGroup = el('div', { id: 'wm-transfer-tools', className: 'wm-transfer-tools' });

		if (app.config?.canCreate !== false) {
			const importBtn = el(
				'button',
				{
					id: 'wm-transfer-import-btn',
					type: 'button',
					className: 'wm-row wm-transfer-tool-btn',
					dataset: { wmAction: 'transfer-import' },
				},
				[makeIcon('upload'), el('span', { text: 'Import' })]
			);
			toolsGroup.appendChild(importBtn);
		}

		const trashBtn = el(
			'button',
			{
				id: 'wm-transfer-trash-btn',
				type: 'button',
				className: 'wm-row wm-transfer-tool-btn',
				dataset: { wmAction: 'transfer-trash' },
			},
			[makeIcon('trash'), el('span', { text: 'Trash' })]
		);
		toolsGroup.appendChild(trashBtn);

		toolsContainer.appendChild(toolsGroup);
	}

	// 2. Mount contextual export & recovery menu in #wm-context-actions
	const contextHost = root.querySelector('#wm-context-actions');
	let contextWrap = null;
	let menuTrigger = null;
	let menuList = null;

	if (contextHost) {
		menuTrigger = el(
			'button',
			{
				id: 'wm-transfer-menu-trigger',
				type: 'button',
				className: 'wm-button wm-transfer-trigger',
				'aria-haspopup': 'menu',
				'aria-expanded': 'false',
				'aria-controls': 'wm-transfer-menu',
				onClick: (e) => {
					e.stopPropagation();
					setMenuOpen(!state.menuOpen);
				},
			},
			[makeIcon('download'), el('span', { className: 'wm-transfer-trigger-label', text: 'Export' }), makeIcon('chevron')]
		);

		menuList = el('div', {
			id: 'wm-transfer-menu',
			className: 'wm-transfer-menu',
			role: 'menu',
			hidden: true,
		});

		contextWrap = el(
			'div',
			{
				id: 'wm-transfer-context',
				className: 'wm-transfer-context',
				hidden: true,
			},
			[menuTrigger, menuList]
		);

		contextHost.appendChild(contextWrap);
	}

	// 3. Mount dialog host inside #wm-panels
	const panelsHost = root.querySelector('#wm-panels') || root;
	const dialogHost = el('div', { id: 'wm-transfer-dialog-host', className: 'wm-transfer-dialog-host' });
	panelsHost.appendChild(dialogHost);

	function setMenuOpen(open) {
		if (!menuTrigger || !menuList) {
			return;
		}
		state.menuOpen = Boolean(open);
		menuTrigger.setAttribute('aria-expanded', state.menuOpen ? 'true' : 'false');
		menuList.hidden = !state.menuOpen;
		if (state.menuOpen) {
			const firstItem = menuList.querySelector('[role="menuitem"]:not([disabled])');
			if (firstItem) {
				firstItem.focus();
			}
		}
	}

	function closeMenu(returnFocus = false) {
		if (!state.menuOpen) {
			return;
		}
		setMenuOpen(false);
		if (returnFocus && menuTrigger) {
			menuTrigger.focus();
		}
	}

	const onDocClick = (event) => {
		if (state.menuOpen && contextWrap && !contextWrap.contains(event.target)) {
			closeMenu(false);
		}
	};

	const onDocKeydown = (event) => {
		if (event.key === 'Escape') {
			if (state.activeDialog) {
				event.preventDefault();
				closeDialog();
				return;
			}
			if (state.menuOpen) {
				event.preventDefault();
				closeMenu(true);
				return;
			}
		}

		if (state.menuOpen && menuList && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
			const items = Array.from(menuList.querySelectorAll('[role="menuitem"]:not([disabled])'));
			if (items.length === 0) {
				return;
			}
			event.preventDefault();
			const idx = items.indexOf(document.activeElement);
			const next = event.key === 'ArrowDown'
				? items[(idx + 1 + items.length) % items.length]
				: items[(idx - 1 + items.length) % items.length];
			next.focus();
		}
	};

	document.addEventListener('click', onDocClick);
	document.addEventListener('keydown', onDocKeydown);
	disposers.push(() => document.removeEventListener('click', onDocClick));
	disposers.push(() => document.removeEventListener('keydown', onDocKeydown));

	function renderContextMenu() {
		if (!contextWrap || !menuList || !menuTrigger) {
			return;
		}

		closeMenu(false);
		menuList.textContent = '';

		const view = state.route?.view || '';
		const isPageView = (view === 'read' || view === 'edit') && state.page && state.page.id > 0;
		const isDbView = view === 'database' && state.database && state.database.id > 0;

		if (isPageView) {
			const downloads = availableDownloads({ kind: 'page', canRead: Boolean(state.page.canRead) });
			const hasRecovery = Boolean(state.page.canEdit);

			if (downloads.length === 0 && !hasRecovery) {
				contextWrap.hidden = true;
				return;
			}

			const labelEl = menuTrigger.querySelector('.wm-transfer-trigger-label');
			if (labelEl) {
				labelEl.textContent = hasRecovery ? 'Export & history' : 'Export';
			}

			if (downloads.includes('markdown')) {
				menuList.appendChild(
					el(
						'button',
						{
							type: 'button',
							role: 'menuitem',
							className: 'wm-transfer-menuitem',
							onClick: () => {
								closeMenu(false);
								exportPage(state.page.id, 'markdown');
							},
						},
						[makeIcon('download'), el('span', { text: 'Download Markdown (.md)' })]
					)
				);
			}

			if (downloads.includes('html')) {
				menuList.appendChild(
					el(
						'button',
						{
							type: 'button',
							role: 'menuitem',
							className: 'wm-transfer-menuitem',
							onClick: () => {
								closeMenu(false);
								exportPage(state.page.id, 'html');
							},
						},
						[makeIcon('file'), el('span', { text: 'Download HTML (.html)' })]
					)
				);
			}

			if (hasRecovery) {
				if (downloads.length > 0) {
					menuList.appendChild(el('div', { className: 'wm-transfer-divider', role: 'separator' }));
				}

				menuList.appendChild(
					el(
						'button',
						{
							type: 'button',
							role: 'menuitem',
							className: 'wm-transfer-menuitem',
							onClick: () => {
								closeMenu(false);
								openRevisionsDialog(state.page.id, state.page.title, menuTrigger);
							},
						},
						[makeIcon('history'), el('span', { text: 'Version history' })]
					)
				);

				menuList.appendChild(
					el(
						'button',
						{
							type: 'button',
							role: 'menuitem',
							className: 'wm-transfer-menuitem wm-transfer-menuitem-danger',
							onClick: () => {
								closeMenu(false);
								openTrashConfirmDialog(state.page.id, state.page.title, menuTrigger);
							},
						},
						[makeIcon('trash'), el('span', { text: 'Move to trash' })]
					)
				);
			}

			contextWrap.hidden = false;
			return;
		}

		if (isDbView) {
			const downloads = availableDownloads({ kind: 'view', canRead: Boolean(state.database.canRead) });
			if (downloads.length === 0) {
				contextWrap.hidden = true;
				return;
			}

			const labelEl = menuTrigger.querySelector('.wm-transfer-trigger-label');
			if (labelEl) {
				labelEl.textContent = 'Export CSV';
			}

			if (downloads.includes('csv')) {
				menuList.appendChild(
					el(
						'button',
						{
							type: 'button',
							role: 'menuitem',
							className: 'wm-transfer-menuitem',
							onClick: () => {
								closeMenu(false);
								exportDatabaseCsv(state.database, true);
							},
						},
						[makeIcon('download'), el('span', { text: 'Download current view (.csv)' })]
					)
				);

				menuList.appendChild(
					el(
						'button',
						{
							type: 'button',
							role: 'menuitem',
							className: 'wm-transfer-menuitem',
							onClick: () => {
								closeMenu(false);
								exportDatabaseCsv(state.database, false);
							},
						},
						[makeIcon('file'), el('span', { text: 'Download full database (.csv)' })]
					)
				);
			}

			contextWrap.hidden = false;
			return;
		}

		contextWrap.hidden = true;
	}

	// -----------------------------------------------------------------------
	// Dialog lifecycle management
	// -----------------------------------------------------------------------

	function closeDialog() {
		if (!state.activeDialog) {
			return;
		}
		dialogHost.textContent = '';
		state.activeDialog = null;
		const opener = state.lastOpener;
		state.lastOpener = null;
		if (opener && typeof opener.focus === 'function' && document.contains(opener)) {
			opener.focus();
		}
	}

	function openDialog({ id, title, wide = false, opener = null, buildBody }) {
		closeDialog();
		state.lastOpener = opener || document.activeElement;

		const titleId = `${id}-title`;
		const backdrop = el('div', {
			className: 'wm-transfer-backdrop',
			onClick: (e) => {
				if (e.target === backdrop) {
					closeDialog();
				}
			},
		});

		const dialog = el('div', {
			id,
			className: `wm-transfer-dialog${wide ? ' wm-transfer-dialog-wide' : ''}`,
			role: 'dialog',
			'aria-modal': 'true',
			'aria-labelledby': titleId,
		});

		const closeBtn = el(
			'button',
			{
				type: 'button',
				className: 'wm-transfer-icon-btn',
				'aria-label': 'Close dialog',
				onClick: () => closeDialog(),
			},
			[makeIcon('close')]
		);

		const header = el('div', { className: 'wm-transfer-dialog-header' }, [
			el('h2', { id: titleId, className: 'wm-transfer-dialog-title', text: title }),
			closeBtn,
		]);

		const body = el('div', { className: 'wm-transfer-dialog-body' });
		dialog.appendChild(header);
		dialog.appendChild(body);
		backdrop.appendChild(dialog);
		dialogHost.appendChild(backdrop);

		state.activeDialog = dialog;
		buildBody(body);

		const focusTarget = dialog.querySelector('input, select, button:not(.wm-transfer-icon-btn), [tabindex="0"]') || closeBtn;
		if (focusTarget) {
			focusTarget.focus();
		}
	}

	// -----------------------------------------------------------------------
	// Contextual Exports (Markdown, HTML, Filtered/Full CSV)
	// -----------------------------------------------------------------------

	async function exportPage(pageId, format) {
		try {
			app.notice(`Preparing ${format.toUpperCase()} download...`, 'info');
			const data = await app.api(`/transfer/export/page/${pageId}?format=${encodeURIComponent(format)}`);
			if (!data || typeof data.content !== 'string' || !data.filename) {
				throw new Error('The export response was empty.');
			}
			triggerFileDownload(data.filename, data.mimeType, data.content);
			app.notice(`Downloaded ${data.filename}.`, 'info');
		} catch (err) {
			app.notice(extractErrorMessage(err, 'Could not export this page.'), 'error');
		}
	}

	async function exportDatabaseCsv(database, filteredOnly) {
		try {
			app.notice('Preparing CSV download...', 'info');
			const params = new URLSearchParams();
			if (filteredOnly) {
				if (!database.query?.viewId) throw new Error('Open a saved view before exporting.');
				params.set('query', JSON.stringify(database.query));
			}

			const query = params.toString();
			const endpoint = `/transfer/export/database/${database.id}${query ? `?${query}` : ''}`;
			const data = await app.api(endpoint);
			if (!data || typeof data.content !== 'string' || !data.filename) {
				throw new Error('The CSV export response was empty.');
			}
			triggerFileDownload(data.filename, data.mimeType || 'text/csv; charset=utf-8', data.content);
			const rowLabel = data.rowCount === 1 ? '1 record' : `${data.rowCount ?? 0} records`;
			app.notice(`Downloaded ${data.filename} (${rowLabel}).`, 'info');
		} catch (err) {
			app.notice(extractErrorMessage(err, 'Could not export this database as CSV.'), 'error');
		}
	}

	// -----------------------------------------------------------------------
	// Import Dialog (Notion ZIP, Markdown, Plain text, CSV with preview & mapping)
	// -----------------------------------------------------------------------

	function openImportDialog(opener) {
		if (app.config?.canCreate === false) {
			app.notice('You do not have permission to import pages into this workspace.', 'error');
			return;
		}

		openDialog({
			id: 'wm-transfer-import-dialog',
			title: 'Import into workspace',
			wide: true,
			opener,
			buildBody: (body) => {
				const importState = {
					file: null,
					kind: null,
					textContent: '',
					preview: null,
					csvParsed: null,
					columnTypes: {},
					title: '',
					busy: false,
				};

				const errorBanner = el('div', { className: 'wm-transfer-alert wm-transfer-alert-error', role: 'alert', hidden: true });
				const previewRegion = el('div', { className: 'wm-transfer-preview-region' });
				const reportRegion = el('div', { className: 'wm-transfer-report-region', hidden: true });

				const fileInput = el('input', {
					id: 'wm-transfer-file-input',
					type: 'file',
					className: 'wm-transfer-file-input',
					accept: '.zip,.md,.markdown,.txt,.text,.csv',
				});

				const dropzoneLabel = el('span', {
					className: 'wm-transfer-drop-title',
					text: 'Choose a Notion ZIP, Markdown, plain text, or CSV file',
				});
				const dropzoneMeta = el('span', {
					className: 'wm-transfer-drop-meta',
					text: 'Supported: .zip (up to 20 MB), .md, .txt, .csv (up to 2 MB)',
				});

				const dropzone = el(
					'label',
					{
						className: 'wm-transfer-dropzone',
						for: 'wm-transfer-file-input',
					},
					[makeIcon('upload'), dropzoneLabel, dropzoneMeta, fileInput]
				);

				const cancelBtn = el('button', {
					type: 'button',
					className: 'wm-transfer-btn',
					text: 'Cancel',
					onClick: () => closeDialog(),
				});

				const submitBtn = el('button', {
					type: 'button',
					className: 'wm-transfer-btn wm-transfer-btn-primary',
					text: 'Import',
					disabled: true,
				});

				const footer = el('div', { className: 'wm-transfer-dialog-footer' }, [cancelBtn, submitBtn]);

				function setError(message) {
					if (!message) {
						errorBanner.hidden = true;
						errorBanner.textContent = '';
						return;
					}
					errorBanner.textContent = message;
					errorBanner.hidden = false;
				}

				function updateSubmitState() {
					submitBtn.disabled = importState.busy || !importState.file || !importState.kind || !importState.preview;
				}

				async function handleFileSelection(file) {
					setError('');
					reportRegion.hidden = true;
					reportRegion.textContent = '';
					previewRegion.textContent = '';
					importState.file = null;
					importState.kind = null;
					importState.textContent = '';
					importState.preview = null;
					importState.csvParsed = null;
					importState.columnTypes = {};
					importState.title = '';

					if (!file) {
						updateSubmitState();
						return;
					}

					const kind = importKind({ filename: file.name });
					if (!kind) {
						setError(`Unsupported file "${file.name}". Choose a .zip, .md, .txt, or .csv file.`);
						updateSubmitState();
						return;
					}

					const maxBytes = kind === 'zip' ? MAX_ZIP_BYTES : MAX_TEXT_BYTES;
					if (file.size <= 0) {
						setError('The selected file is empty.');
						updateSubmitState();
						return;
					}
					if (file.size > maxBytes) {
						setError(`"${file.name}" (${formatByteSize(file.size)}) exceeds the ${formatByteSize(maxBytes)} import limit.`);
						updateSubmitState();
						return;
					}

					importState.file = file;
					importState.kind = kind;
					dropzoneLabel.textContent = file.name;
					dropzoneMeta.textContent = `${kind.toUpperCase()} · ${formatByteSize(file.size)}`;
					importState.busy = true;
					updateSubmitState();

					previewRegion.appendChild(el('p', { className: 'wm-transfer-muted', text: 'Inspecting file preview...' }));

					try {
						if (kind === 'zip') {
							const formData = new FormData();
							formData.append('file', file, file.name);
							const preview = await postMultipart(app, '/transfer/preview', formData);
							importState.preview = preview;
							renderZipPreview(preview);
						} else {
							const text = await file.text();
							if (text.includes('\0')) {
								throw new Error('Binary content cannot be imported as a text document.');
							}
							importState.textContent = text;

							if (kind === 'csv') {
								const parsed = parseCsvPreview(text, 10);
								if (parsed.error) {
									throw new Error(parsed.error);
								}
								importState.csvParsed = parsed;
								importState.columnTypes = { ...parsed.inferredTypes };
								const preview = await app.api('/transfer/preview', {
									method: 'POST',
									data: { filename: file.name, content: text },
								});
								importState.preview = preview;
								importState.title = preview.title || file.name.replace(/\.[^.]+$/, '');
								if (preview.inferredTypes) {
									importState.columnTypes = { ...preview.inferredTypes };
								}
								renderCsvPreview(preview, parsed);
							} else {
								const preview = await app.api('/transfer/preview', {
									method: 'POST',
									data: { filename: file.name, content: text },
								});
								importState.preview = preview;
								importState.title = preview.title || file.name.replace(/\.[^.]+$/, '');
								renderDocumentPreview(preview);
							}
						}
					} catch (err) {
						importState.preview = null;
						previewRegion.textContent = '';
						setError(extractErrorMessage(err, 'Could not inspect the selected file.'));
					} finally {
						importState.busy = false;
						updateSubmitState();
					}
				}

				function renderDocumentPreview(preview) {
					previewRegion.textContent = '';

					const titleInput = el('input', {
						id: 'wm-transfer-doc-title',
						type: 'text',
						className: 'wm-transfer-input',
						value: importState.title,
						onInput: (e) => {
							importState.title = e.target.value;
						},
					});

					const meta = el('div', { className: 'wm-transfer-meta-row' }, [
						el('span', { className: 'wm-transfer-badge', text: preview.kind === 'markdown' ? 'Markdown' : 'Plain text' }),
						el('span', { className: 'wm-transfer-muted', text: `${preview.blockCount ?? 0} editable blocks` }),
					]);

					const field = el('div', { className: 'wm-transfer-field' }, [
						el('label', { for: 'wm-transfer-doc-title', className: 'wm-transfer-label', text: 'Page title' }),
						titleInput,
					]);

					const previewBox = el('div', { className: 'wm-transfer-doc-preview' });
					previewBox.appendChild(sanitizePreviewFragment(preview.previewHtml || ''));

					previewRegion.appendChild(meta);
					previewRegion.appendChild(field);
					previewRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Preview' }));
					previewRegion.appendChild(previewBox);
					submitBtn.textContent = 'Import page';
				}

				function renderCsvPreview(preview, parsed) {
					previewRegion.textContent = '';

					const titleInput = el('input', {
						id: 'wm-transfer-csv-title',
						type: 'text',
						className: 'wm-transfer-input',
						value: importState.title,
						onInput: (e) => {
							importState.title = e.target.value;
						},
					});

					const meta = el('div', { className: 'wm-transfer-meta-row' }, [
						el('span', { className: 'wm-transfer-badge', text: 'CSV database' }),
						el('span', { className: 'wm-transfer-muted', text: `${preview.headers.length} columns · ${preview.totalRows} rows` }),
					]);

					const field = el('div', { className: 'wm-transfer-field' }, [
						el('label', { for: 'wm-transfer-csv-title', className: 'wm-transfer-label', text: 'Database title' }),
						titleInput,
					]);

					const validationBox = el('div', { className: 'wm-transfer-csv-validation' });

					function refreshCsvValidation() {
						validationBox.textContent = '';
						const cellErrors = validateCsvCells(parsed.headers, parsed.rows, importState.columnTypes);
						if (cellErrors.length === 0) {
							validationBox.appendChild(
								el('div', { className: 'wm-transfer-alert wm-transfer-alert-ok', text: `All ${parsed.totalRows} rows match the selected field types.` })
							);
							return;
						}
						const summary = el('div', { className: 'wm-transfer-alert wm-transfer-alert-warn' }, [
							el('strong', { text: `${cellErrors.length} cell conversion warning(s) detected` }),
							el('p', {
								className: 'wm-transfer-alert-detail',
								text: 'Rows with invalid values will be reported and skipped while valid rows import.',
							}),
						]);
						const list = el('ul', { className: 'wm-transfer-warning-list' });
						for (const err of cellErrors.slice(0, 8)) {
							list.appendChild(
								el('li', {
									text: `Row ${err.row}, column "${err.column}" ("${err.value}"): ${err.message}`,
								})
							);
						}
						if (cellErrors.length > 8) {
							list.appendChild(el('li', { text: `...and ${cellErrors.length - 8} more cell warnings.` }));
						}
						summary.appendChild(list);
						validationBox.appendChild(summary);
					}

					const mappingGrid = el('div', { className: 'wm-transfer-mapping-grid' });
					for (const col of preview.headers) {
						const select = el(
							'select',
							{
								className: 'wm-transfer-select',
								'aria-label': `Field type for ${col}`,
								onChange: (e) => {
									importState.columnTypes[col] = e.target.value;
									refreshCsvValidation();
								},
							},
							CSV_FIELD_TYPES.map((typeName) =>
								el('option', {
									value: typeName,
									text: typeName.charAt(0).toUpperCase() + typeName.slice(1),
									selected: (importState.columnTypes[col] || 'text') === typeName,
								})
							)
						);

						mappingGrid.appendChild(
							el('div', { className: 'wm-transfer-mapping-item' }, [
								el('span', { className: 'wm-transfer-mapping-col', text: col }),
								select,
							])
						);
					}

					const tableWrap = el('div', { className: 'wm-transfer-table-wrap' });
					const table = el('table', { className: 'wm-transfer-table' });
					const thead = el('thead', {}, [
						el('tr', {}, preview.headers.map((h) => el('th', { text: h }))),
					]);
					const tbody = el('tbody');
					for (const sample of preview.sampleRows || []) {
						tbody.appendChild(
							el(
								'tr',
								{},
								preview.headers.map((h) => el('td', { text: sample[h] ?? '' }))
							)
						);
					}
					table.appendChild(thead);
					table.appendChild(tbody);
					tableWrap.appendChild(table);

					previewRegion.appendChild(meta);
					previewRegion.appendChild(field);
					previewRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Column field types' }));
					previewRegion.appendChild(mappingGrid);
					previewRegion.appendChild(validationBox);
					previewRegion.appendChild(
						el('div', {
							className: 'wm-transfer-section-label',
							text: `Sample rows (showing ${Math.min(preview.sampleRows.length, preview.totalRows)} of ${preview.totalRows})`,
						})
					);
					previewRegion.appendChild(tableWrap);
					refreshCsvValidation();
					submitBtn.textContent = 'Create database';
				}

				function renderZipPreview(preview) {
					previewRegion.textContent = '';

					const pages = Array.isArray(preview.pages) ? preview.pages : [];
					const databases = Array.isArray(preview.databases) ? preview.databases : [];
					const assets = Array.isArray(preview.assets) ? preview.assets : [];
					const warnings = Array.isArray(preview.warnings) ? preview.warnings : [];

					const summary = el('div', { className: 'wm-transfer-meta-row' }, [
						el('span', { className: 'wm-transfer-badge', text: 'Notion ZIP' }),
						el('span', { className: 'wm-transfer-muted', text: `${pages.length} pages · ${databases.length} databases · ${assets.length} attachments` }),
					]);
					previewRegion.appendChild(summary);

					if (assets.length > 0 && preview.canUploadFiles === false) {
						previewRegion.appendChild(
							el('div', {
								className: 'wm-transfer-alert wm-transfer-alert-warn',
								text: 'Your account cannot upload media files; pages and databases will import while attachments will be skipped.',
							})
						);
					}

					if (pages.length > 0) {
						previewRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Pages' }));
						const list = el('ul', { className: 'wm-transfer-tree-list' });
						for (const p of pages.slice(0, 40)) {
							const item = el('li', { className: 'wm-transfer-tree-item' }, [
								el('span', { className: 'wm-transfer-item-title', text: p.title }),
								el('span', { className: 'wm-transfer-item-path', text: p.path }),
							]);
							item.style.paddingLeft = `${Math.min(Number(p.depth) || 0, 5) * 16}px`;
							list.appendChild(item);
						}
						if (pages.length > 40) {
							list.appendChild(el('li', { className: 'wm-transfer-muted', text: `...and ${pages.length - 40} more pages.` }));
						}
						previewRegion.appendChild(list);
					}

					if (databases.length > 0) {
						previewRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Databases' }));
						const list = el('ul', { className: 'wm-transfer-tree-list' });
						for (const db of databases) {
							list.appendChild(
								el('li', { className: 'wm-transfer-tree-item' }, [
									el('span', { className: 'wm-transfer-item-title', text: db.title }),
									el('span', { className: 'wm-transfer-item-path', text: `${db.rowCount} rows · ${db.path}` }),
								])
							);
						}
						previewRegion.appendChild(list);
					}

					if (assets.length > 0) {
						previewRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Attachments' }));
						const list = el('ul', { className: 'wm-transfer-tree-list' });
						for (const asset of assets.slice(0, 20)) {
							list.appendChild(
								el('li', { className: 'wm-transfer-tree-item' }, [
									el('span', { className: 'wm-transfer-item-title', text: asset.fileName }),
									el('span', { className: 'wm-transfer-item-path', text: `${asset.mimeType} · ${formatByteSize(asset.sizeBytes)}` }),
								])
							);
						}
						if (assets.length > 20) {
							list.appendChild(el('li', { className: 'wm-transfer-muted', text: `...and ${assets.length - 20} more attachments.` }));
						}
						previewRegion.appendChild(list);
					}

					if (warnings.length > 0) {
						const warnBox = el('div', { className: 'wm-transfer-alert wm-transfer-alert-warn' }, [
							el('strong', { text: `${warnings.length} unsupported or unresolved item(s)` }),
						]);
						const list = el('ul', { className: 'wm-transfer-warning-list' });
						for (const w of warnings) {
							list.appendChild(el('li', { text: `${w.path ? `[${w.path}] ` : ''}${w.message}` }));
						}
						warnBox.appendChild(list);
						previewRegion.appendChild(warnBox);
					}

					submitBtn.textContent = 'Import project';
				}

				function renderImportReport(result) {
					previewRegion.hidden = true;
					dropzone.hidden = true;
					reportRegion.hidden = false;
					reportRegion.textContent = '';

					const actions = el('div', { className: 'wm-transfer-report-actions' });

					if (result.kind === 'markdown' || result.kind === 'text') {
						reportRegion.appendChild(
							el('div', {
								className: 'wm-transfer-alert wm-transfer-alert-ok',
								text: `Imported "${result.page.title}" as an editable draft (${result.page.blockCount} blocks).`,
							})
						);
						actions.appendChild(
							el('button', {
								type: 'button',
								className: 'wm-transfer-btn wm-transfer-btn-primary',
								text: 'Open page',
								onClick: () => {
									closeDialog();
									app.go('read', result.page.id);
								},
							})
						);
					} else if (result.kind === 'csv') {
						const msg = `Created database "${result.database.title}" with ${result.importedCount} record(s)` +
							(result.rejectedCount > 0 ? ` (${result.rejectedCount} row(s) skipped due to conversion errors).` : '.');
						reportRegion.appendChild(
							el('div', {
								className: `wm-transfer-alert ${result.rejectedCount > 0 ? 'wm-transfer-alert-warn' : 'wm-transfer-alert-ok'}`,
								text: msg,
							})
						);

						if (Array.isArray(result.errors) && result.errors.length > 0) {
							const list = el('ul', { className: 'wm-transfer-warning-list' });
							for (const err of result.errors) {
								list.appendChild(
									el('li', {
										text: `Row ${err.row}, column "${err.column}" ("${err.value}"): ${err.message}`,
									})
								);
							}
							reportRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Skipped rows' }));
							reportRegion.appendChild(list);
						}

						actions.appendChild(
							el('button', {
								type: 'button',
								className: 'wm-transfer-btn wm-transfer-btn-primary',
								text: 'Open database',
								onClick: () => {
									closeDialog();
									app.go('database', result.database.id);
								},
							})
						);
					} else if (result.kind === 'zip') {
						const pCount = result.pages?.length || 0;
						const dCount = result.databases?.length || 0;
						const aCount = result.assets?.length || 0;
						const warnings = Array.isArray(result.warnings) ? result.warnings : [];

						reportRegion.appendChild(
							el('div', {
								className: `wm-transfer-alert ${warnings.length > 0 ? 'wm-transfer-alert-warn' : 'wm-transfer-alert-ok'}`,
								text: `Imported ${pCount} page(s), ${dCount} database(s), and ${aCount} attachment(s).`,
							})
						);

						if (pCount > 0) {
							reportRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Imported pages' }));
							const list = el('ul', { className: 'wm-transfer-link-list' });
							for (const p of result.pages.slice(0, 12)) {
								list.appendChild(
									el('li', {}, [
										el('button', {
											type: 'button',
											className: 'wm-transfer-link-btn',
											text: p.title,
											onClick: () => {
												closeDialog();
												app.go('read', p.id);
											},
										}),
									])
								);
							}
							reportRegion.appendChild(list);
						}

						if (dCount > 0) {
							reportRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Imported databases' }));
							const list = el('ul', { className: 'wm-transfer-link-list' });
							for (const db of result.databases) {
								list.appendChild(
									el('li', {}, [
										el('button', {
											type: 'button',
											className: 'wm-transfer-link-btn',
											text: `${db.title} (${db.importedCount} records)`,
											onClick: () => {
												closeDialog();
												app.go('database', db.id);
											},
										}),
									])
								);
							}
							reportRegion.appendChild(list);
						}

						if (warnings.length > 0) {
							reportRegion.appendChild(el('div', { className: 'wm-transfer-section-label', text: 'Warnings & skipped items' }));
							const list = el('ul', { className: 'wm-transfer-warning-list' });
							for (const w of warnings) {
								list.appendChild(el('li', { text: `${w.path ? `[${w.path}] ` : ''}${w.message}` }));
							}
							reportRegion.appendChild(list);
						}
					}

					reportRegion.appendChild(actions);
					submitBtn.hidden = true;
					cancelBtn.textContent = 'Done';
				}

				fileInput.addEventListener('change', (e) => {
					const selected = e.target.files && e.target.files[0];
					handleFileSelection(selected || null);
				});

				dropzone.addEventListener('dragover', (e) => {
					e.preventDefault();
					dropzone.classList.add('wm-transfer-dropzone-active');
				});
				dropzone.addEventListener('dragleave', () => {
					dropzone.classList.remove('wm-transfer-dropzone-active');
				});
				dropzone.addEventListener('drop', (e) => {
					e.preventDefault();
					dropzone.classList.remove('wm-transfer-dropzone-active');
					const dropped = e.dataTransfer?.files && e.dataTransfer.files[0];
					if (dropped) {
						handleFileSelection(dropped);
					}
				});

				submitBtn.addEventListener('click', async () => {
					if (importState.busy || !importState.file || !importState.kind) {
						return;
					}
					setError('');
					importState.busy = true;
					const originalLabel = submitBtn.textContent;
					submitBtn.textContent = 'Importing...';
					updateSubmitState();

					try {
						let result;
						if (importState.kind === 'zip') {
							const formData = new FormData();
							formData.append('file', importState.file, importState.file.name);
							result = await postMultipart(app, '/transfer/import', formData);
						} else if (importState.kind === 'csv') {
							result = await app.api('/transfer/import', {
								method: 'POST',
								data: {
									filename: importState.file.name,
									content: importState.textContent,
									title: importState.title,
									columnTypes: importState.columnTypes,
								},
							});
						} else {
							result = await app.api('/transfer/import', {
								method: 'POST',
								data: {
									filename: importState.file.name,
									content: importState.textContent,
									title: importState.title,
								},
							});
						}

						app.emit('pages-changed', { source: 'transfer-import' });
						app.notice('Import completed.', 'info');
						renderImportReport(result);
					} catch (err) {
						const msg = extractErrorMessage(err, 'Import failed. Your current workspace was not changed.');
						setError(msg);
						app.notice(msg, 'error');
						submitBtn.textContent = originalLabel;
					} finally {
						importState.busy = false;
						updateSubmitState();
					}
				});

				body.appendChild(errorBanner);
				body.appendChild(dropzone);
				body.appendChild(previewRegion);
				body.appendChild(reportRegion);
				body.appendChild(footer);
			},
		});
	}

	// -----------------------------------------------------------------------
	// Move to Trash Confirmation Dialog
	// -----------------------------------------------------------------------

	function openTrashConfirmDialog(pageId, pageTitle, opener) {
		openDialog({
			id: 'wm-transfer-trash-confirm-dialog',
			title: 'Move page to trash',
			opener,
			buildBody: (body) => {
				const errorBox = el('div', { className: 'wm-transfer-alert wm-transfer-alert-error', role: 'alert', hidden: true });
				const promptText = el('p', {
					className: 'wm-transfer-confirm-copy',
					text: `Move "${pageTitle || 'this page'}" to the trash? You can restore it from Trash before permanent deletion.`,
				});

				const cancelBtn = el('button', {
					type: 'button',
					className: 'wm-transfer-btn',
					text: 'Cancel',
					onClick: () => closeDialog(),
				});

				const confirmBtn = el('button', {
					type: 'button',
					className: 'wm-transfer-btn wm-transfer-btn-danger',
					text: 'Move to trash',
				});

				confirmBtn.addEventListener('click', async () => {
					errorBox.hidden = true;
					confirmBtn.disabled = true;
					confirmBtn.textContent = 'Moving...';
					try {
						await app.api(`/transfer/trash/${pageId}`, { method: 'POST' });
						closeDialog();
						app.emit('pages-changed', { source: 'transfer-trash', id: pageId });
						app.notice(`Moved "${pageTitle || 'page'}" to the trash.`, 'info');
						app.go('home', 0);
					} catch (err) {
						const msg = extractErrorMessage(err, 'Could not move this page to the trash.');
						errorBox.textContent = msg;
						errorBox.hidden = false;
						confirmBtn.disabled = false;
						confirmBtn.textContent = 'Move to trash';
						app.notice(msg, 'error');
					}
				});

				body.appendChild(errorBox);
				body.appendChild(promptText);
				body.appendChild(el('div', { className: 'wm-transfer-dialog-footer' }, [cancelBtn, confirmBtn]));
			},
		});
	}

	// -----------------------------------------------------------------------
	// Trash & Recovery Dialog
	// -----------------------------------------------------------------------

	function openTrashDialog(opener) {
		openDialog({
			id: 'wm-transfer-trash-dialog',
			title: 'Trash & recovery',
			wide: true,
			opener,
			buildBody: (body) => {
				const errorBox = el('div', { className: 'wm-transfer-alert wm-transfer-alert-error', role: 'alert', hidden: true });
				const statusBox = el('div', { className: 'wm-transfer-alert wm-transfer-alert-ok', hidden: true });
				const retentionNote = el('p', { className: 'wm-transfer-muted', text: 'Loading deleted pages...' });
				const listWrap = el('div', { className: 'wm-transfer-trash-list' });

				let confirmingId = null;
				let items = [];
				let retentionDays = 30;

				function showError(msg) {
					errorBox.textContent = msg;
					errorBox.hidden = !msg;
				}

				function renderTrashItems() {
					listWrap.textContent = '';

					retentionNote.textContent = retentionDays > 0
						? `Deleted pages stay recoverable for ${retentionDays} days.`
						: 'Trash retention is managed by your WordPress site settings.';

					if (items.length === 0) {
						listWrap.appendChild(
							el('div', { className: 'wm-transfer-empty', text: 'No deleted pages are available to restore.' })
						);
						return;
					}

					for (const item of items) {
						const isConfirming = confirmingId === item.id;
						const row = el('div', { className: 'wm-transfer-trash-row' });

						const metaText = item.expired
							? `Expired (${item.daysInTrash} days in trash)`
							: `${formatDateTime(item.trashedAt)}${retentionDays > 0 ? ` · ${item.daysRemaining} day(s) left` : ''}`;

						const info = el('div', { className: 'wm-transfer-trash-info' }, [
							el('div', { className: 'wm-transfer-item-title', text: item.title || `Page #${item.id}` }),
							el('div', { className: 'wm-transfer-item-path', text: metaText }),
						]);

						const controls = el('div', { className: 'wm-transfer-trash-controls' });

						if (item.expired || !item.canRestore) {
							controls.appendChild(el('span', { className: 'wm-transfer-badge wm-transfer-badge-muted', text: 'Retention expired' }));
						} else if (isConfirming) {
							const cancelConfirm = el('button', {
								type: 'button',
								className: 'wm-transfer-btn wm-transfer-btn-sm',
								text: 'Cancel',
								onClick: () => {
									confirmingId = null;
									renderTrashItems();
								},
							});
							const doRestore = el('button', {
								type: 'button',
								className: 'wm-transfer-btn wm-transfer-btn-primary wm-transfer-btn-sm',
								text: 'Confirm restore',
								onClick: async () => {
									showError('');
									doRestore.disabled = true;
									doRestore.textContent = 'Restoring...';
									try {
										const restored = await app.api(`/transfer/trash/${item.id}/restore`, { method: 'POST' });
										items = items.filter((entry) => entry.id !== item.id);
										confirmingId = null;
										app.emit('pages-changed', { source: 'transfer-restore', id: item.id });
										app.notice(`Restored "${restored.title || item.title}".`, 'info');
										statusBox.textContent = '';
										statusBox.hidden = false;
										statusBox.appendChild(document.createTextNode(`Restored "${restored.title || item.title}". `));
										statusBox.appendChild(
											el('button', {
												type: 'button',
												className: 'wm-transfer-link-btn',
												text: 'Open page',
												onClick: () => {
													closeDialog();
													app.go('read', restored.id);
												},
											})
										);
										renderTrashItems();
									} catch (err) {
										const msg = extractErrorMessage(err, 'Could not restore this page.');
										showError(msg);
										app.notice(msg, 'error');
										confirmingId = null;
										renderTrashItems();
									}
								},
							});
							controls.appendChild(cancelConfirm);
							controls.appendChild(doRestore);
						} else {
							controls.appendChild(
								el(
									'button',
									{
										type: 'button',
										className: 'wm-transfer-btn wm-transfer-btn-sm',
										onClick: () => {
											showError('');
											confirmingId = item.id;
											renderTrashItems();
										},
									},
									[makeIcon('restore'), el('span', { text: 'Restore' })]
								)
							);
						}

						row.appendChild(info);
						row.appendChild(controls);
						listWrap.appendChild(row);
					}
				}

				body.appendChild(errorBox);
				body.appendChild(statusBox);
				body.appendChild(retentionNote);
				body.appendChild(listWrap);
				body.appendChild(
					el('div', { className: 'wm-transfer-dialog-footer' }, [
						el('button', {
							type: 'button',
							className: 'wm-transfer-btn',
							text: 'Close',
							onClick: () => closeDialog(),
						}),
					])
				);

				app.api('/transfer/trash')
					.then((data) => {
						items = Array.isArray(data?.items) ? data.items : [];
						retentionDays = typeof data?.retentionDays === 'number' ? data.retentionDays : 30;
						renderTrashItems();
					})
					.catch((err) => {
						retentionNote.textContent = '';
						const msg = extractErrorMessage(err, 'Could not load trashed pages.');
						showError(msg);
						app.notice(msg, 'error');
					});
			},
		});
	}

	// -----------------------------------------------------------------------
	// Version History & Revision Restoration Dialog
	// -----------------------------------------------------------------------

	function openRevisionsDialog(pageId, pageTitle, opener) {
		openDialog({
			id: 'wm-transfer-revisions-dialog',
			title: `Version history — ${pageTitle || `Page #${pageId}`}`,
			wide: true,
			opener,
			buildBody: (body) => {
				const errorBox = el('div', { className: 'wm-transfer-alert wm-transfer-alert-error', role: 'alert', hidden: true });
				const layout = el('div', { className: 'wm-transfer-rev-layout' });
				const listPane = el('div', { className: 'wm-transfer-rev-list', role: 'listbox', 'aria-label': 'Saved revisions' });
				const diffPane = el('div', { className: 'wm-transfer-rev-diff' });

				let revisions = [];
				let canRestore = false;
				let selectedId = null;
				let compareTo = 'current';
				let confirmingRestore = false;

				function showError(msg) {
					errorBox.textContent = msg;
					errorBox.hidden = !msg;
				}

				async function loadDiff() {
					diffPane.textContent = '';
					if (!selectedId) {
						diffPane.appendChild(el('div', { className: 'wm-transfer-empty', text: 'Select a revision to inspect changes.' }));
						return;
					}

					diffPane.appendChild(el('p', { className: 'wm-transfer-muted', text: 'Comparing revisions...' }));

					try {
						const query = new URLSearchParams({ from: String(selectedId), to: String(compareTo) });
						const data = await app.api(`/transfer/revisions/${pageId}/compare?${query.toString()}`);
						renderDiff(data);
					} catch (err) {
						diffPane.textContent = '';
						const msg = extractErrorMessage(err, 'Could not load revision comparison.');
						showError(msg);
						app.notice(msg, 'error');
					}
				}

				function renderRevisionList() {
					listPane.textContent = '';
					if (revisions.length === 0) {
						listPane.appendChild(el('div', { className: 'wm-transfer-empty', text: 'No earlier revisions have been recorded for this page yet.' }));
						diffPane.textContent = '';
						return;
					}

					for (const rev of revisions) {
						const active = rev.id === selectedId;
						const btn = el(
							'button',
							{
								type: 'button',
								role: 'option',
								'aria-selected': active ? 'true' : 'false',
								className: `wm-transfer-rev-item${active ? ' wm-transfer-rev-item-active' : ''}`,
								onClick: () => {
									selectedId = rev.id;
									confirmingRestore = false;
									showError('');
									renderRevisionList();
									loadDiff();
								},
							},
							[
								el('div', { className: 'wm-transfer-rev-meta' }, [
									el('span', { className: 'wm-transfer-item-title', text: rev.authorName }),
									rev.isAutosave ? el('span', { className: 'wm-transfer-badge wm-transfer-badge-muted', text: 'Autosave' }) : null,
								]),
								el('div', { className: 'wm-transfer-item-path', text: formatDateTime(rev.date) }),
								rev.excerpt ? el('div', { className: 'wm-transfer-rev-excerpt', text: rev.excerpt }) : null,
							]
						);
						listPane.appendChild(btn);
					}
				}

				function renderDiff(data) {
					diffPane.textContent = '';

					const compareSelect = el(
						'select',
						{
							className: 'wm-transfer-select wm-transfer-select-inline',
							'aria-label': 'Compare against',
							onChange: (e) => {
								compareTo = e.target.value;
								loadDiff();
							},
						},
						[
							el('option', { value: 'current', text: 'Current version', selected: compareTo === 'current' }),
							...revisions
								.filter((r) => r.id !== selectedId)
								.map((r) =>
									el('option', {
										value: String(r.id),
										text: `${r.authorName} · ${formatDateTime(r.date)}`,
										selected: compareTo === String(r.id),
									})
								),
						]
					);

					const header = el('div', { className: 'wm-transfer-diff-header' }, [
						el('div', { className: 'wm-transfer-diff-authors' }, [
							el('div', { text: `From: ${data.from.authorName} (${formatDateTime(data.from.date)})` }),
							el('div', { text: `To: ${data.to.authorName} (${formatDateTime(data.to.date)})` }),
						]),
						el('label', { className: 'wm-transfer-compare-control' }, [
							el('span', { className: 'wm-transfer-muted', text: 'Compare with' }),
							compareSelect,
						]),
					]);

					diffPane.appendChild(header);

					if (data.titleChanged) {
						diffPane.appendChild(
							el('div', {
								className: 'wm-transfer-alert wm-transfer-alert-warn',
								text: `Title changed from "${data.from.title}" to "${data.to.title}".`,
							})
						);
					}

					const diffBox = el('div', { className: 'wm-transfer-diff-lines' });
					const lines = Array.isArray(data.lines) ? data.lines : [];
					if (lines.length === 0) {
						diffBox.appendChild(el('div', { className: 'wm-transfer-empty', text: 'No content differences.' }));
					} else {
						for (const line of lines) {
							const prefix = line.type === 'added' ? '+ ' : line.type === 'removed' ? '- ' : '  ';
							diffBox.appendChild(
								el('div', {
									className: `wm-transfer-diff-line wm-transfer-diff-${line.type}`,
									text: `${prefix}${line.text}`,
								})
							);
						}
					}
					diffPane.appendChild(diffBox);

					if (canRestore) {
						const restoreBar = el('div', { className: 'wm-transfer-restore-bar' });
						if (confirmingRestore) {
							restoreBar.appendChild(
								el('div', { className: 'wm-transfer-alert wm-transfer-alert-warn wm-transfer-confirm-inline' }, [
									el('p', {
										text: 'Restore this revision? The live page will revert to this version and WordPress will save a new revision so recent edits remain recoverable.',
									}),
									el('div', { className: 'wm-transfer-confirm-actions' }, [
										el('button', {
											type: 'button',
											className: 'wm-transfer-btn wm-transfer-btn-sm',
											text: 'Cancel',
											onClick: () => {
												confirmingRestore = false;
												renderDiff(data);
											},
										}),
										el('button', {
											type: 'button',
											className: 'wm-transfer-btn wm-transfer-btn-primary wm-transfer-btn-sm',
											text: 'Confirm restore',
											onClick: async (e) => {
												const btn = e.currentTarget;
												btn.disabled = true;
												btn.textContent = 'Restoring...';
												showError('');
												try {
													await app.api(`/transfer/revisions/${pageId}/restore`, {
														method: 'POST',
														data: { revisionId: selectedId },
													});
													closeDialog();
													app.emit('pages-changed', { source: 'transfer-revision-restore', id: pageId });
													app.notice('Revision restored. Previous edits remain saved in version history.', 'info');
													const targetView = state.route?.view === 'edit' ? 'edit' : 'read';
													app.go(targetView, pageId);
												} catch (err) {
													const msg = extractErrorMessage(err, 'Could not restore this revision. The current document was not changed.');
													showError(msg);
													app.notice(msg, 'error');
													confirmingRestore = false;
													renderDiff(data);
												}
											},
										}),
									]),
								])
							);
						} else {
							restoreBar.appendChild(
								el(
									'button',
									{
										type: 'button',
										className: 'wm-transfer-btn wm-transfer-btn-primary',
										onClick: () => {
											confirmingRestore = true;
											renderDiff(data);
										},
									},
									[makeIcon('restore'), el('span', { text: 'Restore this revision' })]
								)
							);
						}
						diffPane.appendChild(restoreBar);
					}
				}

				layout.appendChild(listPane);
				layout.appendChild(diffPane);
				body.appendChild(errorBox);
				body.appendChild(layout);
				body.appendChild(
					el('div', { className: 'wm-transfer-dialog-footer' }, [
						el('button', {
							type: 'button',
							className: 'wm-transfer-btn',
							text: 'Close',
							onClick: () => closeDialog(),
						}),
					])
				);

				listPane.appendChild(el('p', { className: 'wm-transfer-muted', text: 'Loading revisions...' }));

				app.api(`/transfer/revisions/${pageId}`)
					.then((data) => {
						revisions = Array.isArray(data?.revisions) ? data.revisions : [];
						canRestore = Boolean(data?.canRestore);
						selectedId = revisions.length > 0 ? revisions[0].id : null;
						renderRevisionList();
						if (selectedId) {
							loadDiff();
						}
					})
					.catch((err) => {
						listPane.textContent = '';
						const msg = extractErrorMessage(err, 'Could not load version history for this page.');
						showError(msg);
						app.notice(msg, 'error');
					});
			},
		});
	}

	// -----------------------------------------------------------------------
	// Register workspace actions & event listeners
	// -----------------------------------------------------------------------

	if (typeof app.action === 'function') {
		app.action('transfer-import', (triggerEl) => openImportDialog(triggerEl));
		app.action('transfer-trash', (triggerEl) => openTrashDialog(triggerEl));
		app.action('transfer-revisions', (triggerEl) => {
			if (state.page && state.page.id > 0 && state.page.canEdit) {
				openRevisionsDialog(state.page.id, state.page.title, triggerEl);
			} else {
				app.notice('Version history is only available for pages you can edit.', 'error');
			}
		});
	}

	if (typeof app.on === 'function') {
		disposers.push(
			app.on('route', (route) => {
				state.route = route || { view: 'home', id: 0 };
				if (state.route.view !== 'read' && state.route.view !== 'edit') {
					state.page = null;
				} else if (state.page && state.page.id !== Number(state.route.id)) {
					state.page = null;
				}
				if (state.route.view !== 'database') {
					state.database = null;
				} else if (state.database && state.database.id !== Number(state.route.id)) {
					state.database = null;
				}
				renderContextMenu();
			})
		);

		disposers.push(
			app.on('page', (detail) => {
				if (detail && Number(detail.id) > 0) {
					state.page = {
						id: Number(detail.id),
						title: typeof detail.title === 'string' ? detail.title : '',
						canRead: detail.canRead !== false,
						canEdit: Boolean(detail.canEdit),
					};
				} else {
					state.page = null;
				}
				renderContextMenu();
			})
		);

		disposers.push(
			app.on('database', (detail) => {
				if (detail && Number(detail.id) > 0) {
					state.database = {
						id: Number(detail.id),
						title: typeof detail.title === 'string' ? detail.title : '',
						viewTitle: typeof detail.viewTitle === 'string' ? detail.viewTitle : '',
						canRead: detail.canRead !== false,
						records: Array.isArray(detail.records) ? detail.records : [],
						query: detail.query || null,
					};
				} else {
					state.database = null;
				}
				renderContextMenu();
			})
		);
	}

	renderContextMenu();

	return () => {
		closeDialog();
		closeMenu(false);
		for (const dispose of disposers) {
			if (typeof dispose === 'function') {
				dispose();
			}
		}
		const toolsEl = root.querySelector('#wm-transfer-tools');
		if (toolsEl) {
			toolsEl.remove();
		}
		if (contextWrap) {
			contextWrap.remove();
		}
		dialogHost.remove();
	};
}
