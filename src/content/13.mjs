const HTML_ESCAPE_MAP = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
};

const NAMED_HTML_ENTITIES = {
    amp: '&',
    lt: '<',
    gt: '>',
    quot: '"',
    apos: "'",
    '#39': "'",
};

function normalizeLineEndings(text) {
    return String(text ?? '').replace(/\r\n?/g, '\n');
}

function escapeHtmlText(text) {
    return text.replace(/[&<>]/g, (char) => HTML_ESCAPE_MAP[char]);
}

function decodeHtmlEntitiesOnce(text) {
    return text.replace(
        /&(amp|lt|gt|quot|apos|#39|#(\d+)|#x([0-9a-fA-F]+));/g,
        (match, entity, decimal, hex) => {
            if (decimal !== undefined) {
                return String.fromCodePoint(Number.parseInt(decimal, 10));
            }
            if (hex !== undefined) {
                return String.fromCodePoint(Number.parseInt(hex, 16));
            }
            return NAMED_HTML_ENTITIES[entity] ?? match;
        },
    );
}

export function renderCodeBlock({ code = '' } = /** @type {any} */ ({})) {
    const normalized = normalizeLineEndings(code);
    const escaped = escapeHtmlText(normalized);
    return `<pre class="wp-block-code"><code>${escaped}</code></pre>`;
}

export function extractCodeFromBlock({ html = '' } = /** @type {any} */ ({})) {
    const source = String(html ?? '');
    const codeMatch = source.match(/<code\b[^>]*>([\s\S]*?)<\/code>/i);
    const rawContent = codeMatch
        ? codeMatch[1]
        : (source.match(/<pre\b[^>]*>([\s\S]*?)<\/pre>/i)?.[1] ?? source);
    const withNewlines = rawContent.replace(/<br\s*\/?>/gi, '\n');

    return decodeHtmlEntitiesOnce(normalizeLineEndings(withNewlines));
}
