/**
 * wp-mem workspace document view, embedded native block editor,
 * dirty-state navigation guard, breadcrumbs, and document-wide find (#82, #34).
 *
 * Pure functions are safe to import in Node without a DOM.
 */

/**
 * Determine the resolved workspace document view for a page request.
 *
 * @param {{ pageId?: number|null, canRead?: boolean, canEdit?: boolean, mode?: string }} input
 * @returns {{ view: 'read'|'edit'|'unavailable', pageId: number|null }}
 */
export function documentRoute(input = {}) {
	const { pageId, canRead, canEdit, mode } = input || {};
	const numericId = Number(pageId);
	const validId = Number.isInteger(numericId) && numericId > 0 ? numericId : null;

	if (!canRead || validId === null) {
		return { view: 'unavailable', pageId: null };
	}

	if (mode === 'edit' && Boolean(canEdit)) {
		return { view: 'edit', pageId: validId };
	}

	return { view: 'read', pageId: validId };
}

/**
 * Determine whether navigation away from the active document may proceed.
 *
 * @param {{ dirty?: boolean, confirmed?: boolean }} input
 * @returns {boolean}
 */
export function canNavigate(input = {}) {
	const { dirty, confirmed } = input || {};
	if (!dirty) {
		return true;
	}
	return Boolean(confirmed);
}

/**
 * Find all case-insensitive non-overlapping matches of a query in text.
 *
 * @param {string} text
 * @param {string} query
 * @returns {Array<{ start: number, end: number, text: string }>}
 */
export function findTextMatches(text, query) {
	const haystack = String(text || '');
	const needle = String(query || '');
	if (!needle) {
		return [];
	}

	const lowerHaystack = haystack.toLowerCase();
	const lowerNeedle = needle.toLowerCase();
	const matches = [];
	let offset = 0;

	while (offset <= lowerHaystack.length - lowerNeedle.length) {
		const index = lowerHaystack.indexOf(lowerNeedle, offset);
		if (index === -1) {
			break;
		}
		const end = index + lowerNeedle.length;
		matches.push({
			start: index,
			end,
			text: haystack.slice(index, end),
		});
		offset = end;
	}

	return matches;
}

/**
 * Compute the next or previous active match index with wraparound.
 *
 * @param {number} total
 * @param {number|null} currentIndex
 * @param {'next'|'previous'|'search'} direction
 * @returns {number|null}
 */
export function stepMatchIndex(total, currentIndex, direction = 'next') {
	if (!Number.isInteger(total) || total <= 0) {
		return null;
	}
	if (direction === 'search' || currentIndex === null || !Number.isInteger(currentIndex)) {
		return 0;
	}
	if (direction === 'previous') {
		return (currentIndex - 1 + total) % total;
	}
	return (currentIndex + 1) % total;
}

/**
 * Validate that a candidate editor URL is strictly same-origin.
 *
 * @param {string} url
 * @param {string} expectedOrigin
 * @returns {boolean}
 */
export function isSafeSameOriginUrl(url, expectedOrigin) {
	if (typeof url !== 'string' || !url.trim() || typeof expectedOrigin !== 'string' || !expectedOrigin) {
		return false;
	}
	try {
		const parsed = new URL(url, expectedOrigin);
		return (
			parsed.origin === expectedOrigin &&
			(parsed.protocol === 'http:' || parsed.protocol === 'https:')
		);
	} catch {
		return false;
	}
}

const FORBIDDEN_TAGS = new Set([
	'SCRIPT',
	'STYLE',
	'IFRAME',
	'FRAME',
	'FRAMESET',
	'OBJECT',
	'EMBED',
	'APPLET',
	'FORM',
	'INPUT',
	'BUTTON',
	'TEXTAREA',
	'SELECT',
	'OPTION',
	'OPTGROUP',
	'FIELDSET',
	'LEGEND',
	'SVG',
	'MATH',
	'LINK',
	'META',
	'BASE',
	'TEMPLATE',
	'NOSCRIPT',
	'CANVAS',
]);

const URL_ATTRS = new Set(['href', 'src', 'poster', 'cite', 'action']);

function isSafeLinkUrl(rawValue) {
	const value = String(rawValue || '').trim();
	if (!value) {
		return true;
	}
	if (
		value.startsWith('#') ||
		value.startsWith('/') ||
		value.startsWith('./') ||
		value.startsWith('../')
	) {
		return !value.startsWith('//');
	}
	// Strip ASCII control characters and whitespace before inspecting scheme.
	const normalized = value.replace(/[\u0000-\u0020]+/g, '').toLowerCase();
	return (
		normalized.startsWith('http:') ||
		normalized.startsWith('https:') ||
		normalized.startsWith('mailto:') ||
		normalized.startsWith('tel:')
	);
}

/**
 * Client-side defense-in-depth HTML sanitizer returning a safe DocumentFragment.
 *
 * @param {string} rawHtml
 * @param {Document} doc
 * @returns {{ fragment: DocumentFragment, html: string }}
 */
function sanitizeHtmlToFragment(rawHtml, doc) {
	const fragment = doc.createDocumentFragment();
	const input = String(rawHtml || '');
	if (!input.trim()) {
		return { fragment, html: '' };
	}

	const parser = new DOMParser();
	const parsed = parser.parseFromString(input, 'text/html');
	const body = parsed.body;

	const cleanTree = (root) => {
		const children = Array.from(root.childNodes);
		for (const node of children) {
			if (node.nodeType === 1) {
				const task = node.matches('input[type="checkbox"].wp-mem-checklist__checkbox') &&
					node.closest('[data-wp-mem-checklist="true"]');
				if (FORBIDDEN_TAGS.has(node.tagName) && !task) {
					node.remove();
					continue;
				}
				const attrs = Array.from(node.attributes);
				for (const attr of attrs) {
					const name = attr.name.toLowerCase();
					if (
						name.startsWith('on') ||
						name.startsWith('data-wm-') ||
						(name === 'id' && /^(wm-|wp-mem-root|wp-mem-switch)/.test(attr.value)) ||
						name === 'style' ||
						name === 'srcdoc' ||
						name === 'formaction' ||
						name === 'xlink:href'
					) {
						node.removeAttribute(attr.name);
						continue;
					}
					if (URL_ATTRS.has(name) && !isSafeLinkUrl(attr.value)) {
						node.removeAttribute(attr.name);
					}
				}
				if (node.tagName === 'A' && node.getAttribute('target') === '_blank') {
					node.setAttribute('rel', 'noopener noreferrer');
				}
				cleanTree(node);
			} else if (node.nodeType === 8) {
				node.remove();
			}
		}
	};

	cleanTree(body);
	const safeHtml = body.innerHTML;
	while (body.firstChild) {
		fragment.appendChild(doc.adoptNode(body.firstChild));
	}
	return { fragment, html: safeHtml };
}

