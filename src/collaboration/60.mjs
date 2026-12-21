const GUEST_ROLE_CAPABILITIES = Object.freeze({
    viewer: Object.freeze({ view: true, comment: false, edit: false }),
    commenter: Object.freeze({ view: true, comment: true, edit: false }),
    editor: Object.freeze({ view: true, comment: true, edit: true }),
});

const GUEST_ROLE_PRIORITY = Object.freeze({
    viewer: 1,
    commenter: 2,
    editor: 3,
});

const NO_CAPABILITIES = Object.freeze({ view: false, comment: false, edit: false });

function normalizeEmail(email) {
    if (typeof email !== 'string') {
        return '';
    }
    return email.trim().toLowerCase();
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

function classifyInvitation(invitation, now) {
    if (!invitation || typeof invitation !== 'object') {
        return 'invalid';
    }

    if (invitation.status === 'revoked' || isTimestampReached(invitation.revokedAt, now)) {
        return 'revoked';
    }

    if (
        invitation.status === 'expired' ||
        (invitation.expiresAt != null && isTimestampReached(invitation.expiresAt, now))
    ) {
        return 'expired';
    }

    if (invitation.status !== 'active') {
        return 'inactive';
    }

    if (!capabilitiesForGuestRole(invitation.role)) {
        return 'invalid_role';
    }

    return 'active';
}

function denyGuestAccess(pageId, reason) {
    return {
        allowed: false,
        pageId,
        role: null,
        capabilities: { ...NO_CAPABILITIES },
        reason,
    };
}

/**
 * Resolve page capabilities for an outside collaborator role.
 */
export function capabilitiesForGuestRole(role) {
    if (typeof role !== 'string' || !Object.hasOwn(GUEST_ROLE_CAPABILITIES, role)) {
        return null;
    }

    return { ...GUEST_ROLE_CAPABILITIES[role] };
}

/**
 * Evaluate whether an invited outside collaborator can access a specific page.
 * Access is strictly page-scoped and never inherited across parent, sibling, or child pages.
 */
export function evaluateGuestPageAccess(input) {
    if (!input || typeof input !== 'object') {
        return denyGuestAccess(null, 'not_invited');
    }

    const { invitations, pages, guestEmail, requestedPageId, now = null } = input;
    const pageId = requestedPageId ?? null;
    const normalizedGuest = normalizeEmail(guestEmail);

    if (pageId === null || normalizedGuest === '') {
        return denyGuestAccess(pageId, 'not_invited');
    }

    let targetPage = null;
    if (Array.isArray(pages) && pages.length > 0) {
        targetPage = pages.find((page) => page && page.id === pageId);
        if (!targetPage) {
            return denyGuestAccess(pageId, 'page_not_found');
        }
    }

    const list = Array.isArray(invitations) ? invitations : [];
    const matching = list.filter(
        (invitation) =>
            invitation &&
            invitation.pageId === pageId &&
            normalizeEmail(invitation.email) === normalizedGuest,
    );

    if (matching.length === 0) {
        return denyGuestAccess(pageId, 'not_invited');
    }

    let bestActive = null;
    let sawRevoked = false;
    let sawExpired = false;
    let sawInvalidRole = false;

    for (const invitation of matching) {
        const state = classifyInvitation(invitation, now);
        if (state === 'active') {
            if (
                !bestActive ||
                GUEST_ROLE_PRIORITY[invitation.role] > GUEST_ROLE_PRIORITY[bestActive.role]
            ) {
                bestActive = invitation;
            }
        } else if (state === 'revoked') {
            sawRevoked = true;
        } else if (state === 'expired') {
            sawExpired = true;
        } else if (state === 'invalid_role') {
            sawInvalidRole = true;
        }
    }

    if (bestActive) {
        const capabilities = capabilitiesForGuestRole(bestActive.role);
        const discussionClosed =
            input.commentsOpen === false ||
            input.discussionEnabled === false ||
            targetPage?.commentsOpen === false ||
            targetPage?.discussionEnabled === false ||
            targetPage?.commentStatus === 'closed';

        if (discussionClosed) {
            capabilities.comment = false;
        }

        const effectiveRole =
            discussionClosed && bestActive.role === 'commenter' ? 'viewer' : bestActive.role;

        return {
            allowed: true,
            pageId,
            role: effectiveRole,
            capabilities,
            reason: null,
        };
    }

    if (sawRevoked) {
        return denyGuestAccess(pageId, 'revoked');
    }

    if (sawExpired) {
        return denyGuestAccess(pageId, 'expired');
    }

    if (sawInvalidRole) {
        return denyGuestAccess(pageId, 'invalid_role');
    }

    return denyGuestAccess(pageId, 'not_invited');
}

/**
 * List and optionally search only the pages explicitly granted to an outside collaborator.
 */
export function listGuestVisiblePages(input) {
    if (!input || typeof input !== 'object') {
        return [];
    }

    const { invitations, pages, guestEmail, query = '', now = null } = input;
    const normalizedGuest = normalizeEmail(guestEmail);

    if (normalizedGuest === '' || !Array.isArray(pages) || !Array.isArray(invitations)) {
        return [];
    }

    const allowedPageIds = new Set();
    for (const invitation of invitations) {
        if (!invitation || normalizeEmail(invitation.email) !== normalizedGuest) {
            continue;
        }
        if (classifyInvitation(invitation, now) === 'active') {
            allowedPageIds.add(invitation.pageId);
        }
    }

    if (allowedPageIds.size === 0) {
        return [];
    }

    const normalizedQuery = typeof query === 'string' ? query.trim().toLowerCase() : '';
    const seenPageIds = new Set();
    const visible = [];

    for (const page of pages) {
        if (!page || !allowedPageIds.has(page.id) || seenPageIds.has(page.id)) {
            continue;
        }

        const title = typeof page.title === 'string' ? page.title : '';
        if (normalizedQuery !== '' && !title.toLowerCase().includes(normalizedQuery)) {
            continue;
        }

        seenPageIds.add(page.id);
        visible.push({ id: page.id, title });
    }

    return visible;
}
