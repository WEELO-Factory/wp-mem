const VALID_STATUSES = new Set(['draft', 'pending', 'published', 'private', 'trash']);
const ELEVATED_ROLES = new Set(['admin', 'administrator', 'editor']);
const CONTRIBUTING_ROLES = new Set(['admin', 'administrator', 'editor', 'author', 'contributor']);

export function canViewPage(page, viewer) {
    if (!page || page.status === 'trash') {
        return false;
    }

    const role = viewer?.role ?? 'reader';
    const viewerId = viewer?.id ?? null;
    const isElevated = ELEVATED_ROLES.has(role);
    const isAuthor = viewerId != null && page.authorId != null && viewerId === page.authorId;
    const allowedUserIds = Array.isArray(page.allowedUserIds) ? page.allowedUserIds : [];
    const hasExplicitAllowList = allowedUserIds.length > 0;
    const isAllowedUser = viewerId != null && allowedUserIds.includes(viewerId);
    const grants = Array.isArray(page.grants) ? page.grants : [];
    const hasActiveGrant =
        viewerId != null &&
        grants.some(
            (grant) =>
                grant &&
                grant.userId === viewerId &&
                !grant.revoked &&
                !grant.expired &&
                ['read', 'view', 'comment', 'edit'].includes(grant.level ?? 'read'),
        );

    if (page.passwordProtected && !isElevated && !isAuthor && !page.passwordUnlocked) {
        return false;
    }

    const isInternal = page.visibility === 'internal' && page.status === 'private';
    if (isInternal) {
        if (viewerId == null) {
            return false;
        }
        const isScopedGuest = viewer?.accountScope === 'guest' || role === 'guest';
        if (isScopedGuest && !hasActiveGrant && !isAuthor) {
            return false;
        }
        return true;
    }

    const isPrivate = page.visibility === 'private' || page.status === 'private';
    if (isPrivate) {
        if (viewerId == null) {
            return false;
        }
        if (hasActiveGrant) {
            return true;
        }
        if (hasExplicitAllowList) {
            if (!isAllowedUser && !isAuthor) {
                return false;
            }
        } else if (!isAuthor && !isElevated) {
            return false;
        }
    }

    if (page.status !== 'published' && page.status !== 'private') {
        if (!isElevated && !isAuthor && !hasActiveGrant) {
            return false;
        }
    }

    return true;
}

export function canTransitionPage(page, nextStatus, actor) {
    if (!actor || !CONTRIBUTING_ROLES.has(actor.role)) {
        return false;
    }

    const role = actor.role;
    if (ELEVATED_ROLES.has(role)) {
        return true;
    }

    const isAuthor = actor.id != null && page.authorId != null && actor.id === page.authorId;
    if (!isAuthor) {
        return false;
    }

    if (role === 'contributor' && (nextStatus === 'published' || nextStatus === 'private')) {
        return false;
    }

    return true;
}

export function transitionPageStatus({ pages, pageId, nextStatus, actor, now } = /** @type {any} */ ({})) {
    if (!VALID_STATUSES.has(nextStatus)) {
        return { ok: false, error: 'invalid_status' };
    }

    const pageList = Array.isArray(pages) ? pages : [];
    const targetIndex = pageList.findIndex((page) => page.id === pageId);
    if (targetIndex === -1) {
        return { ok: false, error: 'not_found' };
    }

    const targetPage = pageList[targetIndex];
    if (!canTransitionPage(targetPage, nextStatus, actor)) {
        return { ok: false, error: 'forbidden' };
    }

    const timestamp = now ?? new Date().toISOString();
    const updatedPages = pageList.map((page, index) => {
        if (index !== targetIndex) {
            return structuredClone(page);
        }

        const nextPage = structuredClone(page);
        nextPage.status = nextStatus;
        nextPage.updatedAt = timestamp;

        if (nextStatus === 'published') {
            nextPage.publishedAt = nextPage.publishedAt ?? timestamp;
            nextPage.trashedAt = null;
        } else if (nextStatus === 'trash') {
            nextPage.trashedAt = timestamp;
        } else {
            nextPage.trashedAt = null;
        }

        return nextPage;
    });

    return { ok: true, pages: updatedPages };
}

export function listVisiblePages({ pages, query = '', viewer } = /** @type {any} */ ({})) {
    const pageList = Array.isArray(pages) ? pages : [];
    const normalizedQuery = typeof query === 'string' ? query.trim().toLowerCase() : '';

    return pageList
        .filter((page) => {
            if (!canViewPage(page, viewer)) {
                return false;
            }
            if (!normalizedQuery) {
                return true;
            }
            const title = typeof page.title === 'string' ? page.title.toLowerCase() : '';
            const slug = typeof page.slug === 'string' ? page.slug.toLowerCase() : '';
            return title.includes(normalizedQuery) || slug.includes(normalizedQuery);
        })
        .map((page) => ({
            id: page.id,
            title: page.title,
            slug: page.slug,
            parentId: page.parentId ?? null,
            status: page.status,
        }));
}
