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

const ELEMENT_NODE = 1;
const TEXT_NODE = 3;
const SHOW_TEXT = 4;
const FILTER_ACCEPT = 1;
const FILTER_REJECT = 2;

function isInsideFindBar(node) {
	if (!node) {
		return false;
	}
	const element = node.nodeType === ELEMENT_NODE ? node : node.parentElement;
	return Boolean(element?.closest?.('.wm-find'));
}

function elementPath(element, root) {
	const path = [];
	let current = element;
	while (current && current !== root) {
		const parent = current.parentElement;
		if (!parent) {
			return null;
		}
		let index = 0;
		let sibling = current.previousElementSibling;
		while (sibling) {
			index += 1;
			sibling = sibling.previousElementSibling;
		}
		path.push(index);
		current = parent;
	}
	if (current !== root) {
		return null;
	}
	path.reverse();
	return path;
}

/**
 * Serialize a DOM boundary point inside `root` into a highlight-resilient descriptor
 * anchored on its containing Element, non-Find Element sibling slot, and text offset.
 *
 * @param {Node|null} node
 * @param {number} offset
 * @param {Element|null} root
 * @returns {{ kind: 'text'|'element', element: Element, path: number[], slot: number, textOffset: number }|null}
 */
export function captureDomPoint(node, offset, root) {
	if (!node || !root || !root.contains(node)) {
		return null;
	}

	if (node.nodeType === TEXT_NODE) {
		const rawParent = node.parentNode;
		if (!rawParent || rawParent.nodeType !== ELEMENT_NODE || !root.contains(rawParent)) {
			return null;
		}
		const parent = /** @type {Element} */ (rawParent);
		const path = elementPath(parent, root);
		if (!path) {
			return null;
		}
		let slot = 0;
		let textOffset = 0;
		let found = false;
		for (const child of parent.childNodes) {
			if (child === node) {
				found = true;
				break;
			}
			if (child.nodeType === ELEMENT_NODE) {
				slot += 1;
				textOffset = 0;
			} else if (child.nodeType === TEXT_NODE) {
				textOffset += /** @type {Text} */ (child).data.length;
			}
		}
		if (!found) {
			return null;
		}
		const clamped = Math.max(0, Math.min(Number(offset) || 0, /** @type {Text} */ (node).data.length));
		return {
			kind: 'text',
			element: parent,
			path,
			slot,
			textOffset: textOffset + clamped,
		};
	}

	if (node.nodeType === ELEMENT_NODE) {
		const parent = /** @type {Element} */ (node);
		const path = elementPath(parent, root);
		if (!path) {
			return null;
		}
		const limit = Math.max(0, Math.min(Number(offset) || 0, parent.childNodes.length));
		let slot = 0;
		let textOffset = 0;
		let sawText = false;
		for (let i = 0; i < limit; i += 1) {
			const child = parent.childNodes[i];
			if (child.nodeType === ELEMENT_NODE) {
				slot += 1;
				textOffset = 0;
				sawText = false;
			} else if (child.nodeType === TEXT_NODE) {
				textOffset += /** @type {Text} */ (child).data.length;
				sawText = true;
			}
		}
		return {
			kind: sawText ? 'text' : 'element',
			element: parent,
			path,
			slot,
			textOffset,
		};
	}

	return null;
}

/**
 * Resolve a previously captured DOM boundary point back to a live (node, offset)
 * inside `root` after temporary highlight markup has been removed and normalized.
 *
 * @param {{ kind: 'text'|'element', element?: Element, path?: number[], slot: number, textOffset: number }|null} point
 * @param {Element|null} root
 * @returns {{ node: Node, offset: number }|null}
 */
export function resolveDomPoint(point, root) {
	if (!point || !root) {
		return null;
	}

	let parent = null;
	if (point.element) {
		if (!root.contains(point.element)) {
			return null;
		}
		parent = point.element;
	} else if (Array.isArray(point.path)) {
		parent = root;
		for (const index of point.path) {
			if (!parent?.children || index < 0 || index >= parent.children.length) {
				return null;
			}
			parent = parent.children[index];
		}
	}

	if (!parent || parent.nodeType !== ELEMENT_NODE || !root.contains(parent)) {
		return null;
	}

	const children = parent.childNodes;
	let seenElements = 0;
	let slotStart = point.slot === 0 ? 0 : -1;
	let slotEnd = children.length;

	for (let i = 0; i < children.length; i += 1) {
		if (children[i].nodeType === ELEMENT_NODE) {
			seenElements += 1;
			if (seenElements === point.slot) {
				slotStart = i + 1;
			} else if (seenElements === point.slot + 1) {
				slotEnd = i;
				break;
			}
		}
	}

	if (slotStart === -1) {
		return null;
	}

	if (point.kind === 'element') {
		return { node: parent, offset: slotStart };
	}

	let remaining = Math.max(0, Number(point.textOffset) || 0);
	let lastText = null;
	for (let i = slotStart; i < slotEnd; i += 1) {
		const child = children[i];
		if (child.nodeType !== TEXT_NODE) {
			continue;
		}
		lastText = child;
		if (remaining <= child.data.length) {
			return { node: child, offset: remaining };
		}
		remaining -= child.data.length;
	}

	if (lastText) {
		return { node: lastText, offset: lastText.data.length };
	}

	return { node: parent, offset: slotStart };
}

