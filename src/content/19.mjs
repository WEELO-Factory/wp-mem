export function saveUnsyncedTemplate({ templates = [], id, name, pageTemplate, blocks = [] } = /** @type {any} */ ({})) {
    const nextTemplates = structuredClone(templates);
    const entry = {
        id,
        name,
        synced: false,
        pageTemplate,
        blocks: structuredClone(blocks),
    };

    const existingIndex = nextTemplates.findIndex((template) => template.id === id);
    if (existingIndex !== -1) {
        nextTemplates[existingIndex] = entry;
    } else {
        nextTemplates.push(entry);
    }

    return nextTemplates;
}

export function createPageFromTemplate({
    templates = [],
    pages = [],
    templateId,
    pageId,
    title,
} = /** @type {any} */ ({})) {
    const nextTemplates = structuredClone(templates);
    const nextPages = structuredClone(pages);

    const template = nextTemplates.find((entry) => entry.id === templateId);
    if (!template) {
        return {
            ok: false,
            error: 'template-not-found',
            templates: nextTemplates,
            pages: nextPages,
        };
    }

    const blocks = (template.blocks ?? []).map((block, index) => ({
        id: `${pageId}-b${index + 1}`,
        ...structuredClone(block),
    }));

    nextPages.push({
        id: pageId,
        title,
        pageTemplate: template.pageTemplate,
        blocks,
    });

    return {
        ok: true,
        error: null,
        templates: nextTemplates,
        pages: nextPages,
    };
}

export function editPageContent({ templates = [], pages = [], pageId, blockIndex, text } = /** @type {any} */ ({})) {
    const nextTemplates = structuredClone(templates);
    const nextPages = structuredClone(pages);

    const targetPage = nextPages.find((page) => page.id === pageId);
    if (
        targetPage &&
        Array.isArray(targetPage.blocks) &&
        typeof blockIndex === 'number' &&
        blockIndex >= 0 &&
        blockIndex < targetPage.blocks.length
    ) {
        targetPage.blocks[blockIndex].text = text;
    }

    return {
        templates: nextTemplates,
        pages: nextPages,
    };
}

/**
 * Validate a template block referencing a PDF File block or embed against
 * accessible attachment metadata (#19).
 *
 * Accepts core/file blocks backed by an accessible application/pdf attachment whose
 * inline preview object points strictly to that attachment URL; rejects unavailable
 * attachments, non-PDF objects, mismatched URLs, and arbitrary embedded markup.
 *
 * @param {{ block?: Record<string, any>, attachments?: Record<string, { accessible?: boolean, mimeType?: string, url?: string }> }} input
 * @returns {{ ok: boolean, error: string|null, displayPreview: boolean }}
 */
export function validateTemplateFileBlock({ block = null, attachments = {} } = /** @type {any} */ ({})) {
    if (!block || typeof block !== 'object') {
        return { ok: false, error: 'invalid-block', displayPreview: false };
    }
    const blockName = String(block.blockName ?? '');
    const html = String(block.innerHTML ?? '');

    if (
        /<\s*(?:script|iframe|frame|frameset|embed|applet|svg|math|style|form|input|textarea|select)\b/i.test(html) ||
        /<[^>]+\bon[a-z]+\s*=/i.test(html) ||
        /\b(?:href|src|data)\s*=\s*["']?\s*(?:javascript|vbscript|data)\s*:/i.test(html)
    ) {
        return { ok: false, error: 'unsafe-markup', displayPreview: false };
    }

    const hasObject = /<\s*object\b/i.test(html);
    if (blockName !== 'core/file') {
        return hasObject
            ? { ok: false, error: 'unsafe-markup', displayPreview: false }
            : { ok: true, error: null, displayPreview: false };
    }

    const attachmentId = block.attrs?.id;
    const hasPreview = hasObject || Boolean(block.attrs?.displayPreview);
    const attachment = attachmentId ? attachments[String(attachmentId)] : null;

    if (attachmentId && (!attachment || !attachment.accessible)) {
        return { ok: false, error: 'media-forbidden', displayPreview: false };
    }

    if (!hasPreview) {
        return { ok: true, error: null, displayPreview: false };
    }

    if (!attachment) {
        return { ok: false, error: 'unsafe-markup', displayPreview: false };
    }

    if (String(attachment.mimeType ?? '').toLowerCase() !== 'application/pdf') {
        return { ok: false, error: 'unsafe-markup', displayPreview: false };
    }

    if (hasObject) {
        const objMatch = html.match(/<object\b([^>]*)>([\s\S]*?)<\/object>/i);
        const openCount = (html.match(/<\s*object\b/gi) || []).length;
        if (!objMatch || openCount !== 1 || objMatch[2].trim() !== '') {
            return { ok: false, error: 'unsafe-markup', displayPreview: false };
        }
        const attrs = objMatch[1];
        const typeMatch = attrs.match(/\btype\s*=\s*["']([^"']+)["']/i);
        const classMatch = attrs.match(/\bclass\s*=\s*["']([^"']+)["']/i);
        const dataMatch = attrs.match(/\bdata\s*=\s*["']([^"']+)["']/i);
        if (
            !typeMatch ||
            typeMatch[1].toLowerCase() !== 'application/pdf' ||
            !classMatch ||
            !classMatch[1].split(/\s+/).includes('wp-block-file__embed') ||
            !dataMatch ||
            dataMatch[1] !== attachment.url
        ) {
            return { ok: false, error: 'unsafe-markup', displayPreview: false };
        }
    }

    return { ok: true, error: null, displayPreview: true };
}
