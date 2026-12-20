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
 * Extract a decoded in-document anchor ID from a URL hash fragment.
 * Workspace hash routes (`#/...`) and empty fragments return an empty string.
 *
 * @param {string} hash
 * @returns {string}
 */
export function parseDocumentAnchor(hash) {
	if (typeof hash !== 'string' || !hash.startsWith('#') || hash.startsWith('#/')) {
		return '';
	}
	const raw = hash.slice(1);
	if (!raw) {
		return '';
	}
	try {
		return decodeURIComponent(raw).trim();
	} catch {
		return raw.trim();
	}
}

/**
 * Find an anchor target element strictly within the rendered document body.
 *
 * @param {Element|null|undefined} container
 * @param {string} anchor
 * @returns {Element|null}
 */
export function findAnchorTarget(container, anchor) {
	if (!container || typeof anchor !== 'string') {
		return null;
	}
	const id = anchor.trim();
	if (!id) {
		return null;
	}
	if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
		try {
			return container.querySelector('#' + CSS.escape(id));
		} catch {
			// Fall back to direct attribute matching below.
		}
	}
	for (const element of container.querySelectorAll('[id]')) {
		if (element.getAttribute('id') === id) {
			return element;
		}
	}
	return null;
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
export function sanitizeHtmlToFragment(rawHtml, doc) {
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