/**
 * Wrap all case-insensitive non-overlapping matches of `query` inside `root`
 * with temporary <mark> elements, skipping interactive controls and embeds.
 *
 * @param {Element|null} root
 * @param {string} query
 * @returns {HTMLElement[]}
 */
export function highlightMatches(root, query) {
	if (!root || !query) {
		return [];
	}
	const doc = root.ownerDocument;
	if (!doc || typeof doc.createTreeWalker !== 'function') {
		return [];
	}

	const marks = [];
	const walker = doc.createTreeWalker(root, SHOW_TEXT, {
		acceptNode: (node) =>
			node.parentElement?.closest?.('button, input, textarea, object, [data-wp-mem-embed-db], .wm-code-block__bar')
				? FILTER_REJECT
				: FILTER_ACCEPT,
	});
	const nodes = [];
	while (walker.nextNode()) {
		nodes.push(walker.currentNode);
	}

	for (const node of nodes) {
		const ranges = findTextMatches(node.data, query);
		if (!ranges.length) {
			continue;
		}
		const fragment = doc.createDocumentFragment();
		let start = 0;
		for (const range of ranges) {
			if (range.start > start) {
				fragment.append(node.data.slice(start, range.start));
			}
			const mark = doc.createElement('mark');
			mark.textContent = range.text;
			marks.push(mark);
			fragment.append(mark);
			start = range.end;
		}
		if (start < node.data.length) {
			fragment.append(node.data.slice(start));
		}
		node.replaceWith(fragment);
	}

	return marks;
}

/**
 * Remove temporary <mark> elements created by highlightMatches and normalize parent text nodes.
 *
 * @param {HTMLElement[]} marks
 */
export function clearHighlights(marks) {
	if (!Array.isArray(marks) || !marks.length) {
		return;
	}
	const parents = new Set();
	for (const mark of marks) {
		const parent = mark?.parentNode;
		if (!parent) {
			continue;
		}
		mark.replaceWith(mark.textContent);
		parents.add(parent);
	}
	for (const parent of parents) {
		if (typeof parent.normalize === 'function') {
			parent.normalize();
		}
	}
}

function captureInputSelection(element) {
	if (!element || (element.tagName !== 'INPUT' && element.tagName !== 'TEXTAREA')) {
		return null;
	}
	try {
		if (typeof element.selectionStart !== 'number' || typeof element.selectionEnd !== 'number') {
			return null;
		}
		return {
			start: element.selectionStart,
			end: element.selectionEnd,
			direction: element.selectionDirection || 'none',
		};
	} catch {
		return null;
	}
}

function captureDomSelection(scope, win) {
	if (!scope || !win || typeof win.getSelection !== 'function') {
		return null;
	}
	const selection = win.getSelection();
	if (!selection || !selection.rangeCount) {
		return null;
	}
	let anchorNode = selection.anchorNode;
	let anchorOffset = selection.anchorOffset;
	let focusNode = selection.focusNode;
	let focusOffset = selection.focusOffset;
	if (!anchorNode || !focusNode) {
		if (typeof selection.getRangeAt !== 'function') {
			return null;
		}
		const range = selection.getRangeAt(0);
		if (!range) {
			return null;
		}
		anchorNode = range.startContainer;
		anchorOffset = range.startOffset;
		focusNode = range.endContainer;
		focusOffset = range.endOffset;
	}
	if (isInsideFindBar(anchorNode) || isInsideFindBar(focusNode)) {
		return null;
	}
	const anchor = captureDomPoint(anchorNode, anchorOffset, scope);
	const focus = captureDomPoint(focusNode, focusOffset, scope);
	if (!anchor || !focus) {
		return null;
	}
	return { anchor, focus };
}

function captureScrollPositions(root, win) {
	const containers = [];
	let current = root;
	while (current) {
		containers.push({
			element: current,
			top: current.scrollTop || 0,
			left: current.scrollLeft || 0,
		});
		current = current.parentElement;
	}
	return {
		containers,
		windowX: typeof win?.scrollX === 'number' ? win.scrollX : 0,
		windowY: typeof win?.scrollY === 'number' ? win.scrollY : 0,
	};
}

function isPointAfter(a, b, doc) {
	if (a.node === b.node) {
		return a.offset > b.offset;
	}
	if (doc && typeof doc.createRange === 'function') {
		try {
			const probe = doc.createRange();
			probe.setStart(a.node, a.offset);
			if (typeof probe.comparePoint === 'function') {
				return probe.comparePoint(b.node, b.offset) < 0;
			}
		} catch {
			// Fall back to document position flags.
		}
	}
	if (typeof a.node.compareDocumentPosition === 'function') {
		return Boolean(a.node.compareDocumentPosition(b.node) & 2);
	}
	return false;
}

