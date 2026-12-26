/**
 * Pure helpers for the workspace Team Wiki view, shortcuts, sections and review badges (#38, #496, #498).
 * Safe to import in Node unit tests without a DOM.
 */

export const WIKI_SECTIONS = Object.freeze([
	{ key: 'guides', label: 'Guides' },
	{ key: 'policies', label: 'Policies' },
	{ key: 'decisions', label: 'Decisions' },
]);

export const UNCATEGORIZED_SECTION_KEY = 'uncategorized';

/**
 * Resolve the ordered list of display sections for a wiki index payload.
 *
 * Uses dynamic per-handbook sectionDefinitions when present, falls back to the
 * three default sections when no root is configured yet, and appends Uncategorized
 * for opted-in wiki homes or when uncategorized entries are present.
 *
 * @param {{
 *   rootPageId?: number,
 *   includeUncategorized?: boolean,
 *   sectionDefinitions?: Array<{ key: string, label: string, count?: number }>,
 *   sections?: Record<string, Array<unknown>>
 * }|null|undefined} index
 * @returns {Array<{ key: string, label: string, count?: number, isUncategorized?: boolean }>}
 */
export function resolveWikiSections(index) {
	if (!index) {
		return [...WIKI_SECTIONS];
	}

	const hasDefs = Array.isArray(index.sectionDefinitions);
	/** @type {Array<{ key: string, label: string, count?: number, isUncategorized?: boolean }>} */
	let list = [];

	if (hasDefs && (index.sectionDefinitions.length > 0 || Number(index.rootPageId || 0) > 0)) {
		list = index.sectionDefinitions.map((def) => ({
			key: String(def.key),
			label: String(def.label),
			count: typeof def.count === 'number' ? def.count : undefined,
		}));
	} else {
		list = WIKI_SECTIONS.map((sec) => ({ key: sec.key, label: sec.label }));
	}

	const uncatEntries = index.sections?.[UNCATEGORIZED_SECTION_KEY];
	if (index.includeUncategorized || (Array.isArray(uncatEntries) && uncatEntries.length > 0)) {
		list.push({
			key: UNCATEGORIZED_SECTION_KEY,
			label: 'Uncategorized',
			count: Array.isArray(uncatEntries) ? uncatEntries.length : 0,
			isUncategorized: true,
		});
	}

	return list;
}

/**
 * Build SelectControl options for assigning or clearing a page's section.
 *
 * @param {Array<{ key: string, label: string }>|null|undefined} sectionDefinitions
 * @returns {Array<{ label: string, value: string }>}
 */
export function wikiSectionSelectOptions(sectionDefinitions) {
	const defs = Array.isArray(sectionDefinitions) ? sectionDefinitions : [];
	return [
		{ label: 'Uncategorized', value: '' },
		...defs.map((def) => ({
			label: String(def.label),
			value: String(def.key),
		})),
	];
}

/**
 * Build SelectControl options for dynamically filtering the wiki index by section.
 *
 * @param {{
 *   rootPageId?: number,
 *   includeUncategorized?: boolean,
 *   sectionDefinitions?: Array<{ key: string, label: string, count?: number }>,
 *   sections?: Record<string, Array<unknown>>
 * }|null|undefined} index
 * @returns {Array<{ label: string, value: string }>}
 */
export function wikiSectionFilterOptions(index) {
	const sections = resolveWikiSections(index);
	return [
		{ label: 'All sections', value: 'all' },
		...sections.map((sec) => ({
			label: sec.label,
			value: sec.key,
		})),
	];
}

/**
 * Build a plain-language explanation of the effect of removing a section before confirmation.
 *
 * Uses only the viewer's readable count so restricted pages are never disclosed.
 *
 * @param {{ key: string, label: string, count?: number }|null|undefined} section
 * @param {{ includeUncategorized?: boolean, sections?: Record<string, Array<unknown>> }|null|undefined} index
 * @returns {string}
 */
export function wikiRemoveSectionImpact(section, index) {
	const label = String(section?.label || 'this section');
	const items = section?.key ? index?.sections?.[section.key] : null;
	const count = Array.isArray(items) ? items.length : Number(section?.count || 0);
	const countText =
		count === 0
			? `No visible pages are currently assigned to “${label}”.`
			: count === 1
				? `1 visible page is currently assigned to “${label}”.`
				: `${count} visible pages are currently assigned to “${label}”.`;
	const afterText = index?.includeUncategorized
		? 'Affected pages will become Uncategorized and remain discoverable under All pages in this wiki.'
		: 'Affected pages will become Uncategorized and can be reassigned to another section at any time.';
	return `${countText} Removing this section will not delete, move, or unpublish any pages, and will preserve their review status, reviewer metadata, and authorship. ${afterText} Other handbooks will not be changed.`;
}

/**
 * Build an accessible label for a page's section selector.
 *
 * @param {string|null|undefined} title
 * @returns {string}
 */
export function wikiSectionLabelForPage(title) {
	const clean = String(title || '').trim() || '(Untitled)';
	return `Section for ${clean}`;
}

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

/**
 * Determine whether the signed-in workspace user can manage custom sections for the current handbook (#498).
 *
 * @param {{ canManageSections?: boolean, rootPageId?: number }|null|undefined} index
 * @returns {boolean}
 */
export function canManageWikiSections(index) {
	return Boolean(index?.canManageSections && Number(index?.rootPageId || 0) > 0);
}