/**
 * Create a crisp original 16x16 stroke line icon without raw HTML injection.
 *
 * @param {Document} doc
 * @param {string} name
 * @returns {SVGElement}
 */
function createIcon(doc, name) {
	const ns = 'http://www.w3.org/2000/svg';
	const svg = doc.createElementNS(ns, 'svg');
	svg.setAttribute('viewBox', '0 0 16 16');
	svg.setAttribute('width', '15');
	svg.setAttribute('height', '15');
	svg.setAttribute('fill', 'none');
	svg.setAttribute('stroke', 'currentColor');
	svg.setAttribute('stroke-width', '1.5');
	svg.setAttribute('stroke-linecap', 'round');
	svg.setAttribute('stroke-linejoin', 'round');
	svg.setAttribute('aria-hidden', 'true');
	svg.classList.add('wm-doc-icon');

	const add = (tag, attrs) => {
		const el = doc.createElementNS(ns, tag);
		for (const [k, v] of Object.entries(attrs)) {
			el.setAttribute(k, v);
		}
		svg.appendChild(el);
	};

	switch (name) {
		case 'edit':
			add('path', { d: 'M11.3 2.5a1.5 1.5 0 0 1 2.2 2.2L5.6 12.6 2.5 13.5l.9-3.1 7.9-7.9Z' });
			break;
		case 'search':
			add('circle', { cx: '7', cy: '7', r: '4.5' });
			add('path', { d: 'm10.5 10.5 3 3' });
			break;
		case 'up':
			add('path', { d: 'm4 10 4-4 4 4' });
			break;
		case 'down':
			add('path', { d: 'm4 6 4 4 4-4' });
			break;
		case 'close':
			add('path', { d: 'm4 4 8 8' });
			add('path', { d: 'm12 4-8 8' });
			break;
		case 'chevron':
			add('path', { d: 'm6 4 4 4-4 4' });
			break;
		case 'page':
			add('path', { d: 'M4 2.5h5.5L12.5 5.5v8a1 1 0 0 1-1 1h-7.5a1 1 0 0 1-1-1v-10a1 1 0 0 1 1-1Z' });
			add('path', { d: 'M9.5 2.5v3h3' });
			break;
		case 'external':
			add('path', { d: 'M9.5 2.5h4v4' });
			add('path', { d: 'M13.5 2.5 7.5 8.5' });
			add('path', { d: 'M12 9v3.5a1 1 0 0 1-1 1H3.5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1H7' });
			break;
		case 'eye':
			add('path', { d: 'M1.8 8s2.4-4 6.2-4 6.2 4 6.2 4-2.4 4-6.2 4-6.2-4-6.2-4Z' });
			add('circle', { cx: '8', cy: '8', r: '1.8' });
			break;
		case 'lock':
			add('rect', { x: '3.5', y: '7', width: '9', height: '6.5', rx: '1.5' });
			add('path', { d: 'M5.5 7V5a2.5 2.5 0 0 1 5 0v2' });
			break;
		default:
			add('circle', { cx: '8', cy: '8', r: '3' });
	}

	return svg;
}

function prefersReducedMotion() {
	if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
		return false;
	}
	return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * Mount the wp-mem document workspace module onto the parent app instance.
 *
 * @param {object} app
 */
