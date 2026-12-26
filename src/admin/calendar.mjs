/**
 * Shared calendar month and spaced relative date query helpers (#470).
 *
 * Node-safe: no top-level DOM or window reads.
 */

export const CALENDAR_MONTH_PATTERN = /^(\d{4})-(0[1-9]|1[0-2])$/;

/**
 * Normalize a calendar month key (YYYY-MM), returning empty string if invalid (#48).
 *
 * @param {any} raw
 * @returns {string}
 */
export function normalizeCalendarMonth(raw) {
	if (typeof raw !== 'string') {
		return '';
	}
	const trimmed = raw.trim();
	const match = CALENDAR_MONTH_PATTERN.exec(trimmed);
	if (!match || Number(match[1]) < 1) {
		return '';
	}
	return trimmed;
}

export const SUPPORTED_SPACED_DATE_PHRASES = Object.freeze([
	'next week',
	'last week',
	'next sunday',
	'next monday',
	'next tuesday',
	'next wednesday',
	'next thursday',
	'next friday',
	'next saturday',
]);

/**
 * Check whether a query containing spaces is a supported relative date phrase
 * or an in-progress prefix of one (e.g. "next ", "next week", "next monday",
 * "last week", "in 3 days") (#66).
 *
 * @param {string} query
 * @returns {boolean}
 */
export function isSupportedSpacedDateQuery(query) {
	const lower = String(query || '').toLowerCase();
	if (!lower.includes(' ') || /[\r\n]/.test(lower) || /\s{2,}/.test(lower)) {
		return false;
	}
	if (SUPPORTED_SPACED_DATE_PHRASES.some((phrase) => phrase.startsWith(lower))) {
		return true;
	}
	return /^in (?:(\d{1,3})(?: (d(?:a(?:y(?:s)?)?)?)?)?)?$/.test(lower);
}
