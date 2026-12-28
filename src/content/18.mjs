import { routeRegex } from '../admin/shared.mjs';

export const HIGH_CONTRAST_TOKENS = Object.freeze({
    text: '#000000',
    background: '#ffffff',
    link: '#0000cc',
    linkUnderline: true,
    selectionText: '#ffffff',
    selectionBackground: '#000000',
    focusOutline: '3px solid #000000',
    menuBorder: '2px solid #000000',
    controlBorder: '2px solid #000000',
});

function parseHexColor(color) {
    if (typeof color !== 'string') {
        return null;
    }
    const normalized = color.trim().replace(/^#/, '');
    if (/^[0-9a-fA-F]{3}$/.test(normalized)) {
        return [
            Number.parseInt(normalized[0] + normalized[0], 16),
            Number.parseInt(normalized[1] + normalized[1], 16),
            Number.parseInt(normalized[2] + normalized[2], 16),
        ];
    }
    if (/^[0-9a-fA-F]{6}$/.test(normalized)) {
        return [
            Number.parseInt(normalized.slice(0, 2), 16),
            Number.parseInt(normalized.slice(2, 4), 16),
            Number.parseInt(normalized.slice(4, 6), 16),
        ];
    }
    return null;
}

/**
 * @param {number[]} rgb
 * @returns {number}
 */
function relativeLuminance(rgb) {
    const [r, g, b] = rgb;
    const [rl, gl, bl] = [r, g, b].map((channel) => {
        const srgb = channel / 255;
        return srgb <= 0.03928 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * rl + 0.7152 * gl + 0.0722 * bl;
}

export function contrastRatio(foreground, background) {
    const fgRgb = parseHexColor(foreground);
    const bgRgb = parseHexColor(background);
    if (!fgRgb || !bgRgb) {
        return 0;
    }

    const l1 = relativeLuminance(fgRgb);
    const l2 = relativeLuminance(bgRgb);
    const lighter = Math.max(l1, l2);
    const darker = Math.min(l1, l2);
    return (lighter + 0.05) / (darker + 0.05);
}

export function resolveContrastMode({
    view = 'reading',
    forcedColors = false,
    highContrast = false,
    baseTheme = /** @type {any} */ ({}),
    page,
} = /** @type {any} */ ({})) {
    const useHighContrast = Boolean(forcedColors) || Boolean(highContrast);

    return {
        view,
        mode: useHighContrast ? 'high-contrast' : 'standard',
        tokens: useHighContrast ? { ...HIGH_CONTRAST_TOKENS } : structuredClone(baseTheme),
        page: structuredClone(page),
    };
}

export function auditContrastTokens({ minRatio = 7, pairs = {} } = /** @type {any} */ ({})) {
    const failingPairs = [];

    for (const [name, pair] of Object.entries(pairs)) {
        if (!Array.isArray(pair) || pair.length < 2) {
            failingPairs.push(name);
            continue;
        }
        const ratio = contrastRatio(pair[0], pair[1]);
        if (ratio < minRatio) {
            failingPairs.push(name);
        }
    }

    return {
        passes: failingPairs.length === 0,
        failingPairs,
    };
}

/**
 * Compute foreground/background pairs for multi-selected blocks and their nested
 * descendants (paragraphs, list items, quote text, and links) under high contrast (#18).
 *
 * @param {Record<string, any>} tokens Contrast token map.
 * @returns {Record<string, [string, string]>}
 */
export function resolveSelectedContrastPairs(tokens = HIGH_CONTRAST_TOKENS) {
    const fg = tokens?.selectionText ?? HIGH_CONTRAST_TOKENS.selectionText;
    const bg = tokens?.selectionBackground ?? HIGH_CONTRAST_TOKENS.selectionBackground;
    return {
        selectedBlock: [fg, bg],
        selectedNestedList: [fg, bg],
        selectedNestedQuote: [fg, bg],
        selectedLink: [fg, bg],
    };
}

const SAFE_WORKSPACE_HASH = routeRegex('safeWorkspaceHash');
const SAFE_ANCHOR_HASH = routeRegex('safeAnchorHash');

/**
 * Validate a workspace route or document anchor hash returned across a contrast toggle POST.
 *
 * Mirrors wp_mem_feature_18_sanitize_return_hash() and the routes emitted by src/admin/boot.mjs.
 *
 * @param {unknown} rawHash
 * @returns {string}
 */
export function sanitizeContrastReturnHash(rawHash = '') {
    // biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII controls in return hashes
    if (typeof rawHash !== 'string' || /[\u0000-\u001F\u007F]/.test(rawHash)) {
        return '';
    }
    const candidate = rawHash.trim();
    // biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII controls and hash breakout characters
    if (!candidate || candidate[0] !== '#' || /[\u0000-\u0020\u007F<>"'\\]/.test(candidate)) {
        return '';
    }
    if (SAFE_WORKSPACE_HASH.test(candidate) || SAFE_ANCHOR_HASH.test(candidate)) {
        return candidate;
    }
    return '';
}

/**
 * Resolve the safe same-origin return URL when toggling the workspace high-contrast
 * preference so active reader, editor, anchor and database calendar routes survive
 * the POST redirect (#18, #413).
 *
 * @param {{ referer?: string, returnHash?: string, fallbackUrl?: string, origin?: string }} input
 * @returns {string}
 */
export function resolveContrastReturnUrl({
    referer = '',
    returnHash = '',
    fallbackUrl = 'https://example.test/',
    origin = 'https://example.test',
} = /** @type {any} */ ({})) {
    const safeFallback = (() => {
        try {
            const parsed = new URL(fallbackUrl, origin);
            return parsed.origin === origin && !parsed.username && !parsed.password
                ? parsed.href.split('#')[0]
                : origin + '/';
        } catch {
            return origin + '/';
        }
    })();

    let base = safeFallback;
    if (typeof referer === 'string' && referer.trim()) {
        const rawReferer = referer.trim();
        // biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII controls in referer URLs
        if (/[\u0000-\u0020\u007F\\]/.test(rawReferer)) {
            return safeFallback;
        }
        try {
            const parsed = new URL(rawReferer, origin);
            if (
                parsed.origin !== origin ||
                (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') ||
                parsed.username ||
                parsed.password
            ) {
                return safeFallback;
            }
            base = parsed.href.split('#')[0];
        } catch {
            return safeFallback;
        }
    }

    const safeHash = sanitizeContrastReturnHash(returnHash);
    return safeHash ? base + safeHash : base;
}
