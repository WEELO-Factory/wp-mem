/**
 * Pure helpers for the workspace Team Wiki view, conditional wiki shortcuts, and document review badge (#38, #496).
 * Safe to import in Node unit tests without a DOM.
 */

export const WIKI_SECTIONS = Object.freeze([
	{ key: 'guides', label: 'Guides' },
	{ key: 'policies', label: 'Policies' },
	{ key: 'decisions', label: 'Decisions' },
]);

/**
 * Resolve visible sidebar wiki shortcuts from server-filtered readable wiki homes (#496).
 *
 * - Omits empty/unconfigured destinations when no readable homes exist.
 * - Deduplicates destinations by route target (`wiki` or `read:<id>`).
 * - Omits explicit handbook homes already pinned in Favorites so readers avoid duplicate
 *   shortcuts while keeping full control over their own Favorites via page pins.
 *
 * @param {{ wikiHomes?: Array<{ id?: number|string, title?: string, kind?: string, route?: { view?: string, id?: number } }>, pins?: Array<number|string>, current?: number|string|null, active?: string }} [input]
 * @returns {Array<{ key: string, id: number, title: string, label: string, kind: 'home'|'legacy', action: 'wiki'|'wiki-home', route: { view: 'read'|'wiki', id: number }, active: boolean }>}
 */
export function visibleWikiShortcuts({ wikiHomes = [], pins = [], current = 0, active = '' } = {}) {
	if (!Array.isArray(wikiHomes) || wikiHomes.length === 0) {
		return [];
	}

	const pinnedSet = new Set(
		Array.isArray(pins)
			? pins.map((value) => Number(value)).filter((value) => Number.isSafeInteger(value) && value > 0)
			: []
	);
	const currentId = Number(current) || 0;
	const seen = new Set();
	const shortcuts = [];

	for (const raw of wikiHomes) {
		if (!raw || typeof raw !== 'object') {
			continue;
		}
		const id = Number(raw.id);
		if (!Number.isSafeInteger(id) || id <= 0) {
			continue;
		}
		const kind = raw.kind === 'legacy' ? 'legacy' : 'home';
		const key = kind === 'legacy' ? 'wiki' : `read:${id}`;
		if (seen.has(key)) {
			continue;
		}
		if (kind === 'home' && pinnedSet.has(id)) {
			continue;
		}
		seen.add(key);

		const title = typeof raw.title === 'string' && raw.title.trim() ? raw.title.trim() : '(Untitled)';
		const isLegacy = kind === 'legacy';
		shortcuts.push({
			key,
			id,
			title,
			label: isLegacy ? 'Team Wiki' : title,
			kind,
			action: isLegacy ? 'wiki' : 'wiki-home',
			route: isLegacy ? { view: 'wiki', id: 0 } : { view: 'read', id },
			active: isLegacy ? active === 'wiki' : currentId > 0 && currentId === id,
		});
	}

	return shortcuts;
}

/**
 * Prefer the same handbook after regrouping. Leave focus alone if another
 * control already has it by the time the sidebar finishes updating.
 *
 * @param {HTMLElement|null} nav Workspace sidebar.
 * @param {string} key Key of the focused shortcut that was removed.
 */
export function wikiShortcutFocusTarget(nav, key) {
	if (!nav || !key) return null;
	const { activeElement, body } = nav.ownerDocument;
	if (activeElement && activeElement !== body) return null;
	const shortcuts = Array.from(nav.querySelectorAll('[data-wm-wiki-key]'));
	return (
		shortcuts.find((button) => button.getAttribute('data-wm-wiki-key') === key) ??
		shortcuts[0] ??
		nav.querySelector('[data-wm-action="inbox"]') ??
		nav.querySelector('[data-wm-action="home"]')
	);
}

/**
 * Build deduplicated command-palette entries for readable wiki handbooks (#496).
 *
 * Returns an empty list when no readable handbooks exist so the command palette
 * never directs readers to an empty setup screen.
 *
 * @param {Array<{ id?: number|string, title?: string, kind?: string }>} [wikiHomes=[]]
 * @returns {Array<{ name: string, label: string, view: 'read'|'wiki', id: number }>}
 */
