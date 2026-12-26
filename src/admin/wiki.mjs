/**
 * Pure helpers for the workspace Team Wiki view, per-handbook sections, and document review badge (#38, #498).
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

export function wikiEmptyNotice(index, open) {
	if (index.totalPages > 0) return null;
	return {
		message: index.rootPageId
			? 'No accessible pages are listed in this wiki yet.'
			: 'No accessible wiki root page is configured.',
		actions: [{ label: 'Search workspace', onClick: () => open('search') }],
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
