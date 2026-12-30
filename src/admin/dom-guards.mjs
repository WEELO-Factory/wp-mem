/**
 * Shared DOM visibility, interactive overlay, and form-input guards.
 *
 * Node-safe: no top-level DOM or window reads.
 */

const FORM_INPUT_TAGS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
const FORM_INPUT_ROLES = new Set(['combobox', 'searchbox', 'spinbutton']);
const FORM_INPUT_SELECTOR =
	'input, textarea, select, [role="combobox"], [role="searchbox"], [role="spinbutton"]';

export const INTERACTIVE_OVERLAY_SELECTOR = [
	'.components-modal__frame',
	'.block-editor-inserter__menu',
	'.block-editor-link-control',
	'.components-autocomplete__results',
	'.components-dropdown-menu__menu',
	'.components-popover .components-dropdown__content',
	'.components-popover [role="menu"]',
	'.components-popover [role="listbox"]',
	'.components-popover [role="dialog"]',
].join(', ');

/**
 * Determine whether an element is currently visible on screen (and outside #wpadminbar).
 *
 * @param {{ hidden?: boolean, getAttribute?: (name: string) => string | null, closest?: (selector: string) => unknown, ownerDocument?: { defaultView?: { getComputedStyle?: (elt: object) => { display?: string, visibility?: string } } | null } | null, getBoundingClientRect?: () => { width: number, height: number } } | null | undefined} el
 * @returns {boolean}
 */
export function isVisibleElement(el) {
	if (!el) {
		return false;
	}
	if (el.hidden || (typeof el.getAttribute === 'function' && el.getAttribute('aria-hidden') === 'true')) {
		return false;
	}
	if (typeof el.closest === 'function' && el.closest('#wpadminbar')) {
		return false;
	}
	const view = el.ownerDocument && el.ownerDocument.defaultView;
	if (!view || typeof view.getComputedStyle !== 'function') {
		return true;
	}
	const style = view.getComputedStyle(/** @type {Element} */ (el));
	if (style.display === 'none' || style.visibility === 'hidden') {
		return false;
	}
	if (typeof el.getBoundingClientRect === 'function') {
		const rect = el.getBoundingClientRect();
		return rect.width > 0 && rect.height > 0;
	}
	return true;
}

/**
 * Determine whether a document currently displays a visible WordPress interactive overlay
 * (modal, inserter, link control, autocomplete, dropdown, or popover menu/listbox/dialog).
 *
 * @param {{ querySelectorAll?: (selector: string) => ArrayLike<object> } | null | undefined} doc
 * @returns {boolean}
 */
export function hasOpenInteractiveOverlay(doc) {
	if (!doc || typeof doc.querySelectorAll !== 'function') {
		return false;
	}
	const nodes = doc.querySelectorAll(INTERACTIVE_OVERLAY_SELECTOR);
	for (let i = 0; i < nodes.length; i += 1) {
		if (isVisibleElement(/** @type {Parameters<typeof isVisibleElement>[0]} */ (nodes[i]))) {
			return true;
		}
	}
	return false;
}

/**
 * Detect whether a DOM event target is a native form input or combobox/searchbox
 * where keyboard shortcuts should not be hijacked (#17).
 *
 * Distinct from isEditableTarget(): Gutenberg contenteditable blocks inside the
 * embedded editor canvas still allow the scoped workspace sidebar shortcut.
 *
 * @param {any} target DOM event target.
 * @returns {boolean}
 */
export function isFormInputTarget(target) {
	if (!target || typeof target !== 'object') {
		return false;
	}

	const tag = typeof target.tagName === 'string' ? target.tagName.toUpperCase() : '';
	if (FORM_INPUT_TAGS.has(tag)) {
		return true;
	}

	if (typeof target.getAttribute === 'function') {
		const role = target.getAttribute('role');
		if (role && FORM_INPUT_ROLES.has(role.toLowerCase())) {
			return true;
		}
	}

	if (typeof target.closest === 'function') {
		return Boolean(target.closest(FORM_INPUT_SELECTOR));
	}

	return false;
}
