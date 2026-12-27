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

/**
 * Describe comment availability and permitted recovery actions for a workspace page or draft.
 * Keeps controls strictly aligned with existing comment/edit permissions.
 */
export function describeCommentAvailability(input) {
    const state = input && typeof input === 'object' ? input : {};
    const commentsOpen = Boolean(state.commentsOpen);
    const canComment = Boolean(state.canComment);
    const canEdit = Boolean(state.canEdit);
    const postStatus = typeof state.postStatus === 'string' ? state.postStatus.trim().toLowerCase() : 'publish';
    const hasComments = Boolean(state.hasComments || Number(state.commentCount || 0) > 0);
    const isDraft = postStatus === 'draft';
    const subject = isDraft ? 'this draft' : 'this page';

    if (commentsOpen && canComment) {
        return {
            state: 'open',
            canPost: true,
            canEnableComments: false,
            canSwitchToNotes: false,
            hasComments,
            reason: '',
        };
    }

    if (!commentsOpen && canEdit) {
        return {
            state: 'closed_can_enable',
            canPost: false,
            canEnableComments: true,
            canSwitchToNotes: true,
            hasComments,
            reason: isDraft
                ? 'Comments are turned off on this draft. Enable comments to start a discussion, or use Private notes for editor-only feedback.'
                : 'Comments are turned off on this page. Enable comments to allow new replies, or use Private notes for editor-only feedback.',
        };
    }

    if (!commentsOpen) {
        return {
            state: 'closed_readonly',
            canPost: false,
            canEnableComments: false,
            canSwitchToNotes: false,
            hasComments,
            reason: canComment
                ? `Comments are turned off on ${subject}. Ask an editor to enable comments before posting.`
                : `Comments are turned off on ${subject}. You have read access. Ask an editor to enable comments.`,
        };
    }

    return {
        state: 'view_only',
        canPost: false,
        canEnableComments: false,
        canSwitchToNotes: false,
        hasComments,
        reason: 'Your current access lets you read comments, but not post new ones.',
    };
}

/**
 * Describe public theme vs workspace discussion visibility for a WordPress page.
 * Reflects the core WordPress Comments block prerequisite on block themes whose
 * Pages template omits the Comments block while preserving public rendering and
 * keeping private editorial notes off public views.
 */
export function describePublicCommentsAvailability(input) {
    const state = input && typeof input === 'object' ? input : {};
    const commentsOpen = Boolean(state.commentsOpen);
    const postStatus = typeof state.postStatus === 'string' ? state.postStatus.trim().toLowerCase() : 'publish';
    const hasCommentsBlock = Boolean(state.hasCommentsBlock);
    const isSignedIn = Boolean(state.isSignedIn);
    const canRead = Boolean(state.canRead);
    const canEdit = Boolean(state.canEdit);
    const isPubliclyViewable = postStatus === 'publish' && !state.passwordProtected;

    const publicThemeShowsComments = isPubliclyViewable && hasCommentsBlock;
    const publicThemeCanSubmit = publicThemeShowsComments && commentsOpen;
    const workspaceDiscussAvailable = isSignedIn && canRead && (commentsOpen || canEdit);

    return {
        publicThemeShowsComments,
        publicThemeCanSubmit,
        workspaceDiscussAvailable,
        privateNotesVisible: isSignedIn && canEdit,
        requiresCommentsBlock: isPubliclyViewable && !hasCommentsBlock,
    };
}
