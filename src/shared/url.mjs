/**
 * Canonical URL safety helpers shared by admin, editing, and portability (#601).
 *
 * Policy options are explicit so empty values and `tel:` never depend on load order:
 * - `allowEmpty` (boolean, default false)
 * - `allowTel` (boolean, default false)
 */

const NAMED_ENTITIES = {
	amp: '&',
	lt: '<',
	gt: '>',
	quot: '"',
	apos: "'",
	nbsp: '\u00a0',
	colon: ':',
	sol: '/',
	bsol: '\\',
	tab: '\t',
	newline: '\n',
};

/**
 * Detect ASCII control characters, including DEL (0x7F).
 *
 * @param {string} value
 * @returns {boolean}
 */
export function hasControlChars(value) {
	for (let i = 0; i < value.length; i += 1) {
		const code = value.charCodeAt(i);
		if (code <= 0x1f || code === 0x7f) {
			return true;
		}
	}
	return false;
}

/**
 * Decode HTML entities in a URL until the value stabilizes.
 *
 * @param {string} value
 * @returns {string}
 */
export function decodeUrlEntities(value) {
	let decoded = String(value);
	for (let i = 0; i < 3; i += 1) {
		const next = decoded.replace(/&(#x[0-9a-f]+|#\d+|[a-z][a-z0-9]+);/gi, (match, body) => {
			if (body[0] === '#') {
				const code =
					body[1] === 'x' || body[1] === 'X'
						? Number.parseInt(body.slice(2), 16)
						: Number.parseInt(body.slice(1), 10);
				if (!Number.isFinite(code) || code < 0) {
					return match;
				}
				try {
					return String.fromCodePoint(code);
				} catch {
					return match;
				}
			}
			return NAMED_ENTITIES[body.toLowerCase()] ?? match;
		});
		if (next === decoded) {
			break;
		}
		decoded = next;
	}
	return decoded;
}

/**
 * Detect protocol-relative or backslash authority prefixes.
 *
 * @param {string} value
 * @returns {boolean}
 */
function hasAuthorityPrefix(value) {
	return (
		value.startsWith('//') ||
		value.startsWith('/\\') ||
		value.startsWith('\\/') ||
		value.startsWith('\\')
	);
}

/**
 * Validate an HTTP(S) host using the same rules as the PHP helper.
 *
 * @param {string} hostname
 * @returns {boolean}
 */
function isValidUrlHost(hostname) {
	const host = String(hostname || '')
		.trim()
		.toLowerCase();
	if (!host || host.includes('\\') || host.includes(' ')) {
		return false;
	}
	if (host.startsWith('[')) {
		if (!host.endsWith(']')) {
			return false;
		}
		return isIpv6(host.slice(1, -1));
	}
	if (isIpv4(host) || isIpv6(host)) {
		return true;
	}
	return /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(host);
}

/**
 * @param {string} value
 * @returns {boolean}
 */
function isIpv4(value) {
	const parts = value.split('.');
	if (parts.length !== 4) {
		return false;
	}
	return parts.every((part) => /^(?:0|[1-9]\d{0,2})$/.test(part) && Number(part) <= 255);
}

/**
 * @param {string} value
 * @returns {boolean}
 */
function isIpv6(value) {
	if (!value.includes(':')) {
		return false;
	}
	try {
		const parsed = new URL(`http://[${value}]/`);
		return parsed.hostname.replace(/^\[|\]$/g, '').toLowerCase() === value.toLowerCase() || parsed.hostname.includes(':');
	} catch {
		return false;
	}
}

/**
 * Validate an absolute HTTP(S) URL, requiring `://` and a real host.
 *
 * @param {string} value
 * @returns {boolean}
 */
function isSafeHttpUrl(value) {
	if (!/^https?:\/\//i.test(value)) {
		return false;
	}
	const authority = value.slice(value.indexOf('://') + 3);
	if (!authority || authority.startsWith('/') || authority.startsWith('\\')) {
		return false;
	}
	try {
		const parsed = new URL(value);
		if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
			return false;
		}
		const hostname = parsed.hostname.replace(/^\[|\]$/g, '');
		return isValidUrlHost(hostname) || isValidUrlHost(parsed.hostname);
	} catch {
		return false;
	}
}

/**
 * Canonical URL safety check.
 *
 * @param {unknown} rawUrl
 * @param {{ allowEmpty?: boolean, allowTel?: boolean }} [policy]
 * @returns {boolean}
 */
export function isSafeUrl(rawUrl, policy = {}) {
	const allowEmpty = policy.allowEmpty === true;
	const allowTel = policy.allowTel === true;

	if (typeof rawUrl !== 'string') {
		return false;
	}

	const value = rawUrl.trim();
	if (!value) {
		return allowEmpty;
	}
	if (hasControlChars(value) || value.includes('\\')) {
		return false;
	}

	const decoded = decodeUrlEntities(value);
	if (hasControlChars(decoded) || decoded.includes('\\')) {
		return false;
	}

	const probe = decoded.replace(/\s+/g, '').toLowerCase();
	if (/^(?:javascript|data|vbscript|file):/.test(probe)) {
		return false;
	}
	if (hasAuthorityPrefix(value) || hasAuthorityPrefix(decoded)) {
		return false;
	}
	if (value.includes(' ') || decoded.includes(' ')) {
		return false;
	}
	if (decoded.startsWith('#') || decoded.startsWith('?')) {
		return true;
	}

	const schemeMatch = decoded.match(/^([a-z][a-z0-9+.-]*):/i);
	if (schemeMatch) {
		const scheme = schemeMatch[1].toLowerCase();
		if (scheme === 'http' || scheme === 'https') {
			return isSafeHttpUrl(decoded);
		}
		if (scheme === 'mailto') {
			return decoded.length > 7;
		}
		if (scheme === 'tel') {
			return allowTel && decoded.length > 4;
		}
		return false;
	}

	return true;
}

/**
 * Link-oriented alias that allows `tel:` unless the caller overrides policy.
 *
 * @param {unknown} rawUrl
 * @param {{ allowEmpty?: boolean, allowTel?: boolean }} [policy]
 * @returns {boolean}
 */
export function isSafeLinkUrl(rawUrl, policy = {}) {
	return isSafeUrl(rawUrl, { allowTel: true, ...policy });
}

/**
 * Extract candidate URLs from an HTML `srcset` attribute.
 *
 * @param {unknown} srcset
 * @returns {string[]}
 */
export function extractSrcsetUrls(srcset) {
	const value = String(srcset || '').trim();
	if (!value) {
		return [];
	}
	const urls = [];
	for (const candidate of value.split(',')) {
		const trimmed = candidate.trim();
		if (!trimmed) {
			continue;
		}
		const url = trimmed.split(/\s+/, 1)[0];
		if (url) {
			urls.push(url);
		}
	}
	return urls;
}
