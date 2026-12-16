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

function relativeLuminance([r, g, b]) {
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
    baseTheme = {},
    page,
} = {}) {
    const useHighContrast = Boolean(forcedColors) || Boolean(highContrast);

    return {
        view,
        mode: useHighContrast ? 'high-contrast' : 'standard',
        tokens: useHighContrast ? { ...HIGH_CONTRAST_TOKENS } : structuredClone(baseTheme),
        page: structuredClone(page),
    };
}

export function auditContrastTokens({ minRatio = 7, pairs = {} } = {}) {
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