/**
 * Capture reader selection or caret, focused element (with text input range),
 * and ancestor/window scroll positions before opening Find in page (#34).
 *
 * @param {{ root?: Element|null, scope?: Element|null, doc?: Document, win?: Window, pageId?: number, trigger?: Element|null, fallbackFocus?: Element|null }} options
 */
export function captureFindContext(options = {}) {
	const root = options.root || null;
	const scope = options.scope || root;
	const doc = options.doc || root?.ownerDocument || scope?.ownerDocument || null;
	const win = options.win || doc?.defaultView || null;
	const trigger = options.trigger || null;
	const fallbackFocus = options.fallbackFocus || null;

	const active = doc?.activeElement || null;
	const meaningfulActive =
		active &&
		active !== doc.body &&
		active !== doc.documentElement &&
		!isInsideFindBar(active)
			? active
			: null;
	const focusTarget =
		meaningfulActive || (trigger && !isInsideFindBar(trigger) ? trigger : null);
	const inputSelection = meaningfulActive ? captureInputSelection(meaningfulActive) : null;
	const domSelection = inputSelection ? null : captureDomSelection(scope, win);
	const scroll = captureScrollPositions(root || scope, win);

	return {
		pageId: options.pageId,
		focusTarget,
		fallbackFocus: fallbackFocus && !isInsideFindBar(fallbackFocus) ? fallbackFocus : null,
		inputSelection,
		domSelection,
		scroll,
	};
}

/**
 * Restore reader focus, selection or caret, and scroll positions on Find close
 * after temporary highlights have been removed (#34).
 *
 * Never carries selection, focus, or scroll across pages or detached DOM.
 *
 * @param {Record<string, any> | null} snapshot
 * @param {{ root?: Element|null, scope?: Element|null, doc?: Document, win?: Window, pageId?: number }} [options]
 * @returns {boolean}
 */
export function restoreFindContext(snapshot, options = {}) {
	if (!snapshot) {
		return false;
	}
	const root = options.root || null;
	const scope = options.scope || root;
	const doc = options.doc || root?.ownerDocument || scope?.ownerDocument || null;
	const win = options.win || doc?.defaultView || null;

	if (
		snapshot.pageId !== undefined &&
		options.pageId !== undefined &&
		snapshot.pageId !== options.pageId
	) {
		return false;
	}
	if (root && !root.isConnected) {
		return false;
	}
	if (scope && !scope.isConnected) {
		return false;
	}

	let restored = false;

	const focusEl =
		snapshot.focusTarget && snapshot.focusTarget.isConnected
			? snapshot.focusTarget
			: snapshot.fallbackFocus && snapshot.fallbackFocus.isConnected
				? snapshot.fallbackFocus
				: null;

	if (focusEl && typeof focusEl.focus === 'function') {
		try {
			focusEl.focus({ preventScroll: true });
		} catch {
			focusEl.focus();
		}
		restored = true;
		if (snapshot.inputSelection && typeof focusEl.setSelectionRange === 'function') {
			try {
				focusEl.setSelectionRange(
					snapshot.inputSelection.start,
					snapshot.inputSelection.end,
					snapshot.inputSelection.direction || 'none'
				);
			} catch {
				// Ignore input types that reject selection ranges.
			}
		}
	}

	if (snapshot.domSelection && !snapshot.inputSelection && scope && win) {
		const anchor = resolveDomPoint(snapshot.domSelection.anchor, scope);
		const focus = resolveDomPoint(snapshot.domSelection.focus, scope);
		const selection = win.getSelection?.();
		if (anchor && focus && selection) {
			if (typeof selection.setBaseAndExtent === 'function') {
				selection.setBaseAndExtent(anchor.node, anchor.offset, focus.node, focus.offset);
			} else if (doc && typeof doc.createRange === 'function') {
				const range = doc.createRange();
				const backwards = isPointAfter(anchor, focus, doc);
				const start = backwards ? focus : anchor;
				const end = backwards ? anchor : focus;
				range.setStart(start.node, start.offset);
				range.setEnd(end.node, end.offset);
				selection.removeAllRanges();
				selection.addRange(range);
			}
			restored = true;
		}
	}

	if (snapshot.scroll) {
		for (const entry of snapshot.scroll.containers || []) {
			if (!entry.element || !entry.element.isConnected) {
				continue;
			}
			if (entry.element.scrollTop !== entry.top) {
				entry.element.scrollTop = entry.top;
				restored = true;
			}
			if (entry.element.scrollLeft !== entry.left) {
				entry.element.scrollLeft = entry.left;
				restored = true;
			}
		}
		if (
			win &&
			typeof win.scrollTo === 'function' &&
			(win.scrollX !== snapshot.scroll.windowX || win.scrollY !== snapshot.scroll.windowY)
		) {
			win.scrollTo(snapshot.scroll.windowX, snapshot.scroll.windowY);
			restored = true;
		}
	}

	return restored;
}

