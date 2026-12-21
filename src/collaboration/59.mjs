const SHARE_LINK_CAPABILITIES = Object.freeze({
    view: Object.freeze({ view: true, comment: false, edit: false }),
    comment: Object.freeze({ view: true, comment: true, edit: false }),
    edit: Object.freeze({ view: true, comment: true, edit: true }),
});

const NO_CAPABILITIES = Object.freeze({ view: false, comment: false, edit: false });

function constantTimeEquals(a, b) {
    if (typeof a !== 'string' || typeof b !== 'string') {
        return false;
    }

    const maxLength = Math.max(a.length, b.length);
    let diff = a.length ^ b.length;

    for (let i = 0; i < maxLength; i += 1) {
        const charA = i < a.length ? a.charCodeAt(i) : 0;
        const charB = i < b.length ? b.charCodeAt(i) : 0;
        diff |= charA ^ charB;
    }

    return diff === 0;
}

function isTimestampReached(timestamp, now) {
    if (timestamp == null || timestamp === '') {
        return false;
    }

    if (now == null) {
        return true;
    }

    const targetMs = Date.parse(timestamp);
    const nowMs = Date.parse(now);

    if (Number.isNaN(targetMs) || Number.isNaN(nowMs)) {
        return true;
    }

    return targetMs <= nowMs;
}

function denyAccess(pageId, reason) {
    return {
        allowed: false,
        pageId,
        level: null,
        capabilities: { ...NO_CAPABILITIES },
        reason,
    };
}

/**
 * Resolve page capabilities for a share-link access level.
 */
export function capabilitiesForShareLinkLevel(level) {
    if (typeof level !== 'string' || !Object.hasOwn(SHARE_LINK_CAPABILITIES, level)) {
        return null;
    }

    return { ...SHARE_LINK_CAPABILITIES[level] };
}

/**
 * Evaluate whether an opaque share-link token grants access to a requested page.
 */
export function evaluateShareLinkAccess(input) {
    if (!input || typeof input !== 'object') {
        return denyAccess(null, 'invalid_request');
    }

    const { links, pages, token, requestedPageId, now = null } = input;
    const pageId = requestedPageId ?? null;

    if (pageId === null || typeof token !== 'string' || token.trim() === '') {
        return denyAccess(pageId, 'invalid_token');
    }

    const linkList = Array.isArray(links) ? links : [];
    let matchedLink = null;

    for (const candidate of linkList) {
        if (!candidate || typeof candidate.token !== 'string') {
            continue;
        }
        if (constantTimeEquals(candidate.token, token)) {
            matchedLink = candidate;
        }
    }

    if (!matchedLink) {
        return denyAccess(pageId, 'invalid_token');
    }

    if (matchedLink.pageId !== pageId) {
        return denyAccess(pageId, 'page_mismatch');
    }

    if (matchedLink.revoked === true || isTimestampReached(matchedLink.revokedAt, now)) {
        return denyAccess(pageId, 'revoked');
    }

    if (matchedLink.expiresAt != null && isTimestampReached(matchedLink.expiresAt, now)) {
        return denyAccess(pageId, 'expired');
    }

    let targetPage = null;
    if (Array.isArray(pages) && pages.length > 0) {
        targetPage = pages.find((page) => page && page.id === pageId);
        if (!targetPage) {
            return denyAccess(pageId, 'page_not_found');
        }
    }

    const capabilities = capabilitiesForShareLinkLevel(matchedLink.level);
    if (!capabilities) {
        return denyAccess(pageId, 'invalid_level');
    }

    const discussionClosed =
        input.commentsOpen === false ||
        input.discussionEnabled === false ||
        targetPage?.commentsOpen === false ||
        targetPage?.discussionEnabled === false ||
        targetPage?.commentStatus === 'closed';

    if (discussionClosed) {
        capabilities.comment = false;
    }

    const effectiveLevel =
        discussionClosed && matchedLink.level === 'comment' ? 'view' : matchedLink.level;

    return {
        allowed: true,
        pageId,
        level: effectiveLevel,
        capabilities,
        reason: null,
    };
}
