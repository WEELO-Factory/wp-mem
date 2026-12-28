/**
 * Canonical CSS color validation and sanitization for workspace reading (#5, #6, #601).
 */

const SAFE_COLOR_KEYWORDS = new Set([
	'transparent',
	'currentcolor',
	'aliceblue',
	'antiquewhite',
	'aqua',
	'aquamarine',
	'azure',
	'beige',
	'bisque',
	'black',
	'blanchedalmond',
	'blue',
	'blueviolet',
	'brown',
	'burlywood',
	'cadetblue',
	'chartreuse',
	'chocolate',
	'coral',
	'cornflowerblue',
	'cornsilk',
	'crimson',
	'cyan',
	'darkblue',
	'darkcyan',
	'darkgoldenrod',
	'darkgray',
	'darkgreen',
	'darkgrey',
	'darkkhaki',
	'darkmagenta',
	'darkolivegreen',
	'darkorange',
	'darkorchid',
	'darkred',
	'darksalmon',
	'darkseagreen',
	'darkslateblue',
	'darkslategray',
	'darkslategrey',
	'darkturquoise',
	'darkviolet',
	'deeppink',
	'deepskyblue',
	'dimgray',
	'dimgrey',
	'dodgerblue',
	'firebrick',
	'floralwhite',
	'forestgreen',
	'fuchsia',
	'gainsboro',
	'ghostwhite',
	'gold',
	'goldenrod',
	'gray',
	'green',
	'greenyellow',
	'grey',
	'honeydew',
	'hotpink',
	'indianred',
	'indigo',
	'ivory',
	'khaki',
	'lavender',
	'lavenderblush',
	'lawngreen',
	'lemonchiffon',
	'lightblue',
	'lightcoral',
	'lightcyan',
	'lightgoldenrodyellow',
	'lightgray',
	'lightgreen',
	'lightgrey',
	'lightpink',
	'lightsalmon',
	'lightseagreen',
	'lightskyblue',
	'lightslategray',
	'lightslategrey',
	'lightsteelblue',
	'lightyellow',
	'lime',
	'limegreen',
	'linen',
	'magenta',
	'maroon',
	'mediumaquamarine',
	'mediumblue',
	'mediumorchid',
	'mediumpurple',
	'mediumseagreen',
	'mediumslateblue',
	'mediumspringgreen',
	'mediumturquoise',
	'mediumvioletred',
	'midnightblue',
	'mintcream',
	'mistyrose',
	'moccasin',
	'navajowhite',
	'navy',
	'oldlace',
	'olive',
	'olivedrab',
	'orange',
	'orangered',
	'orchid',
	'palegoldenrod',
	'palegreen',
	'paleturquoise',
	'palevioletred',
	'papayawhip',
	'peachpuff',
	'peru',
	'pink',
	'plum',
	'powderblue',
	'purple',
	'rebeccapurple',
	'red',
	'rosybrown',
	'royalblue',
	'saddlebrown',
	'salmon',
	'sandybrown',
	'seagreen',
	'seashell',
	'sienna',
	'silver',
	'skyblue',
	'slateblue',
	'slategray',
	'slategrey',
	'snow',
	'springgreen',
	'steelblue',
	'tan',
	'teal',
	'thistle',
	'tomato',
	'turquoise',
	'violet',
	'wheat',
	'white',
	'whitesmoke',
	'yellow',
	'yellowgreen',
]);

/**
 * @param {string} token
 * @returns {boolean}
 */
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

/**
 * @param {string} token
 * @returns {boolean}
 */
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
 * Reject control characters and CSS breakouts without a control-character regex.
 *
 * @param {string} value
 * @returns {boolean}
 */
function hasUnsafeColorChars(value) {
	for (let i = 0; i < value.length; i += 1) {
		const code = value.charCodeAt(i);
		if (code <= 0x1f || code === 0x7f) {
			return true;
		}
		const ch = value[i];
		if (ch === ';' || ch === '\\' || ch === '!' || ch === '{' || ch === '}' || ch === "'" || ch === '"' || ch === '<' || ch === '>') {
			return true;
		}
	}
	return value.includes('/*') || value.includes('*/');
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
	if (hasUnsafeColorChars(value)) {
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
		if (!isValidRgbChannel(spaceParts[1]) || !isValidRgbChannel(spaceParts[2]) || !isValidRgbChannel(spaceParts[3])) {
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