/**
 * Parse a same-origin workspace reader link (`#/read/{id}` or `https://site/#/read/{id}`)
 * into its target document ID so the reader can navigate without a full reload (#379).
 *
 * @param {string|null|undefined} href
 * @param {string} [expectedOrigin]
 * @returns {number|null}
 */
export function parseWorkspaceReadLink(href, expectedOrigin = '') {
	if (typeof href !== 'string') {
		return null;
	}
	const trimmed = href.trim();
	if (!trimmed) {
		return null;
	}
	if (trimmed.startsWith('#/read/')) {
		const match = /^#\/read\/([1-9]\d*)(?:$|[/?#])/.exec(trimmed);
		return match ? Number(match[1]) : null;
	}
	if (!expectedOrigin) {
		return null;
	}
	try {
		const parsed = new URL(trimmed, expectedOrigin);
		if (parsed.origin !== expectedOrigin) {
			return null;
		}
		const match = /^#\/read\/([1-9]\d*)(?:$|[/?#])/.exec(parsed.hash || '');
		return match ? Number(match[1]) : null;
	} catch {
		return null;
	}
}

/**
 * Format concise secondary context for a related page link in the workspace reader (#379).
 *
 * @param {{ status?: string, statusLabel?: string, relationLabel?: string }|null|undefined} item
 * @returns {string}
 */
