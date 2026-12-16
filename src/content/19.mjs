export function saveUnsyncedTemplate({ templates = [], id, name, pageTemplate, blocks = [] } = {}) {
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
} = {}) {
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

export function editPageContent({ templates = [], pages = [], pageId, blockIndex, text } = {}) {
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
