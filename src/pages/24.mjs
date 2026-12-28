import { canViewPage } from './20.mjs';

export function searchLinkTargets({ pages, query = '', viewer, limit = null, excludePageId = null } = /** @type {any} */ ({})) {
    const pageList = Array.isArray(pages) ? pages : [];
    const normalizedQuery = typeof query === 'string' ? query.trim().toLowerCase() : '';

    const filtered = pageList
        .filter((page) => {
            if (excludePageId != null && page?.id === excludePageId) {
                return false;
            }
            if (!canViewPage(page, viewer)) {
                return false;
            }
            if (!normalizedQuery) {
                return true;
            }
            const title = typeof page.title === 'string' ? page.title.toLowerCase() : '';
            const path = typeof page.path === 'string' ? page.path.toLowerCase() : '';
            return title.includes(normalizedQuery) || path.includes(normalizedQuery);
        })
        .sort((a, b) => String(a.title ?? '').localeCompare(String(b.title ?? ''), 'en', { sensitivity: 'base' }))
        .map((page) => ({
            id: page.id,
            title: page.title,
            path: page.path,
            status: page.status,
        }));

    if (Number.isInteger(limit) && limit > 0) {
        return filtered.slice(0, limit);
    }

    return filtered;
}

function sliceSegment(segment, from, to) {
    const text = segment.text.slice(from, to);
    if (!text) {
        return null;
    }
    return { ...structuredClone(segment), text };
}

export function applyInternalLink({ segments, selection, targetPageId, pages, viewer } = /** @type {any} */ ({})) {
    const pageList = Array.isArray(pages) ? pages : [];
    const targetPage = pageList.find((page) => page.id === targetPageId);

    if (!targetPage || targetPage.status === 'trash') {
        return { ok: false, error: 'target_unavailable' };
    }
    if (viewer && !canViewPage(targetPage, viewer)) {
        return { ok: false, error: 'target_unavailable' };
    }

    const segmentList = Array.isArray(segments) ? segments : [];
    const totalLength = segmentList.reduce((sum, segment) => sum + (segment?.text?.length ?? 0), 0);

    if (
        !selection ||
        typeof selection.start !== 'number' ||
        typeof selection.end !== 'number' ||
        selection.start < 0 ||
        selection.end <= selection.start ||
        selection.end > totalLength
    ) {
        return { ok: false, error: 'invalid_selection' };
    }

    const { start, end } = selection;
    const beforeSegments = [];
    const afterSegments = [];
    let selectedText = '';
    let offset = 0;

    for (const segment of segmentList) {
        const text = typeof segment?.text === 'string' ? segment.text : '';
        const segStart = offset;
        const segEnd = offset + text.length;
        offset = segEnd;

        if (segEnd <= start) {
            beforeSegments.push(structuredClone(segment));
            continue;
        }
        if (segStart >= end) {
            afterSegments.push(structuredClone(segment));
            continue;
        }

        if (segStart < start) {
            const prefix = sliceSegment(segment, 0, start - segStart);
            if (prefix) {
                beforeSegments.push(prefix);
            }
        }

        const overlapStart = Math.max(segStart, start) - segStart;
        const overlapEnd = Math.min(segEnd, end) - segStart;
        selectedText += text.slice(overlapStart, overlapEnd);

        if (segEnd > end) {
            const suffix = sliceSegment(segment, end - segStart, text.length);
            if (suffix) {
                afterSegments.push(suffix);
            }
        }
    }

    const linkSegment = {
        type: 'link',
        text: selectedText,
        targetPageId: targetPage.id,
        href: targetPage.path,
    };

    const merged = [];
    for (const segment of [...beforeSegments, linkSegment, ...afterSegments]) {
        const previous = merged[merged.length - 1];
        if (previous && previous.type === 'text' && segment.type === 'text') {
            previous.text += segment.text;
        } else {
            merged.push(segment);
        }
    }

    return {
        ok: true,
        segments: merged,
    };
}