export function mount(app) {
	if (!app || !app.root || typeof document === 'undefined' || typeof window === 'undefined') {
		return;
	}

	const root = app.root;
	const doc = root.ownerDocument || document;
	const win = doc.defaultView || window;

	const getEl = (id) => root.querySelector(`#${id}`) || doc.getElementById(id);

	let requestSeq = 0;
	let prefetchedPage = null;

	const editorState = {
		active: false,
		isNew: false,
		pageId: 0,
		title: '',
		ancestors: [],
		status: '',
		nativeEditUrl: '',
		dirty: false,
		confirmed: false,
		saving: false,
		iframe: null,
		savedFlashTimer: null,
	};

	const findState = {
		open: false,
		query: '',
		matches: [],
		activeIndex: null,
		barEl: null,
		inputEl: null,
		countEl: null,
		prevBtn: null,
		nextBtn: null,
		toggleBtn: null,
		scopeEl: null,
	};

	let activeDialog = null;

	function displayTitle(title, fallback = 'Untitled') {
		const trimmed = String(title || '').trim();
		return trimmed || fallback;
	}

	function clearOwnedToolbar() {
		const toolbar = getEl('wm-toolbar');
		if (toolbar) {
			toolbar.replaceChildren();
		}
		findState.toggleBtn = null;
	}

	function clearOwnedBreadcrumbs() {
		const breadcrumbs = getEl('wm-breadcrumbs');
		if (!breadcrumbs) {
			return;
		}
		const owned = breadcrumbs.querySelector('.wm-doc-breadcrumbs');
		if (owned) {
			owned.remove();
		}
	}

	function renderBreadcrumbs(ancestors, currentTitle, { dirty = false, isNew = false } = {}) {
		const host = getEl('wm-breadcrumbs');
		if (!host) {
			return;
		}
		host.replaceChildren();

		const nav = doc.createElement('nav');
		nav.className = 'wm-doc-breadcrumbs';
		nav.setAttribute('aria-label', 'Breadcrumb');

		const list = doc.createElement('ol');
		list.className = 'wm-doc-crumb-list';

		const items = Array.isArray(ancestors) ? ancestors : [];
		for (const item of items) {
			const li = doc.createElement('li');
			li.className = 'wm-doc-crumb-item';

			const btn = doc.createElement('button');
			btn.type = 'button';
			btn.className = 'wm-doc-crumb-link';
			btn.textContent = displayTitle(item.title);
			btn.title = displayTitle(item.title);
			btn.addEventListener('click', () => {
				app.go('read', Number(item.id));
			});
			li.appendChild(btn);

			const sep = doc.createElement('span');
			sep.className = 'wm-doc-crumb-sep';
			sep.setAttribute('aria-hidden', 'true');
			sep.appendChild(createIcon(doc, 'chevron'));
			li.appendChild(sep);

			list.appendChild(li);
		}

		const currentLi = doc.createElement('li');
		currentLi.className = 'wm-doc-crumb-item wm-doc-crumb-current-item';

		const currentSpan = doc.createElement('span');
		currentSpan.className = 'wm-doc-crumb-current';
		currentSpan.setAttribute('aria-current', 'page');
		const label = isNew && !String(currentTitle || '').trim() ? 'New page' : displayTitle(currentTitle);
		currentSpan.textContent = label;
		currentSpan.title = label;
		currentLi.appendChild(currentSpan);

		if (dirty) {
			const dot = doc.createElement('span');
			dot.className = 'wm-doc-dirty-dot';
			dot.setAttribute('title', 'Unsaved changes');
			dot.setAttribute('aria-label', 'Unsaved changes');
			currentLi.appendChild(dot);
		}

		list.appendChild(currentLi);
		nav.appendChild(list);
		host.appendChild(nav);
	}

	function closeDialog(restoreFocus = true) {
		if (!activeDialog) {
			return;
		}
		const { backdrop, opener, onKeyDown } = activeDialog;
		doc.removeEventListener('keydown', onKeyDown, true);
		backdrop.remove();
		activeDialog = null;
		if (restoreFocus && opener && typeof opener.focus === 'function') {
			opener.focus();
		}
	}

	function openUnsavedDialog(pendingRoute) {
		closeDialog(false);

		const panels = getEl('wm-panels');
		if (!panels) {
			const confirmed =
				typeof win.confirm === 'function'
					? win.confirm('You have unsaved changes. Leave this page and discard them?')
					: false;
			if (canNavigate({ dirty: editorState.dirty, confirmed })) {
				proceedAfterDiscard(pendingRoute);
			}
			return;
		}

		const opener = doc.activeElement;
		const backdrop = doc.createElement('div');
		backdrop.className = 'wm-doc-dialog-backdrop';

		const dialog = doc.createElement('div');
		dialog.className = 'wm-doc-dialog';
		dialog.setAttribute('role', 'dialog');
		dialog.setAttribute('aria-modal', 'true');
		dialog.setAttribute('aria-labelledby', 'wm-doc-unsaved-title');
		dialog.setAttribute('aria-describedby', 'wm-doc-unsaved-desc');

		const heading = doc.createElement('h2');
		heading.id = 'wm-doc-unsaved-title';
		heading.className = 'wm-doc-dialog-title';
		heading.textContent = 'Leave without saving?';

		const desc = doc.createElement('p');
		desc.id = 'wm-doc-unsaved-desc';
		desc.className = 'wm-doc-dialog-desc';
		desc.textContent =
			'This page has unsaved changes. Staying lets you save or publish them before leaving.';

		const actions = doc.createElement('div');
		actions.className = 'wm-doc-dialog-actions';

		const stayBtn = doc.createElement('button');
		stayBtn.type = 'button';
		stayBtn.className = 'wm-button wm-doc-btn';
		stayBtn.textContent = 'Keep editing';

		const discardBtn = doc.createElement('button');
		discardBtn.type = 'button';
		discardBtn.className = 'wm-button wm-doc-btn wm-doc-btn-danger';
		discardBtn.textContent = 'Discard changes';

		stayBtn.addEventListener('click', () => {
			closeDialog(true);
		});

		discardBtn.addEventListener('click', () => {
			closeDialog(false);
			if (canNavigate({ dirty: editorState.dirty, confirmed: true })) {
				proceedAfterDiscard(pendingRoute);
			}
		});

		backdrop.addEventListener('click', (event) => {
			if (event.target === backdrop) {
				closeDialog(true);
			}
		});

		const onKeyDown = (event) => {
			if (event.key === 'Escape') {
				event.preventDefault();
				event.stopPropagation();
				closeDialog(true);
				return;
			}
			if (event.key === 'Tab') {
				const focusables = [stayBtn, discardBtn];
				const idx = focusables.indexOf(doc.activeElement);
				if (event.shiftKey && (idx <= 0)) {
					event.preventDefault();
					focusables[focusables.length - 1].focus();
				} else if (!event.shiftKey && idx === focusables.length - 1) {
					event.preventDefault();
					focusables[0].focus();
				}
			}
		};

		actions.append(stayBtn, discardBtn);
		dialog.append(heading, desc, actions);
		backdrop.appendChild(dialog);
		panels.appendChild(backdrop);

		doc.addEventListener('keydown', onKeyDown, true);
		activeDialog = { backdrop, opener, onKeyDown };
		stayBtn.focus();
	}

	function notifyIframe(command, extra = {}) {
		if (!editorState.iframe || !editorState.iframe.contentWindow) {
			return;
		}
		try {
			editorState.iframe.contentWindow.postMessage(
				{ type: 'wp-mem:workspace', command, ...extra },
				win.location.origin
			);
		} catch {
			// Ignore detached iframe errors.
		}
	}

	function proceedAfterDiscard(nextRoute) {
		editorState.confirmed = true;
		editorState.dirty = false;
		notifyIframe('allow-unload');
		if (nextRoute && nextRoute.view) {
			app.go(nextRoute.view, Number(nextRoute.id) || 0);
		}
	}

	function resetEditorState() {
		if (editorState.savedFlashTimer) {
			win.clearTimeout(editorState.savedFlashTimer);
			editorState.savedFlashTimer = null;
		}
		editorState.active = false;
		editorState.isNew = false;
		editorState.pageId = 0;
		editorState.title = '';
		editorState.ancestors = [];
		editorState.status = '';
		editorState.nativeEditUrl = '';
		editorState.dirty = false;
		editorState.confirmed = false;
		editorState.saving = false;
		editorState.iframe = null;
	}

	// ---- Document-wide Find (#34) ----

	function clearFindHighlights() {
		if (findState.scopeEl) {
			const marks = Array.from(findState.scopeEl.querySelectorAll('mark.wm-doc-find-match'));
			for (const mark of marks) {
				const parent = mark.parentNode;
				if (!parent) {
					continue;
				}
				const textNode = doc.createTextNode(mark.textContent || '');
				parent.replaceChild(textNode, mark);
				parent.normalize();
			}
		}
		findState.matches = [];
		findState.activeIndex = null;
	}

	function updateFindUi() {
		if (!findState.barEl) {
			return;
		}
		const total = findState.matches.length;
		const hasQuery = findState.query.length > 0;

		if (findState.countEl) {
			if (!hasQuery) {
				findState.countEl.textContent = '';
			} else if (total === 0) {
				findState.countEl.textContent = 'No matches';
			} else {
				const active = (findState.activeIndex ?? 0) + 1;
				findState.countEl.textContent = `${active} of ${total}`;
			}
		}

		if (findState.prevBtn) {
			findState.prevBtn.disabled = total === 0;
		}
		if (findState.nextBtn) {
			findState.nextBtn.disabled = total === 0;
		}
		if (findState.toggleBtn) {
			findState.toggleBtn.setAttribute('aria-expanded', findState.open ? 'true' : 'false');
		}
	}

	function activateFindMatch(index) {
		const total = findState.matches.length;
		if (total === 0 || index === null) {
			findState.activeIndex = null;
			updateFindUi();
			return;
		}

		for (let i = 0; i < total; i += 1) {
			const el = findState.matches[i];
			if (i === index) {
				el.classList.add('wm-doc-find-match-active');
				el.setAttribute('aria-current', 'true');
			} else {
				el.classList.remove('wm-doc-find-match-active');
				el.removeAttribute('aria-current');
			}
		}

		findState.activeIndex = index;
		const activeEl = findState.matches[index];
		if (activeEl && typeof activeEl.scrollIntoView === 'function') {
			activeEl.scrollIntoView({
				behavior: prefersReducedMotion() ? 'auto' : 'smooth',
				block: 'center',
			});
		}
		updateFindUi();
	}

	function runDocumentFind(query) {
		clearFindHighlights();
		findState.query = String(query || '');

		if (!findState.query || !findState.scopeEl) {
			updateFindUi();
			return;
		}

		const SHOW_TEXT = typeof win.NodeFilter !== 'undefined' ? win.NodeFilter.SHOW_TEXT : 4;
		const walker = doc.createTreeWalker(findState.scopeEl, SHOW_TEXT, {
			acceptNode(node) {
				if (!node.nodeValue || !node.nodeValue.trim()) {
					return 2; // FILTER_REJECT
				}
				const parent = node.parentElement;
				if (!parent) {
					return 2;
				}
				if (parent.closest('.wm-doc-find, .wm-doc-meta, .wm-doc-empty-body, script, style')) {
					return 2;
				}
				return 1; // FILTER_ACCEPT
			},
		});

		const textNodes = [];
		let currentNode = walker.nextNode();
		while (currentNode) {
			textNodes.push(currentNode);
			currentNode = walker.nextNode();
		}

		const createdMarks = [];
		for (const node of textNodes) {
			const value = node.nodeValue || '';
			const hits = findTextMatches(value, findState.query);
			if (hits.length === 0) {
				continue;
			}

			const frag = doc.createDocumentFragment();
			let cursor = 0;
			for (const hit of hits) {
				if (hit.start > cursor) {
					frag.appendChild(doc.createTextNode(value.slice(cursor, hit.start)));
				}
				const mark = doc.createElement('mark');
				mark.className = 'wm-doc-find-match';
				mark.textContent = hit.text;
				frag.appendChild(mark);
				createdMarks.push(mark);
				cursor = hit.end;
			}
			if (cursor < value.length) {
				frag.appendChild(doc.createTextNode(value.slice(cursor)));
			}

			if (node.parentNode) {
				node.parentNode.replaceChild(frag, node);
			}
		}

		findState.matches = createdMarks;
		const nextIndex = stepMatchIndex(createdMarks.length, null, 'search');
		activateFindMatch(nextIndex);
	}

	function stepFind(direction) {
		if (!findState.open) {
			return;
		}
		if (findState.matches.length === 0 && findState.query) {
			runDocumentFind(findState.query);
			return;
		}
		const nextIdx = stepMatchIndex(findState.matches.length, findState.activeIndex, direction);
		activateFindMatch(nextIdx);
	}

	function openDocumentFind() {
		if (!findState.barEl) {
			return;
		}
		findState.open = true;
		findState.barEl.hidden = false;
		updateFindUi();
		if (findState.inputEl) {
			findState.inputEl.focus();
			findState.inputEl.select();
		}
	}

	function closeDocumentFind(restoreFocus = true) {
		clearFindHighlights();
		findState.open = false;
		findState.query = '';
		if (findState.inputEl) {
			findState.inputEl.value = '';
		}
		if (findState.barEl) {
			findState.barEl.hidden = true;
		}
		updateFindUi();
		if (restoreFocus && findState.toggleBtn && typeof findState.toggleBtn.focus === 'function') {
			findState.toggleBtn.focus();
		}
	}

	function resetFindRefs() {
		clearFindHighlights();
		findState.open = false;
		findState.query = '';
		findState.barEl = null;
		findState.inputEl = null;
		findState.countEl = null;
		findState.prevBtn = null;
		findState.nextBtn = null;
		findState.scopeEl = null;
	}

	function buildFindBar() {
		const bar = doc.createElement('div');
		bar.className = 'wm-doc-find';
		bar.setAttribute('role', 'search');
		bar.setAttribute('aria-label', 'Find in document');
		bar.hidden = true;

		const inputWrap = doc.createElement('div');
		inputWrap.className = 'wm-doc-find-input-wrap';
		inputWrap.appendChild(createIcon(doc, 'search'));

		const input = doc.createElement('input');
		input.type = 'search';
		input.className = 'wm-doc-find-input';
		input.placeholder = 'Find in page…';
		input.setAttribute('aria-label', 'Find text in current document');
		input.setAttribute('autocomplete', 'off');
		input.setAttribute('spellcheck', 'false');

		inputWrap.appendChild(input);

		const count = doc.createElement('span');
		count.className = 'wm-doc-find-count';
		count.setAttribute('aria-live', 'polite');

		const prevBtn = doc.createElement('button');
		prevBtn.type = 'button';
		prevBtn.className = 'wm-doc-find-btn';
		prevBtn.setAttribute('aria-label', 'Previous match');
		prevBtn.title = 'Previous match (Shift+Enter)';
		prevBtn.disabled = true;
		prevBtn.appendChild(createIcon(doc, 'up'));

		const nextBtn = doc.createElement('button');
		nextBtn.type = 'button';
		nextBtn.className = 'wm-doc-find-btn';
		nextBtn.setAttribute('aria-label', 'Next match');
		nextBtn.title = 'Next match (Enter)';
		nextBtn.disabled = true;
		nextBtn.appendChild(createIcon(doc, 'down'));

		const closeBtn = doc.createElement('button');
		closeBtn.type = 'button';
		closeBtn.className = 'wm-doc-find-btn';
		closeBtn.setAttribute('aria-label', 'Close find');
		closeBtn.title = 'Close (Escape)';
		closeBtn.appendChild(createIcon(doc, 'close'));

		input.addEventListener('input', () => {
			runDocumentFind(input.value);
		});

		input.addEventListener('keydown', (event) => {
			if (event.key === 'Enter') {
				event.preventDefault();
				stepFind(event.shiftKey ? 'previous' : 'next');
			} else if (event.key === 'Escape') {
				event.preventDefault();
				closeDocumentFind(true);
			}
		});

		prevBtn.addEventListener('click', () => stepFind('previous'));
		nextBtn.addEventListener('click', () => stepFind('next'));
		closeBtn.addEventListener('click', () => closeDocumentFind(true));

		bar.append(inputWrap, count, prevBtn, nextBtn, closeBtn);

		findState.barEl = bar;
		findState.inputEl = input;
		findState.countEl = count;
		findState.prevBtn = prevBtn;
		findState.nextBtn = nextBtn;

		return bar;
	}

	// ---- Rendering Helpers ----

	function renderLoading(message = 'Loading page…') {
		const content = getEl('wm-content');
		if (!content) {
			return;
		}
		content.replaceChildren();

		const shell = doc.createElement('div');
		shell.className = 'wm-doc-canvas wm-doc-loading';
		shell.setAttribute('role', 'status');
		shell.setAttribute('aria-live', 'polite');

		const titleBar = doc.createElement('div');
		titleBar.className = 'wm-doc-skeleton wm-doc-skeleton-title';
		const line1 = doc.createElement('div');
		line1.className = 'wm-doc-skeleton wm-doc-skeleton-line';
		const line2 = doc.createElement('div');
		line2.className = 'wm-doc-skeleton wm-doc-skeleton-line wm-doc-skeleton-short';
		const sr = doc.createElement('span');
		sr.className = 'screen-reader-text';
		sr.textContent = message;

		shell.append(titleBar, line1, line2, sr);
		content.appendChild(shell);
	}

	function renderUnavailable(reason = 'unavailable') {
		resetEditorState();
		resetFindRefs();
		clearOwnedToolbar();
		clearOwnedBreadcrumbs();

		const content = getEl('wm-content');
		if (!content) {
			return;
		}
		content.replaceChildren();

		const box = doc.createElement('section');
		box.className = 'wm-doc-empty';
		box.setAttribute('aria-labelledby', 'wm-doc-empty-heading');

		const iconWrap = doc.createElement('div');
		iconWrap.className = 'wm-doc-empty-icon';
		iconWrap.appendChild(createIcon(doc, 'lock'));

		const heading = doc.createElement('h1');
		heading.id = 'wm-doc-empty-heading';
		heading.className = 'wm-doc-empty-title';
		heading.textContent =
			reason === 'protected'
				? 'This page is password protected'
				: 'This page is not available';

		const desc = doc.createElement('p');
		desc.className = 'wm-doc-empty-text';
		desc.textContent =
			reason === 'protected'
				? 'You do not have access to view this protected page here.'
				: 'You may not have permission to view this page, or it may no longer exist.';

		const homeBtn = doc.createElement('button');
		homeBtn.type = 'button';
		homeBtn.className = 'wm-button wm-doc-btn';
		homeBtn.setAttribute('data-wm-action', 'home');
		homeBtn.textContent = 'Back to Home';

		box.append(iconWrap, heading, desc, homeBtn);
		content.appendChild(box);
	}

	function renderReadToolbar(page) {
		const toolbar = getEl('wm-toolbar');
		if (!toolbar) {
			return;
		}
		toolbar.replaceChildren();

		const findBtn = doc.createElement('button');
		findBtn.type = 'button';
		findBtn.className = 'wm-button wm-doc-btn';
		findBtn.setAttribute('aria-expanded', 'false');
		findBtn.setAttribute('aria-label', 'Find in page');
		findBtn.title = 'Find in page (Ctrl/Cmd+F)';
		findBtn.appendChild(createIcon(doc, 'search'));
		const findLabel = doc.createElement('span');
		findLabel.textContent = 'Find';
		findBtn.appendChild(findLabel);
		findBtn.addEventListener('click', () => {
			if (findState.open) {
				closeDocumentFind(false);
			} else {
				openDocumentFind();
			}
		});
		findState.toggleBtn = findBtn;
		toolbar.appendChild(findBtn);

		if (page.canEdit) {
			const editBtn = doc.createElement('button');
			editBtn.type = 'button';
			editBtn.className = 'wm-button wm-doc-btn wm-doc-btn-primary';
			editBtn.appendChild(createIcon(doc, 'edit'));
			const editLabel = doc.createElement('span');
			editLabel.textContent = 'Edit';
			editBtn.appendChild(editLabel);
			editBtn.addEventListener('click', () => {
				app.go('edit', Number(page.id));
			});
			toolbar.appendChild(editBtn);
		}
	}

	function renderEditorToolbar({ flashSaved = false } = {}) {
		const toolbar = getEl('wm-toolbar');
		if (!toolbar) {
			return;
		}
		toolbar.replaceChildren();

		const statusEl = doc.createElement('span');
		statusEl.className = 'wm-doc-status-pill';
		statusEl.setAttribute('aria-live', 'polite');

		if (editorState.saving) {
			statusEl.textContent = 'Saving…';
			statusEl.classList.add('wm-doc-status-saving');
		} else if (editorState.dirty) {
			statusEl.textContent = 'Unsaved changes';
			statusEl.classList.add('wm-doc-status-dirty');
		} else if (flashSaved) {
			statusEl.textContent = 'Saved';
			statusEl.classList.add('wm-doc-status-saved');
		} else if (editorState.status && editorState.status !== 'auto-draft') {
			statusEl.textContent =
				editorState.status === 'publish'
					? 'Published'
					: editorState.status.charAt(0).toUpperCase() + editorState.status.slice(1);
		} else if (editorState.isNew) {
			statusEl.textContent = 'New draft';
		}

		if (statusEl.textContent) {
			toolbar.appendChild(statusEl);
		}

		const doneBtn = doc.createElement('button');
		doneBtn.type = 'button';
		doneBtn.className = 'wm-button wm-doc-btn';
		doneBtn.appendChild(createIcon(doc, 'eye'));
		const doneLabel = doc.createElement('span');
		doneLabel.textContent = editorState.pageId > 0 && !editorState.isNew ? 'View page' : 'Done';
		doneBtn.appendChild(doneLabel);
		doneBtn.addEventListener('click', () => {
			if (editorState.pageId > 0 && !editorState.isNew) {
				app.go('read', editorState.pageId);
			} else {
				app.go('home', 0);
			}
		});
		toolbar.appendChild(doneBtn);

		if (
			editorState.nativeEditUrl &&
			isSafeSameOriginUrl(editorState.nativeEditUrl, win.location.origin)
		) {
			const nativeLink = doc.createElement('a');
			nativeLink.className = 'wm-button wm-doc-btn wm-doc-btn-subtle';
			nativeLink.href = editorState.nativeEditUrl;
			nativeLink.target = '_blank';
			nativeLink.rel = 'noopener noreferrer';
			nativeLink.title = 'Open in native WordPress editor';
			nativeLink.appendChild(createIcon(doc, 'external'));
			const label = doc.createElement('span');
			label.className = 'wm-doc-btn-label-desktop';
			label.textContent = 'WP Editor';
			nativeLink.appendChild(label);
			toolbar.appendChild(nativeLink);
		}
	}

	function renderReadDocument(page) {
		resetEditorState();
		resetFindRefs();

		const content = getEl('wm-content');
		if (!content) {
			return;
		}
		content.replaceChildren();

		const { fragment, html: safeHtml } = sanitizeHtmlToFragment(page.html || '', doc);

		const article = doc.createElement('article');
		article.className = 'wm-doc-canvas';

		const findBar = buildFindBar();
		article.appendChild(findBar);

		const header = doc.createElement('header');
		header.className = 'wm-doc-header';

		const badges = [];
		if (page.status && page.status !== 'publish') {
			badges.push(page.statusLabel || page.status);
		}
		if (page.passwordProtected) {
			badges.push('Password protected');
		}
		if (badges.length > 0) {
			const badgeRow = doc.createElement('div');
			badgeRow.className = 'wm-doc-badges';
			for (const badgeText of badges) {
				const badge = doc.createElement('span');
				badge.className = 'wm-doc-badge';
				badge.textContent = badgeText;
				badgeRow.appendChild(badge);
			}
			header.appendChild(badgeRow);
		}

		const titleEl = doc.createElement('h1');
		titleEl.className = 'wm-doc-title';
		if (!String(page.title || '').trim()) {
			titleEl.classList.add('wm-doc-title-untitled');
		}
		titleEl.textContent = displayTitle(page.title);
		header.appendChild(titleEl);

		const metaParts = [];
		if (page.authorName) {
			metaParts.push(page.authorName);
		}
		if (page.modifiedFormatted) {
			metaParts.push(`Updated ${page.modifiedFormatted}`);
		}
		if (metaParts.length > 0) {
			const metaEl = doc.createElement('div');
			metaEl.className = 'wm-doc-meta';
			metaEl.textContent = metaParts.join(' · ');
			header.appendChild(metaEl);
		}

		article.appendChild(header);

		const bodyEl = doc.createElement('div');
		bodyEl.className = 'wm-doc-body';

		if (safeHtml.trim()) {
			bodyEl.appendChild(fragment);
		} else {
			const emptyBody = doc.createElement('div');
			emptyBody.className = 'wm-doc-empty-body';
			const p = doc.createElement('p');
			p.textContent = 'This page has no content yet.';
			emptyBody.appendChild(p);
			if (page.canEdit) {
				const startBtn = doc.createElement('button');
				startBtn.type = 'button';
				startBtn.className = 'wm-button wm-doc-btn';
				startBtn.textContent = 'Start writing';
				startBtn.addEventListener('click', () => {
					app.go('edit', Number(page.id));
				});
				emptyBody.appendChild(startBtn);
			}
			bodyEl.appendChild(emptyBody);
		}

		// Keep in-page section anchor links smooth without replacing the workspace hash route.
		bodyEl.addEventListener('click', (event) => {
			const link = event.target && event.target.closest ? event.target.closest('a[href]') : null;
			if (!link) {
				return;
			}
			const href = link.getAttribute('href') || '';
			if (href.startsWith('#') && href.length > 1 && !href.startsWith('#/')) {
				const targetId = href.slice(1);
				const target = bodyEl.querySelector(`#${CSS && CSS.escape ? CSS.escape(targetId) : targetId}`);
				if (target) {
					event.preventDefault();
					target.scrollIntoView({
						behavior: prefersReducedMotion() ? 'auto' : 'smooth',
						block: 'start',
					});
				}
			}
		});

		article.appendChild(bodyEl);

		if (Array.isArray(page.children) && page.children.length > 0) {
			const childSection = doc.createElement('section');
			childSection.className = 'wm-doc-children';
			childSection.setAttribute('aria-label', 'Subpages');

			const childHeading = doc.createElement('h2');
			childHeading.className = 'wm-doc-children-heading';
			childHeading.textContent = 'Subpages';
			childSection.appendChild(childHeading);

			const childList = doc.createElement('ul');
			childList.className = 'wm-doc-children-list';
			for (const child of page.children) {
				const li = doc.createElement('li');
				const btn = doc.createElement('button');
				btn.type = 'button';
				btn.className = 'wm-doc-child-row';
				btn.appendChild(createIcon(doc, 'page'));
				const span = doc.createElement('span');
				span.textContent = displayTitle(child.title);
				btn.appendChild(span);
				btn.addEventListener('click', () => {
					app.go('read', Number(child.id));
				});
				li.appendChild(btn);
				childList.appendChild(li);
			}
			childSection.appendChild(childList);
			article.appendChild(childSection);
		}

		content.appendChild(article);
		findState.scopeEl = article;

		renderBreadcrumbs(page.ancestors, page.title, { dirty: false, isNew: false });
		renderReadToolbar(page);

		// Do not let a rendered document redirect a checklist update to a different post.
		for (const task of bodyEl.querySelectorAll('[data-wp-mem-checklist]')) {
			if (!page.canEdit || Number(task.dataset.postId) !== Number(page.id)) {
				task.dataset.editable = 'false';
				for (const input of task.querySelectorAll('input')) input.disabled = true;
			}
		}
		doc.dispatchEvent(new CustomEvent('wp-mem:document-rendered'));
		app.emit('page', {
			id: Number(page.id),
			title: String(page.title || ''),
			canEdit: Boolean(page.canEdit),
			html: safeHtml,
			editUrl: page.editUrl || '',
			ancestors: Array.isArray(page.ancestors) ? page.ancestors : [],
		});
	}

	function mountEmbeddedEditor({ pageId, title, ancestors, status, editUrl, nativeEditUrl, isNew }) {
		resetEditorState();
		resetFindRefs();

		if (!isSafeSameOriginUrl(editUrl, win.location.origin)) {
			renderUnavailable('unavailable');
			return;
		}

		const content = getEl('wm-content');
		if (!content) {
			return;
		}
		content.replaceChildren();

		editorState.active = true;
		editorState.isNew = Boolean(isNew);
		editorState.pageId = Number(pageId) || 0;
		editorState.title = String(title || '');
		editorState.ancestors = Array.isArray(ancestors) ? ancestors : [];
		editorState.status = String(status || '');
		editorState.nativeEditUrl = String(nativeEditUrl || '');
		editorState.dirty = false;
		editorState.confirmed = false;

		const shell = doc.createElement('div');
		shell.className = 'wm-doc-editor-shell';

		const loadingBanner = doc.createElement('div');
		loadingBanner.className = 'wm-doc-editor-loading';
		loadingBanner.setAttribute('role', 'status');
		loadingBanner.textContent = 'Opening WordPress block editor…';

		const iframe = doc.createElement('iframe');
		iframe.className = 'wm-doc-editor-frame';
		iframe.title = isNew ? 'Create new page' : `Edit ${displayTitle(title)}`;
		iframe.src = editUrl;

		iframe.addEventListener('load', () => {
			loadingBanner.hidden = true;
		});

		editorState.iframe = iframe;

		shell.append(loadingBanner, iframe);
		content.appendChild(shell);

		renderBreadcrumbs(editorState.ancestors, editorState.title, {
			dirty: false,
			isNew: editorState.isNew,
		});
		renderEditorToolbar();
	}

	function mountFallbackEditor(page) {
		resetEditorState();
		resetFindRefs();

		const content = getEl('wm-content');
		if (!content) {
			return;
		}
		content.replaceChildren();

		editorState.active = true;
		editorState.isNew = false;
		editorState.pageId = Number(page.id);
		editorState.title = String(page.title || '');
		editorState.ancestors = Array.isArray(page.ancestors) ? page.ancestors : [];
		editorState.status = String(page.status || '');

		const form = doc.createElement('form');
		form.className = 'wm-doc-canvas wm-doc-fallback-editor';

		const titleInput = doc.createElement('input');
		titleInput.type = 'text';
		titleInput.className = 'wm-doc-fallback-title';
		titleInput.value = page.title || '';
		titleInput.placeholder = 'Untitled';
		titleInput.setAttribute('aria-label', 'Page title');

		const bodyInput = doc.createElement('textarea');
		bodyInput.className = 'wm-doc-fallback-body';
		bodyInput.value = page.rawContent || '';
		bodyInput.rows = 18;
		bodyInput.placeholder = 'Write your page content…';
		bodyInput.setAttribute('aria-label', 'Page content');

		const footer = doc.createElement('div');
		footer.className = 'wm-doc-fallback-actions';

		const saveBtn = doc.createElement('button');
		saveBtn.type = 'submit';
		saveBtn.className = 'wm-button wm-doc-btn wm-doc-btn-primary';
		saveBtn.textContent = 'Save changes';

		const markDirty = () => {
			editorState.dirty = true;
			editorState.title = titleInput.value;
			renderBreadcrumbs(editorState.ancestors, editorState.title, { dirty: true });
			renderEditorToolbar();
		};

		titleInput.addEventListener('input', markDirty);
		bodyInput.addEventListener('input', markDirty);

		form.addEventListener('submit', async (event) => {
			event.preventDefault();
			editorState.saving = true;
			saveBtn.disabled = true;
			renderEditorToolbar();
			try {
				const updated = await app.api(`/document/${page.id}`, {
					method: 'POST',
					data: {
						title: titleInput.value,
						content: bodyInput.value,
					},
				});
				editorState.saving = false;
				editorState.dirty = false;
				editorState.title = updated.title || '';
				editorState.ancestors = updated.ancestors || editorState.ancestors;
				renderBreadcrumbs(editorState.ancestors, editorState.title, { dirty: false });
				renderEditorToolbar({ flashSaved: true });
				app.emit('pages-changed', { id: Number(updated.id), title: updated.title || '' });
				app.emit('page', {
					id: Number(updated.id),
					title: String(updated.title || ''),
					canEdit: Boolean(updated.canEdit),
					html: updated.html || '',
					editUrl: updated.editUrl || '',
					ancestors: Array.isArray(updated.ancestors) ? updated.ancestors : [],
				});
				app.notice('Page saved.', 'info');
			} catch (err) {
				editorState.saving = false;
				renderEditorToolbar();
				app.notice((err && err.message) || 'Could not save changes.', 'error');
			} finally {
				saveBtn.disabled = false;
			}
		});

		footer.appendChild(saveBtn);
		form.append(titleInput, bodyInput, footer);
		content.appendChild(form);

		renderBreadcrumbs(editorState.ancestors, editorState.title, { dirty: false });
		renderEditorToolbar();
	}

	async function fetchPage(pageId) {
		if (prefetchedPage && prefetchedPage.id === pageId && Date.now() - prefetchedPage.at < 2000) {
			const cached = prefetchedPage.data;
			prefetchedPage = null;
			return cached;
		}
		return app.api(`/document/${pageId}`);
	}

	// ---- Route Handlers ----

	async function handleReadRoute({ id }) {
		const seq = ++requestSeq;
		const pageId = Number(id) || 0;

		if (pageId <= 0) {
			renderUnavailable('unavailable');
			return;
		}

		renderLoading('Loading page…');

		try {
			const data = await fetchPage(pageId);
			if (seq !== requestSeq) {
				return;
			}
			const resolved = documentRoute({
				pageId: data && data.id ? data.id : pageId,
				canRead: Boolean(data && data.id),
				canEdit: Boolean(data && data.canEdit),
				mode: 'read',
			});
			if (resolved.view === 'unavailable') {
				renderUnavailable('unavailable');
				return;
			}
			renderReadDocument(data);
		} catch (err) {
			if (seq !== requestSeq) {
				return;
			}
			const code = err && err.code ? String(err.code) : '';
			renderUnavailable(code === 'wp_mem_document_protected' ? 'protected' : 'unavailable');
		}
	}

	async function handleEditRoute({ id }) {
		const seq = ++requestSeq;
		const pageId = Number(id) || 0;

		if (pageId <= 0) {
			renderUnavailable('unavailable');
			return;
		}

		renderLoading('Preparing editor…');

		try {
			const data = await fetchPage(pageId);
			if (seq !== requestSeq) {
				return;
			}

			const resolved = documentRoute({
				pageId: data && data.id ? data.id : pageId,
				canRead: Boolean(data && data.id),
				canEdit: Boolean(data && data.canEdit),
				mode: 'edit',
			});

			if (resolved.view === 'unavailable') {
				renderUnavailable('unavailable');
				return;
			}

			if (resolved.view === 'read') {
				// Reader requested edit route: hand off cleanly to reading view without exposing an editor.
				prefetchedPage = { id: resolved.pageId, data, at: Date.now() };
				app.go('read', resolved.pageId);
				return;
			}

			if (data.editUrl) {
				mountEmbeddedEditor({
					pageId: data.id,
					title: data.title,
					ancestors: data.ancestors,
					status: data.status,
					editUrl: data.editUrl,
					nativeEditUrl: data.nativeEditUrl || '',
					isNew: false,
				});
			} else {
				mountFallbackEditor(data);
			}

			const { html: safeHtml } = sanitizeHtmlToFragment(data.html || '', doc);
			app.emit('page', {
				id: Number(data.id),
				title: String(data.title || ''),
				canEdit: true,
				html: safeHtml,
				editUrl: data.editUrl || '',
				ancestors: Array.isArray(data.ancestors) ? data.ancestors : [],
			});
		} catch (err) {
			if (seq !== requestSeq) {
				return;
			}
			const code = err && err.code ? String(err.code) : '';
			renderUnavailable(code === 'wp_mem_document_protected' ? 'protected' : 'unavailable');
		}
	}

	async function handleNewRoute({ id }) {
		const seq = ++requestSeq;
		const parentId = Number(id) || 0;

		if (app.config && app.config.canCreate === false) {
			renderUnavailable('unavailable');
			app.notice('You do not have permission to create pages.', 'error');
			return;
		}

		renderLoading('Creating new page…');

		try {
			const path = parentId > 0 ? `/document/new?parent=${parentId}` : '/document/new';
			const data = await app.api(path);
			if (seq !== requestSeq) {
				return;
			}
			if (!data || !data.canCreate || !data.editUrl) {
				renderUnavailable('unavailable');
				return;
			}

			mountEmbeddedEditor({
				pageId: 0,
				title: '',
				ancestors: Array.isArray(data.ancestors) ? data.ancestors : [],
				status: 'auto-draft',
				editUrl: data.editUrl,
				nativeEditUrl: data.nativeEditUrl || '',
				isNew: true,
			});
		} catch {
			if (seq !== requestSeq) {
				return;
			}
			renderUnavailable('unavailable');
		}
	}

	// ---- Embedded Editor Message Bridge ----

	function syncHashToEditId(newId) {
		if (!newId || newId <= 0) {
			return;
		}
		const targetHash = `#/edit/${newId}`;
		if (win.location.hash !== targetHash && win.history && typeof win.history.replaceState === 'function') {
			win.history.replaceState(null, '', targetHash);
		}
		if (app.route && typeof app.route === 'object') {
			app.route.view = 'edit';
			app.route.id = newId;
		}
		if (app.config && app.config.adminUrl) {
			editorState.nativeEditUrl = `${app.config.adminUrl}post.php?post=${newId}&action=edit`;
		}
	}

	async function refreshSavedMetadata(savedId) {
		try {
			const data = await app.api(`/document/${savedId}`);
			if (!editorState.active || editorState.pageId !== savedId) {
				return;
			}
			editorState.title = String(data.title || editorState.title);
			editorState.ancestors = Array.isArray(data.ancestors) ? data.ancestors : editorState.ancestors;
			editorState.status = String(data.status || editorState.status);
			editorState.nativeEditUrl = String(data.nativeEditUrl || editorState.nativeEditUrl);

			renderBreadcrumbs(editorState.ancestors, editorState.title, {
				dirty: editorState.dirty,
				isNew: false,
			});

			const { html: safeHtml } = sanitizeHtmlToFragment(data.html || '', doc);
			app.emit('page', {
				id: Number(data.id),
				title: String(data.title || ''),
				canEdit: Boolean(data.canEdit),
				html: safeHtml,
				editUrl: data.editUrl || '',
				ancestors: editorState.ancestors,
			});
		} catch {
			// Metadata refresh is best-effort; breadcrumbs already show the saved title.
		}
	}

	function handleEditorMessage(event) {
		if (event.origin !== win.location.origin) {
			return;
		}
		if (!editorState.active || !editorState.iframe || event.source !== editorState.iframe.contentWindow) {
			return;
		}

		const msg = event.data;
		if (!msg || msg.type !== 'wp-mem:editor') {
			return;
		}

		const nextId = Number(msg.postId) || editorState.pageId;

		if (msg.event === 'ready') {
			const loader = root.querySelector('.wm-doc-editor-loading');
			if (loader) {
				loader.hidden = true;
			}
			if (nextId > 0) {
				editorState.pageId = nextId;
			}
			if (typeof msg.title === 'string' && msg.title.trim()) {
				editorState.title = msg.title;
			}
			if (typeof msg.status === 'string' && msg.status) {
				editorState.status = msg.status;
			}
			editorState.dirty = Boolean(msg.isDirty);
			renderBreadcrumbs(editorState.ancestors, editorState.title, {
				dirty: editorState.dirty,
				isNew: editorState.isNew,
			});
			renderEditorToolbar();
			return;
		}

		if (msg.event === 'id-change') {
			if (nextId > 0) {
				editorState.pageId = nextId;
				editorState.isNew = false;
				syncHashToEditId(nextId);
			}
			if (typeof msg.title === 'string') {
				editorState.title = msg.title;
			}
			if (typeof msg.status === 'string') {
				editorState.status = msg.status;
			}
			editorState.dirty = Boolean(msg.isDirty);
			renderBreadcrumbs(editorState.ancestors, editorState.title, {
				dirty: editorState.dirty,
				isNew: false,
			});
			renderEditorToolbar();
			if (nextId > 0) {
				app.emit('pages-changed', { id: nextId, title: editorState.title });
			}
			return;
		}

		if (msg.event === 'saved') {
			editorState.saving = false;
			editorState.dirty = Boolean(msg.isDirty);
			editorState.confirmed = false;
			if (nextId > 0) {
				editorState.pageId = nextId;
				editorState.isNew = false;
				syncHashToEditId(nextId);
			}
			if (typeof msg.title === 'string') {
				editorState.title = msg.title;
			}
			if (typeof msg.status === 'string' && msg.status) {
				editorState.status = msg.status;
			}

			renderBreadcrumbs(editorState.ancestors, editorState.title, {
				dirty: editorState.dirty,
				isNew: false,
			});
			renderEditorToolbar({ flashSaved: true });

			if (editorState.savedFlashTimer) {
				win.clearTimeout(editorState.savedFlashTimer);
			}
			editorState.savedFlashTimer = win.setTimeout(() => {
				editorState.savedFlashTimer = null;
				if (editorState.active) {
					renderEditorToolbar();
				}
			}, 2600);

			if (editorState.pageId > 0) {
				app.emit('pages-changed', { id: editorState.pageId, title: editorState.title });
				refreshSavedMetadata(editorState.pageId);
			}
			app.notice('Page saved.', 'info');
			return;
		}

		if (msg.event === 'state') {
			editorState.dirty = Boolean(msg.isDirty);
			editorState.saving = Boolean(msg.isSaving);
			if (typeof msg.status === 'string' && msg.status) {
				editorState.status = msg.status;
			}
			if (typeof msg.title === 'string' && msg.title !== editorState.title) {
				editorState.title = msg.title;
			}
			renderBreadcrumbs(editorState.ancestors, editorState.title, {
				dirty: editorState.dirty,
				isNew: editorState.isNew,
			});
			renderEditorToolbar();
		}
	}

	// ---- Navigation Guard, Lifecycle, Keyboard Shortcuts ----

	app.guard((nextRoute) => {
		if (!editorState.active) {
			return canNavigate({ dirty: false, confirmed: false });
		}
		if (
			nextRoute &&
			nextRoute.view === 'edit' &&
			Number(nextRoute.id) === editorState.pageId &&
			editorState.pageId > 0
		) {
			return true;
		}
		if (canNavigate({ dirty: editorState.dirty, confirmed: editorState.confirmed })) {
			return true;
		}
		openUnsavedDialog(nextRoute);
		return false;
	});

	app.on('route', (nextRoute) => {
		closeDialog(false);
		const view = nextRoute && nextRoute.view ? String(nextRoute.view) : '';
		const isDocView = view === 'read' || view === 'edit' || view === 'new';
		if (!isDocView) {
			requestSeq += 1;
			resetEditorState();
			resetFindRefs();
			clearOwnedToolbar();
			clearOwnedBreadcrumbs();
		} else if (view === 'read') {
			resetEditorState();
		} else {
			resetFindRefs();
		}
	});

	win.addEventListener('message', handleEditorMessage);

	win.addEventListener('beforeunload', (event) => {
		if (editorState.active && !canNavigate({ dirty: editorState.dirty, confirmed: editorState.confirmed })) {
			event.preventDefault();
			event.returnValue = '';
		}
	});

	doc.addEventListener('keydown', (event) => {
		const isFindShortcut =
			(event.metaKey || event.ctrlKey) &&
			!event.altKey &&
			!event.shiftKey &&
			event.key.toLowerCase() === 'f';

		if (isFindShortcut && app.route && app.route.view === 'read' && findState.barEl) {
			event.preventDefault();
			openDocumentFind();
		}
	});

	app.register('read', handleReadRoute);
	app.register('edit', handleEditRoute);
	app.register('new', handleNewRoute);
}
