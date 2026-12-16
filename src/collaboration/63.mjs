const EDITORIAL_ROLES = new Set(['editor', 'administrator', 'admin']);

function canViewEditorialNotes(viewerRole) {
    return typeof viewerRole === 'string' && EDITORIAL_ROLES.has(viewerRole.trim().toLowerCase());
}

function compareCreatedAt(a, b) {
    const aMs = typeof a.createdAt === 'string' ? Date.parse(a.createdAt) : Number.NaN;
    const bMs = typeof b.createdAt === 'string' ? Date.parse(b.createdAt) : Number.NaN;

    if (!Number.isNaN(aMs) && !Number.isNaN(bMs) && aMs !== bMs) {
        return aMs - bMs;
    }

    const aStr = String(a.createdAt ?? '');
    const bStr = String(b.createdAt ?? '');
    if (aStr !== bStr) {
        return aStr < bStr ? -1 : 1;
    }

    const aId = String(a.id ?? '');
    const bId = String(b.id ?? '');
    return aId < bId ? -1 : aId > bId ? 1 : 0;
}

function buildThreadsForVisibility(entries) {
    const sorted = [...entries].sort(compareCreatedAt);
    const byId = new Map();

    for (const entry of sorted) {
        if (entry && entry.id != null && !byId.has(entry.id)) {
            byId.set(entry.id, entry);
        }
    }

    const roots = new Map();
    for (const entry of sorted) {
        if (!entry || entry.id == null || entry.parentId != null) {
            continue;
        }
        if (!roots.has(entry.id)) {
            roots.set(entry.id, {
                id: entry.id,
                authorId: entry.authorId,
                authorName: entry.authorName,
                body: entry.body,
                createdAt: entry.createdAt,
                replies: [],
            });
        }
    }

    function findRootId(entry) {
        const visited = new Set([entry.id]);
        let currentParentId = entry.parentId;
        while (currentParentId != null) {
            if (visited.has(currentParentId)) {
                return null;
            }
            visited.add(currentParentId);
            if (roots.has(currentParentId)) {
                return currentParentId;
            }
            const parent = byId.get(currentParentId);
            if (!parent) {
                return null;
            }
            currentParentId = parent.parentId;
        }
        return null;
    }

    for (const entry of sorted) {
        if (!entry || entry.id == null || entry.parentId == null) {
            continue;
        }
        const rootId = findRootId(entry);
        if (rootId === null) {
            continue;
        }
        roots.get(rootId).replies.push({
            id: entry.id,
            authorId: entry.authorId,
            authorName: entry.authorName,
            body: entry.body,
            createdAt: entry.createdAt,
        });
    }

    return Array.from(roots.values());
}

/**
 * Build threaded public discussions and separate private editorial notes for a single page.
 */
export function buildPageDiscussion(input) {
    if (!input || typeof input !== 'object') {
        return {
            pageId: null,
            canPostPublicComment: false,
            publicThreads: [],
            editorialNotes: [],
        };
    }

    const { pageId = null, discussionEnabled = false, viewerRole = 'reader', entries = [] } = input;
    const list = Array.isArray(entries) ? entries : [];

    const pageEntries = list.filter((entry) => entry && entry.pageId === pageId);
    const publicEntries = pageEntries.filter((entry) => entry.visibility === 'public');
    const noteEntries = canViewEditorialNotes(viewerRole)
        ? pageEntries.filter((entry) => entry.visibility === 'editorial_note')
        : [];

    return {
        pageId,
        canPostPublicComment: Boolean(discussionEnabled),
        publicThreads: buildThreadsForVisibility(publicEntries),
        editorialNotes: buildThreadsForVisibility(noteEntries),
    };
}
