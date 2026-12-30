/**
 * Shared embedded editor frame detection and parent-frame messaging helpers.
 *
 * Node-safe: no top-level DOM or window reads.
 */

/**
 * Detect whether the current editor screen is running embedded inside the wp-mem workspace frame.
 *
 * @param {{ wpMemEmbedConfig?: unknown, location?: { search?: string } | null } | null | undefined} [win]
 * @returns {boolean}
 */
export function isEmbeddedEditor(win = typeof window !== 'undefined' ? window : null) {
	try {
		if (!win) {
			return false;
		}
		if (win.wpMemEmbedConfig) {
			return true;
		}
		const search = win.location && typeof win.location.search === 'string' ? win.location.search : '';
		return new URLSearchParams(search).get('wp_mem_embed') === '1';
	} catch (_err) {
		return false;
	}
}

/**
 * Post a structured message to the same-origin parent workspace frame.
 * Silently ignores cross-origin or detached frame errors.
 *
 * @param {any} message
 * @param {string} [targetOrigin]
 * @param {{ parent?: { postMessage?: (message: unknown, targetOrigin: string) => void } | null, location?: { origin?: string } | null } | null | undefined} [win]
 * @returns {boolean}
 */
export function postToParent(message, targetOrigin, win = typeof window !== 'undefined' ? window : null) {
	try {
		if (!win || !win.parent || win.parent === win) {
			return false;
		}
		const origin =
			typeof targetOrigin === 'string' && targetOrigin
				? targetOrigin
				: win.location && typeof win.location.origin === 'string'
					? win.location.origin
					: '';
		if (!origin) {
			return false;
		}
		win.parent.postMessage(message, origin);
		return true;
	} catch (_err) {
		// Ignore cross-origin or detached parent errors.
		return false;
	}
}
