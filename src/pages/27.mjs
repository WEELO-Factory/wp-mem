import { canViewPage } from './20.mjs';

function normalizePagePath(rawPath) {
    if (typeof rawPath !== 'string' || rawPath.length === 0) {
        return '';
    }
    let pathname = rawPath;
    if (/^https?:\/\//i.test(rawPath)) {
        try {
            pathname = new URL(rawPath).pathname;
        } catch {
            pathname = rawPath;
        }
    }
    pathname = pathname.split('?')[0];
    if (pathname.length > 1 && pathname.endsWith('/')) {
        pathname = pathname.slice(0, -1);
    }
    return pathname;
}

function resolveBlockAnchor(block) {
    if (typeof block?.anchor === 'string' && block.anchor.trim().length > 0) {
        return block.anchor.trim();
    }
    return `block-${block.id}`;
}

function flattenBlocks(blocks, output = []) {
    if (!Array.isArray(blocks)) {
        return output;
    }
    for (const block of blocks) {
        if (!block || typeof block !== 'object') {
            continue;
        }
        output.push(block);
        if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
            flattenBlocks(block.innerBlocks, output);
        }
    }
    return output;
}

export function buildBlockDeepLink({ page, blockId } = /** @type {any} */ ({})) {
    if (!page || typeof page.path !== 'string') {
        return { ok: false, error: 'not_found' };
    }

    const allBlocks = flattenBlocks(page.blocks);
    const targetBlock = allBlocks.find((block) => block.id === blockId);
    if (!targetBlock) {
        return { ok: false, error: 'block_not_found' };
    }

    const anchor = resolveBlockAnchor(targetBlock);
    const basePath = page.path.split('#')[0];

    return {
        ok: true,
        anchor,
        href: `${basePath}#${anchor}`,
    };
}

export function resolveBlockDeepLink({ href, pages, viewer } = /** @type {any} */ ({})) {
    if (typeof href !== 'string' || href.length === 0) {
        return { ok: false, error: 'invalid_href' };
    }

    const hashIndex = href.indexOf('#');
    const rawPath = hashIndex === -1 ? href : href.slice(0, hashIndex);
    const rawFragment = hashIndex === -1 ? '' : href.slice(hashIndex + 1);
    let fragment = rawFragment;
    try {
        fragment = decodeURIComponent(rawFragment);
    } catch {
        fragment = rawFragment;
    }

    const normalizedPath = normalizePagePath(rawPath);
    const pageList = Array.isArray(pages) ? pages : [];
    const targetPage = pageList.find((page) => normalizePagePath(page?.path) === normalizedPath);

    if (!targetPage) {
        return { ok: false, error: 'not_found' };
    }

    if (!canViewPage(targetPage, viewer)) {
        return { ok: false, error: 'forbidden' };
    }

    if (!fragment) {
        return { ok: false, error: 'block_not_found' };
    }

    const allBlocks = flattenBlocks(targetPage.blocks);
    const blockIndex = allBlocks.findIndex((block) => resolveBlockAnchor(block) === fragment);
    if (blockIndex === -1) {
        return { ok: false, error: 'block_not_found' };
    }

    const targetBlock = allBlocks[blockIndex];
    return {
        ok: true,
        pageId: targetPage.id,
        blockId: targetBlock.id,
        blockIndex,
        blockType: targetBlock.type,
    };
}
