import { canViewPage } from './20.mjs';

const REFERENCE_BLOCK_TYPES = new Set(['page-link', 'button-link']);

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

export function resolvePageReferences({ blocks, pages, viewer } = {}) {
    const pageById = new Map((Array.isArray(pages) ? pages : []).map((page) => [page.id, page]));
    const referenceBlocks = collectReferenceBlocks(blocks);
    const resolved = [];

    for (const block of referenceBlocks) {
        const targetPage = pageById.get(block.targetPageId);
        if (!targetPage || !canViewPage(targetPage, viewer)) {
            continue;
        }

        const customLabel = typeof block.label === 'string' ? block.label.trim() : '';
        const label = customLabel.length > 0 ? block.label : targetPage.title;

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
