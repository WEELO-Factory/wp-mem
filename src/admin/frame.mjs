const VALID_DESTINATIONS = new Set([
    'home',
    'inbox',
    'wiki',
    'guests',
    'search',
    'read',
    'edit',
    'new',
    'new-post',
    'databases',
    'database',
    'admin',
    'roles',
]);

export function nextWorkspaceRoute(previous, next) {
    const refreshDirectory = previous.generation > 0 && next.view === 'databases';
    return {
        ...next,
        generation: (previous.generation || 0) + 1,
        directoryRevision: (previous.directoryRevision || 0) + (refreshDirectory ? 1 : 0),
    };
}

export function accountIdentity(displayName, login) {
    if (!login) return displayName || 'Account';
    return displayName ? `${displayName} - @${login}` : `@${login}`;
}

// Dashicon slugs from the WordPress Posts and Pages menus. The two
// workspace types have no admin menu of their own.
export function itemIconName(postType) {
    switch (postType) {
        case 'post': return 'admin-post';
        case 'wp_mem_db': return 'database';
        case 'wp_mem_record': return 'editor-table';
        default: return 'admin-page';
    }
}

// Database creation is reported by the directory, independently of page and post access.
/**
 * @param {{ canCreate?: boolean, canCreatePost?: boolean }} access
 * @param {boolean} [canCreateDatabase]
 * @returns {string[]}
 */
export function creationActions({ canCreate, canCreatePost }, canCreateDatabase) {
    return [
        canCreate && 'new',
        canCreatePost && 'new-post',
        canCreateDatabase && 'new-database',
    ].filter(Boolean);
}

// Only suggest browsing a destination the current account can open.
export function databaseAction(directory) {
    if (!Array.isArray(directory?.databases)) return null;
    if (directory.databases.length) return 'browse';
    return directory.canCreate ? 'create' : 'access';
}

// Missing data may still be loading or have failed to load.
export function isWorkspaceEmpty(tree, directory) {
    return tree?.pages?.length === 0 && directory?.databases?.length === 0;
}

/**
 * Computes normalized frame navigation state from route, capabilities and unread count.
 * Pure and Node-safe.
 *
 * @param {{ active?: string, canCreate?: boolean, canCreatePost?: boolean, canAdmin?: boolean, unread?: number }} [input]
 */
export function frameState(input = {}) {
    const data = input && typeof input === 'object' ? input : {};
    const showNew = Boolean(data.canCreate);

    const rawActive = typeof data.active === 'string' ? data.active.trim().toLowerCase() : '';
    let active = VALID_DESTINATIONS.has(rawActive) ? rawActive : 'home';
    if (
        (active === 'new' && !showNew) ||
        (active === 'new-post' && !data.canCreatePost) ||
        (active === 'admin' && !data.canAdmin)
    ) {
        active = 'home';
    }

    const numericUnread = Number(data.unread);
    const unread = Number.isFinite(numericUnread) && numericUnread > 0
        ? Math.floor(numericUnread)
        : 0;

    return {
        active,
        showNew,
        unread,
        showAdmin: true,
    };
}