export function formatRelatedPageInfo(item) {
	if (!item || typeof item !== 'object') {
		return '';
	}
	const parts = [];
	if (item.status && item.status !== 'publish' && item.statusLabel) {
		parts.push(item.statusLabel);
	}
	if (item.relationLabel) {
		parts.push(item.relationLabel);
	}
	return parts.join(' · ');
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
 * Determine how the editor should navigate after duplicating a page (#23).
 *
 * Embedded workspace editors route through the workspace editor view so native
 * admin chrome never loads inside the workspace iframe.
 *
 * @param {{ embedded?: boolean, hasParent?: boolean, response?: { id?: number, editUrl?: string, embedEditUrl?: string }, origin?: string }} input
 * @returns {{ mode: 'workspace'|'location'|'none', pageId?: number, url?: string }}
 */
export function resolveDuplicateDestination(input = {}) {
	const { embedded = false, hasParent = false, response = null, origin = '' } = input || {};
	if (!response || typeof response !== 'object') {
		return { mode: 'none' };
	}

	const copyId = Number(response.id);
	if (embedded && hasParent && Number.isInteger(copyId) && copyId > 0) {
		return { mode: 'workspace', pageId: copyId };
	}

	const candidate = embedded
		? response.embedEditUrl || response.editUrl || ''
		: response.editUrl || '';

	if (candidate && (!origin || isSafeSameOriginUrl(candidate, origin))) {
		return { mode: 'location', url: candidate };
	}

	return { mode: 'none' };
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

const LINK_URL_ATTRS = new Set(['href', 'cite', 'action']);
const MEDIA_URL_ATTRS = new Set(['src', 'poster']);

const COLOR_STYLE_TAGS = new Set([
	'MARK',
	'SPAN',
	'ASIDE',
	'P',
	'H1',
	'H2',
	'H3',
	'H4',
	'H5',
	'H6',
	'BLOCKQUOTE',
	'DIV',
	'UL',
	'OL',
	'LI',
	'DETAILS',
	'PRE',
	'FIGURE',
	'TABLE',
	'TD',
	'TH',
	'SECTION',
	'A',
]);

const SAFE_COLOR_KEYWORDS = new Set([
	'transparent', 'currentcolor',
	'aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black',
	'blanchedalmond', 'blue', 'blueviolet', 'brown', 'burlywood', 'cadetblue', 'chartreuse',
	'chocolate', 'coral', 'cornflowerblue', 'cornsilk', 'crimson', 'cyan', 'darkblue',
	'darkcyan', 'darkgoldenrod', 'darkgray', 'darkgreen', 'darkgrey', 'darkkhaki',
	'darkmagenta', 'darkolivegreen', 'darkorange', 'darkorchid', 'darkred', 'darksalmon',
	'darkseagreen', 'darkslateblue', 'darkslategray', 'darkslategrey', 'darkturquoise',
	'darkviolet', 'deeppink', 'deepskyblue', 'dimgray', 'dimgrey', 'dodgerblue', 'firebrick',
	'floralwhite', 'forestgreen', 'fuchsia', 'gainsboro', 'ghostwhite', 'gold', 'goldenrod',
	'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink', 'indianred', 'indigo',
	'ivory', 'khaki', 'lavender', 'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue',
	'lightcoral', 'lightcyan', 'lightgoldenrodyellow', 'lightgray', 'lightgreen', 'lightgrey',
	'lightpink', 'lightsalmon', 'lightseagreen', 'lightskyblue', 'lightslategray',
	'lightslategrey', 'lightsteelblue', 'lightyellow', 'lime', 'limegreen', 'linen',
	'magenta', 'maroon', 'mediumaquamarine', 'mediumblue', 'mediumorchid', 'mediumpurple',
	'mediumseagreen', 'mediumslateblue', 'mediumspringgreen', 'mediumturquoise',
	'mediumvioletred', 'midnightblue', 'mintcream', 'mistyrose', 'moccasin', 'navajowhite',
	'navy', 'oldlace', 'olive', 'olivedrab', 'orange', 'orangered', 'orchid', 'palegoldenrod',
	'palegreen', 'paleturquoise', 'palevioletred', 'papayawhip', 'peachpuff', 'peru', 'pink',
	'plum', 'powderblue', 'purple', 'rebeccapurple', 'red', 'rosybrown', 'royalblue',
	'saddlebrown', 'salmon', 'sandybrown', 'seagreen', 'seashell', 'sienna', 'silver',
	'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow', 'springgreen', 'steelblue',
	'tan', 'teal', 'thistle', 'tomato', 'turquoise', 'violet', 'wheat', 'white', 'whitesmoke',
	'yellow', 'yellowgreen',
]);

const CALLOUT_TONE_ICONS = {
	info: 'info',
	warning: 'alert',
	success: 'check',
	danger: 'alert',
	neutral: 'note',
};

const KNOWN_CALLOUT_ICONS = new Set(['info', 'alert', 'check', 'note']);

/**
 * Resolve a callout's icon identifier to one of the trusted WordPress icon keys (#5).
 *
 * Unknown or injected values safely fall back to the tone's default icon, then `'info'`.
 *
 * @param {string} tone
 * @param {string} icon
 * @returns {'info'|'alert'|'check'|'note'}
 */
export function resolveCalloutIcon(tone = '', icon = '') {
	const candidate = String(icon || '').trim().toLowerCase();
	if (KNOWN_CALLOUT_ICONS.has(candidate)) {
		return /** @type {'info'|'alert'|'check'|'note'} */ (candidate);
	}
	const toneKey = String(tone || '').trim().toLowerCase();
	return CALLOUT_TONE_ICONS[toneKey] || 'info';
}

function isValidRgbChannel(token) {
	if (/^(?:\d+(?:\.\d+)?|\.\d+)%$/.test(token)) {
		const num = Number.parseFloat(token.slice(0, -1));
		return num >= 0 && num <= 100;
	}
	if (/^(?:\d+(?:\.\d+)?|\.\d+)$/.test(token)) {
		const num = Number.parseFloat(token);
		return num >= 0 && num <= 255;
	}
	return false;
}

function isValidAlphaChannel(token) {
	if (/^(?:\d+(?:\.\d+)?|\.\d+)%$/.test(token)) {
		const num = Number.parseFloat(token.slice(0, -1));
		return num >= 0 && num <= 100;
	}
	if (/^(?:\d+(?:\.\d+)?|\.\d+)$/.test(token)) {
		const num = Number.parseFloat(token);
		return num >= 0 && num <= 1;
	}
	return false;
}

/**
 * Validate a single CSS color value for the reader's narrow foreground/background allowlist (#5, #6).
 *
 * @param {string} rawValue
 * @returns {boolean}
 */
export function isSafeColorValue(rawValue) {
	const value = String(rawValue || '').trim();
	if (!value || value.length > 80) {
		return false;
	}
	// biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII control characters in CSS color values
	if (/[\u0000-\u001F\u007F;\\!{}'"<>]|\/\*|\*\//.test(value)) {
		return false;
	}
	if (/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(value)) {
		return true;
	}
	if (/^var\(\s*--wp--preset--color--[a-z0-9-]+\s*\)$/i.test(value)) {
		return true;
	}
	const rgbMatch = value.match(/^rgba?\(\s*([^()]+?)\s*\)$/i);
	if (rgbMatch) {
		const inner = rgbMatch[1].trim();
		if (inner.includes(',')) {
			const parts = inner.split(',').map((p) => p.trim());
			if (parts.length !== 3 && parts.length !== 4) return false;
			if (!isValidRgbChannel(parts[0]) || !isValidRgbChannel(parts[1]) || !isValidRgbChannel(parts[2])) {
				return false;
			}
			return parts.length === 3 || isValidAlphaChannel(parts[3]);
		}
		const spaceParts = inner.match(/^([^\s/]+)\s+([^\s/]+)\s+([^\s/]+)(?:\s*\/\s*([^\s/]+))?$/);
		if (!spaceParts) return false;
		if (
			!isValidRgbChannel(spaceParts[1]) ||
			!isValidRgbChannel(spaceParts[2]) ||
			!isValidRgbChannel(spaceParts[3])
		) {
			return false;
		}
		return !spaceParts[4] || isValidAlphaChannel(spaceParts[4]);
	}
	const hslMatch = value.match(/^hsla?\(\s*([^()]+?)\s*\)$/i);
	if (hslMatch) {
		const inner = hslMatch[1].trim();
		let h = '';
		let s = '';
		let l = '';
		let a = '';
		if (inner.includes(',')) {
			const parts = inner.split(',').map((p) => p.trim());
			if (parts.length !== 3 && parts.length !== 4) return false;
			[h, s, l] = parts;
			a = parts.length === 4 ? parts[3] : '';
		} else {
			const spaceParts = inner.match(/^([^\s/]+)\s+([^\s/]+)\s+([^\s/]+)(?:\s*\/\s*([^\s/]+))?$/);
			if (!spaceParts) return false;
			[, h, s, l, a = ''] = spaceParts;
		}
		if (!/^(?:\d+(?:\.\d+)?|\.\d+)(?:deg)?$/i.test(h)) return false;
		const hue = Number.parseFloat(h.replace(/deg$/i, ''));
		if (hue < 0 || hue > 360) return false;
		for (const pct of [s, l]) {
			if (!/^(?:\d+(?:\.\d+)?|\.\d+)%$/.test(pct)) return false;
			const num = Number.parseFloat(pct.slice(0, -1));
			if (num < 0 || num > 100) return false;
		}
		return !a || isValidAlphaChannel(a);
	}
	const lower = value.toLowerCase();
	return /^[a-z]+$/.test(lower) && SAFE_COLOR_KEYWORDS.has(lower);
}

/**
 * Filter an inline style attribute down to validated `color` and `background-color`
 * declarations only (#5, #6).
 *
 * @param {string} rawStyle
 * @returns {string}
 */
export function sanitizeSafeColorStyle(rawStyle) {
	const input = String(rawStyle || '').trim();
	if (!input) {
		return '';
	}
	const kept = new Map();
	for (const rawDecl of input.split(';')) {
		const decl = rawDecl.trim();
		if (!decl) continue;
		const colon = decl.indexOf(':');
		if (colon === -1) continue;
		const prop = decl.slice(0, colon).trim().toLowerCase();
		const val = decl.slice(colon + 1).trim();
		if (prop !== 'color' && prop !== 'background-color') {
			continue;
		}
		if (!isSafeColorValue(val)) {
			continue;
		}
		kept.set(prop, `${prop}:${val}`);
	}
	return Array.from(kept.values()).join(';');
}

const SYNTHETIC_URL_ORIGIN = 'https://wp-mem.invalid';
const SYNTHETIC_URL_BASE = `${SYNTHETIC_URL_ORIGIN}/workspace/page/`;

/**
 * Validate a link or media URL attribute in the workspace reader (#550).
 *
 * Allows empty values, same-origin relative URLs (`#`, `?`, `/`, `./`, `../`,
 * and schemeless relative paths) that stay on the current origin under WHATWG
 * URL parsing, and explicit `http://`, `https://`, `mailto:`, and `tel:` URLs
 * (contact schemes can be disabled for media attributes). Rejects ASCII control
 * characters, protocol-relative URLs (`//...`), backslash-authority forms
 * (`/\...`, `\/...`, `\\...`, `\...`), and unsafe schemes.
 *
 * @param {string|null|undefined} rawValue
 * @param {{ allowContactSchemes?: boolean }} [options]
 * @returns {boolean}
 */
export function isSafeLinkUrl(rawValue, options = {}) {
	const { allowContactSchemes = true } = options || {};
	const value = String(rawValue || '').trim();
	if (!value) {
		return true;
	}
	// Reject ASCII control characters (including embedded tabs/CR/LF) that browsers strip during URL parsing.
	// biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII control characters in URLs
	if (/[\u0000-\u001F\u007F]/.test(value)) {
		return false;
	}
	// Reject protocol-relative URLs (//host), backslash-authority forms (/\host, \/host, \\host), and leading backslashes.
	if (value.startsWith('\\') || /^[/\\]{2}/.test(value)) {
		return false;
	}
	if (
		value.startsWith('#') ||
		value.startsWith('?') ||
		value.startsWith('/') ||
		value.startsWith('./') ||
		value.startsWith('../') ||
		!/^[^/?#]*:/.test(value)
	) {
		try {
			const resolved = new URL(value, SYNTHETIC_URL_BASE);
			return resolved.origin === SYNTHETIC_URL_ORIGIN;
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
	if (allowContactSchemes && (lower.startsWith('mailto:') || lower.startsWith('tel:'))) {
		try {
			const parsed = new URL(value);
			return parsed.protocol === 'mailto:' || parsed.protocol === 'tel:';
		} catch {
			return false;
		}
	}
	return false;
}

/**
 * Extract candidate image URLs from an HTML `srcset` attribute following the
 * WHATWG HTML srcset parsing algorithm (preserving commas inside URLs such as
 * `?resize=800,600`).
 *
 * @param {string|null|undefined} rawSrcset
 * @returns {string[]}
 */
export function extractSrcsetUrls(rawSrcset) {
	const input = String(rawSrcset || '');
	const len = input.length;
	const urls = [];
	const isAsciiSpace = (ch) =>
		ch === ' ' || ch === '\t' || ch === '\n' || ch === '\f' || ch === '\r';
	let pos = 0;

	while (pos < len) {
		while (pos < len && (isAsciiSpace(input[pos]) || input[pos] === ',')) {
			pos += 1;
		}
		if (pos >= len) {
			break;
		}
		const start = pos;
		while (pos < len && !isAsciiSpace(input[pos])) {
			pos += 1;
		}
		let url = input.slice(start, pos);
		if (url.endsWith(',')) {
			url = url.replace(/,+$/, '');
			if (url) {
				urls.push(url);
			}
			continue;
		}
		if (url) {
			urls.push(url);
		}
		// Advance past descriptors until an unparenthesized comma or end of string.
		let inParens = false;
		while (pos < len) {
			const ch = input[pos];
			pos += 1;
			if (inParens) {
				if (ch === ')') {
					inParens = false;
				}
			} else if (ch === '(') {
				inParens = true;
			} else if (ch === ',') {
				break;
			}
		}
	}

	return urls;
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
					if (name === 'style') {
						const safeCss = COLOR_STYLE_TAGS.has(node.tagName)
							? sanitizeSafeColorStyle(attr.value)
							: '';
						if (safeCss) {
							node.setAttribute('style', safeCss);
						} else {
							node.removeAttribute(attr.name);
						}
						continue;
					}
					if (
						name.startsWith('on') ||
						name.startsWith('data-wm-') ||
						(name === 'id' && /^(wm-|wp-mem-root|wp-mem-switch)/.test(attr.value)) ||
						name === 'srcdoc' ||
						name === 'formaction' ||
						name === 'xlink:href'
					) {
						node.removeAttribute(attr.name);
						continue;
					}
					if (name === 'srcset') {
						const candidates = extractSrcsetUrls(attr.value);
						if (
							!candidates.length ||
							candidates.some((candidate) => !isSafeLinkUrl(candidate, { allowContactSchemes: false }))
						) {
							node.removeAttribute(attr.name);
						}
						continue;
					}
					if (LINK_URL_ATTRS.has(name) && !isSafeLinkUrl(attr.value)) {
						node.removeAttribute(attr.name);
					} else if (
						MEDIA_URL_ATTRS.has(name) &&
						!isSafeLinkUrl(attr.value, { allowContactSchemes: false })
					) {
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
 * Determine whether the current browser supports inline PDF viewing,
 * matching WordPress core's `core/file` view module (`blocks/file/view.js`).
 *
 * @param {{ pdfViewerEnabled?: boolean, userAgent?: string, maxTouchPoints?: number } | Navigator | null} [nav]
 * @returns {boolean}
 */
export function browserSupportsPdfPreview(nav = globalThis.navigator) {
	if (!nav) {
		return false;
	}
	if (nav.pdfViewerEnabled) {
		return true;
	}
	const ua = String(nav.userAgent || '');
	if (ua.includes('Mobi') || ua.includes('Android')) {
		return false;
	}
	if (ua.includes('Macintosh') && Number(nav.maxTouchPoints) > 2) {
		return false;
	}
	return true;
}

/**
 * Validate a server-supplied core/file PDF preview descriptor before mounting (#16).
 *
 * Rejects missing slot IDs, non-PDF MIME types, missing attachment IDs, and
 * cross-origin or non-HTTP(S) URLs.
 *
 * @param {{ slotId?: string, attachmentId?: number | string, mimeType?: string, url?: string, height?: number | string, title?: string, filename?: string } | null | undefined} entry
 * @param {string} expectedOrigin
 * @returns {{ slotId: string, attachmentId: number, url: string, height: number, ariaLabel: string }|null}
 */
export function resolveSafePdfPreview(entry, expectedOrigin) {
	if (!entry || typeof entry !== 'object') {
		return null;
	}
	const slotId = typeof entry.slotId === 'string' ? entry.slotId.trim() : '';
	if (!/^pdf-\d+-[a-f0-9]{8,24}$/.test(slotId)) {
		return null;
	}
	const attachmentId = Number(entry.attachmentId);
	if (!Number.isInteger(attachmentId) || attachmentId <= 0) {
		return null;
	}
	if (String(entry.mimeType || '').toLowerCase() !== 'application/pdf') {
		return null;
	}
	if (!isSafeSameOriginUrl(entry.url, expectedOrigin)) {
		return null;
	}
	const rawHeight = Number(entry.height);
	const height =
		Number.isFinite(rawHeight) && rawHeight >= 100 && rawHeight <= 2000
			? Math.round(rawHeight)
			: 600;
	const labelBase = String(entry.title || entry.filename || '').trim();
	const ariaLabel = labelBase ? `Embed of ${labelBase}.` : 'PDF embed';

	return {
		slotId,
		attachmentId,
		url: entry.url,
		height,
		ariaLabel,
	};
}

/**
 * Replace server-generated PDF preview placeholder slots with safe core File
 * <object type="application/pdf"> elements when supported, removing unmatched
 * slots or falling back to download links when inline PDF viewing is unavailable (#16).
 *
 * @param {Element|null} container
 * @param {Array<object>|null|undefined} pdfPreviews
 * @param {{ origin?: string, navigator?: object|null, doc?: Document }} options
 * @returns {number} Number of mounted PDF previews.
 */
export function mountPdfPreviews(container, pdfPreviews = [], options = {}) {
	if (!container || typeof container.querySelectorAll !== 'function') {
		return 0;
	}
	const doc = options.doc || container.ownerDocument;
	const origin = options.origin || doc?.defaultView?.location?.origin || '';
	const nav = options.navigator !== undefined ? options.navigator : doc?.defaultView?.navigator || globalThis.navigator;
	const supported = browserSupportsPdfPreview(nav);

	const bySlot = new Map();
	if (supported && Array.isArray(pdfPreviews)) {
		for (const item of pdfPreviews) {
			const safe = resolveSafePdfPreview(item, origin);
			if (safe && !bySlot.has(safe.slotId)) {
				bySlot.set(safe.slotId, safe);
			}
		}
	}

	let mounted = 0;
	const slots = Array.from(container.querySelectorAll('[data-wp-mem-pdf-preview]'));
	for (const slot of slots) {
		const slotId = slot.getAttribute('data-wp-mem-pdf-preview') || '';
		const safe = supported ? bySlot.get(slotId) : null;
		if (!safe || !doc) {
			slot.remove();
			continue;
		}
		bySlot.delete(slotId);
		const obj = doc.createElement('object');
		obj.setAttribute('class', 'wp-block-file__embed');
		obj.setAttribute('data', safe.url);
		obj.setAttribute('type', 'application/pdf');
		obj.setAttribute('aria-label', safe.ariaLabel);
		obj.style.width = '100%';
		obj.style.height = `${safe.height}px`;
		slot.replaceWith(obj);
		mounted += 1;
	}

	return mounted;
}

/**
 * Extract literal code text from a rendered <code> (or <pre>) element while preserving
 * indentation, tabs, blank lines, and single-decoded entities, converting <br> to newlines (#13).
 *
 * @param {Node|null|undefined} element
 * @returns {string}
 */
export function extractCodeElementText(element) {
	if (!element) {
		return '';
	}
	const collect = (node) => {
		if (!node) {
			return '';
		}
		if (node.nodeType === TEXT_NODE) {
			return String(node.data ?? '');
		}
		if (node.nodeType === ELEMENT_NODE) {
			if (node.tagName === 'BR') {
				return '\n';
			}
			let out = '';
			for (const child of node.childNodes || []) {
				out += collect(child);
			}
			return out;
		}
		return '';
	};
	return collect(element).replace(/\r\n?/g, '\n');
}

/**
 * Select the full contents of a DOM element as an ordinary-selection fallback (#13).
 *
 * @param {Element|null|undefined} element
 * @param {Document|null|undefined} doc
 * @param {Window|null|undefined} win
 * @returns {boolean}
 */
export function selectElementContents(element, doc, win) {
	if (!element || !doc || !win || typeof doc.createRange !== 'function' || typeof win.getSelection !== 'function') {
		return false;
	}
	const selection = win.getSelection();
	if (!selection || typeof selection.removeAllRanges !== 'function' || typeof selection.addRange !== 'function') {
		return false;
	}
	try {
		const range = doc.createRange();
		range.selectNodeContents(element);
		selection.removeAllRanges();
		selection.addRange(range);
		return true;
	} catch {
		return false;
	}
}

/**
 * Copy literal code text to the clipboard with an ordinary-selection fallback when
 * clipboard access is denied or unavailable (#13).
 *
 * @param {{ text?: string, codeElement?: Element|null, nav?: Navigator|null, doc?: Document|null, win?: Window|null }} options
 * @returns {Promise<{ ok: boolean, method: 'clipboard'|'execCommand'|'fallback', fallbackSelected: boolean, reason: string|null }>}
 */
export async function copyCodeText({ text, codeElement = null, nav = null, doc = null, win = null } = {}) {
	const value = typeof text === 'string' ? text : extractCodeElementText(codeElement);
	const resolvedDoc = doc || codeElement?.ownerDocument || null;
	const resolvedWin = win || resolvedDoc?.defaultView || null;

	if (nav?.clipboard && typeof nav.clipboard.writeText === 'function') {
		try {
			await nav.clipboard.writeText(value);
			return { ok: true, method: 'clipboard', fallbackSelected: false, reason: null };
		} catch {
			const fallbackSelected = selectElementContents(codeElement, resolvedDoc, resolvedWin);
			return { ok: false, method: 'fallback', fallbackSelected, reason: 'clipboard-denied' };
		}
	}

	const fallbackSelected = selectElementContents(codeElement, resolvedDoc, resolvedWin);
	if (fallbackSelected && resolvedDoc && typeof resolvedDoc.execCommand === 'function') {
		try {
			if (resolvedDoc.execCommand('copy')) {
				return { ok: true, method: 'execCommand', fallbackSelected: true, reason: null };
			}
		} catch {
			// Fall through to manual copy fallback.
		}
	}

	return { ok: false, method: 'fallback', fallbackSelected, reason: 'clipboard-unavailable' };
}