export function wikiCommandItems(wikiHomes = []) {
	if (!Array.isArray(wikiHomes) || wikiHomes.length === 0) {
		return [];
	}

	const seen = new Set();
	const items = [];
	for (const raw of wikiHomes) {
		if (!raw || typeof raw !== 'object') {
			continue;
		}
		const id = Number(raw.id);
		if (!Number.isSafeInteger(id) || id <= 0) {
			continue;
		}
		const kind = raw.kind === 'legacy' ? 'legacy' : 'home';
		const key = kind === 'legacy' ? 'wiki' : `read:${id}`;
		if (seen.has(key)) {
			continue;
		}
		seen.add(key);

		const title = typeof raw.title === 'string' && raw.title.trim() ? raw.title.trim() : '(Untitled)';
		if (kind === 'legacy') {
			items.push({
				name: 'wp-mem/wiki',
				label: 'wp-mem · Team Wiki',
				view: 'wiki',
				id: 0,
			});
		} else {
			items.push({
				name: `wp-mem/wiki-home-${id}`,
				label: `wp-mem · ${title}`,
				view: 'read',
				id,
			});
		}
	}

	return items;
}

/**
 * Build safe guidance and next actions for the Team Wiki screen when the legacy index is empty (#38, #437, #496).
 *
 * @param {{ totalPages?: number, rootPageId?: number }} index
 * @param {(dialog: string) => void} open
 * @param {{ go?: (view: string, id?: number) => void, wikiHomes?: Array<{ id?: number|string, title?: string, kind?: string }>, canConfigure?: boolean }} [options]
 */
export function wikiEmptyNotice(index, open, { go, wikiHomes = [], canConfigure = false } = {}) {
	if (index.totalPages > 0) return null;

	const explicitHomes = Array.isArray(wikiHomes)
		? wikiHomes.filter((item) => item && item.kind !== 'legacy' && Number(item.id) > 0)
		: [];

	if (explicitHomes.length > 0 && typeof go === 'function') {
		const seen = new Set();
		const homeActions = [];
		for (const home of explicitHomes) {
			const id = Number(home.id);
			if (seen.has(id)) continue;
			seen.add(id);
			const title = typeof home.title === 'string' && home.title.trim() ? home.title.trim() : '(Untitled)';
			homeActions.push({
				label: `Open ${title}`,
				onClick: () => go('read', id),
			});
		}
		return {
			message:
				homeActions.length === 1
					? 'Your readable handbook opens directly from its home page.'
					: 'Open a readable handbook directly from its home page.',
			actions: [...homeActions, { label: 'Search workspace', onClick: () => open('search') }],
		};
	}

	const actions = [{ label: 'Search workspace', onClick: () => open('search') }];
	if (typeof go === 'function') {
		actions.push({ label: 'Browse Home', onClick: () => go('home') });
	}

	return {
		message: index.rootPageId
			? 'No accessible pages are listed in this wiki yet.'
			: canConfigure
				? 'No accessible wiki root page is configured.'
				: 'No accessible wiki is available yet.',
		actions,
	};
}

/**
 * Return a human-readable review status badge label.
 *
 * @param {string|null|undefined} status
 * @returns {string}
 */
export function wikiStatusLabel(status) {
	if (status === 'verified') {
		return 'Verified';
	}
	if (status === 'needs_review') {
		return 'Needs review';
	}
	return 'Unreviewed';
}

/**
 * Format reviewer attribution metadata cleanly.
 *
 * @param {{ reviewedByName?: string|null, reviewedAt?: string|null }|null|undefined} item
 * @returns {string}
 */
export function wikiReviewedSummary(item) {
	if (item?.reviewedByName && item?.reviewedAt) {
		return `Last reviewed by ${item.reviewedByName} on ${item.reviewedAt}`;
	}
	return 'Not yet reviewed.';
}

/**
 * Build an accessible label for a row's review note field.
 *
 * @param {string|null|undefined} title
 * @returns {string}
 */
export function wikiNoteLabel(title) {
	const clean = String(title || '').trim() || '(Untitled)';
	return `Review note for ${clean}`;
}

/**
 * Determine whether the signed-in workspace user can configure the team wiki root (#38, #415).
 *
 * Uses the existing `canEditPages` value so the workspace control matches server `edit_pages`
 * authorization even when page creation (`canCreate`) is controlled by a separate capability.
 *
 * @param {{ canEditPages?: boolean, canCreate?: boolean }|null|undefined} config
 * @returns {boolean}
 */
export function canConfigureWikiRoot(config) {
	return Boolean(config?.canEditPages);
}
