import { canViewPage } from './20.mjs';

const REFERENCE_BLOCK_TYPES = new Set(['page-link', 'button-link']);

function isExternalHref(href) {
    if (typeof href !== 'string') {
        return false;
    }
    const trimmed = href.trim();
    return /^https?:\/\//i.test(trimmed) || /^mailto:/i.test(trimmed) || /^tel:/i.test(trimmed);
}

function collectReferenceBlocks(blocks, output = []) {
    if (!Array.isArray(blocks)) {
        return output;
    }

    for (const block of blocks) {
        if (!block || typeof block !== 'object') {
            continue;
        }
        if (REFERENCE_BLOCK_TYPES.has(block.type)) {
            output.push(block);
        }
        if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
            collectReferenceBlocks(block.innerBlocks, output);
        }
    }

    return output;
}

function resolveReferenceLabel(block, targetPage) {
    const savedLabel = typeof block.label === 'string' ? block.label.trim() : '';
    if (block.labelMode === 'default' || savedLabel.length === 0 || savedLabel === 'Restricted page') {
        return targetPage.title;
    }
    const previousTitles = Array.isArray(targetPage.previousTitles) ? targetPage.previousTitles : [];
    if (previousTitles.includes(savedLabel)) {
        return targetPage.title;
    }
    return block.label;
}

export function resolvePageReferences({ blocks, pages, viewer } = /** @type {any} */ ({})) {
    const pageById = new Map((Array.isArray(pages) ? pages : []).map((page) => [page.id, page]));
    const referenceBlocks = collectReferenceBlocks(blocks);
    const resolved = [];

    for (const block of referenceBlocks) {
        if (block.targetPageId == null && isExternalHref(block.href)) {
            const label = typeof block.label === 'string' && block.label.trim() ? block.label : block.href;
            resolved.push({
                blockId: block.id,
                blockType: block.type,
                targetPageId: null,
                label,
                href: block.href,
                tabIndex: 0,
            });
            continue;
        }

        const targetPage = pageById.get(block.targetPageId);
        if (!targetPage || !canViewPage(targetPage, viewer)) {
            continue;
        }

        const label = resolveReferenceLabel(block, targetPage);

        resolved.push({
            blockId: block.id,
            blockType: block.type,
            targetPageId: targetPage.id,
            label,
            href: targetPage.path,
            tabIndex: 0,
        });
    }

    return resolved;
}
