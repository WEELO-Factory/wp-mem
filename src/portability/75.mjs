const WRITABLE_ROLES = new Set(['admin', 'editor', 'author']);
const MS_PER_DAY = 24 * 60 * 60 * 1000;
const DEFAULT_RETENTION_DAYS = 30;

function formatRoleLabel(role) {
    if (typeof role !== 'string' || role.trim().length === 0) {
        return 'Actor';
    }
    const clean = role.trim();
    return clean[0].toUpperCase() + clean.slice(1).toLowerCase();
}

function canModifyPages(actor) {
    return Boolean(
        actor &&
            typeof actor === 'object' &&
            typeof actor.role === 'string' &&
            WRITABLE_ROLES.has(actor.role.toLowerCase()),
    );
}

function getActivePageIds(pages) {
    return pages.filter((page) => page && page.status !== 'trash').map((page) => page.id);
}

function parseTimestampMs(value) {
    if (typeof value !== 'string' || value.trim().length === 0) {
        return NaN;
    }
    return Date.parse(value);
}

/**
 * Move a page into the trash while keeping its parent, blocks, links, attachments,
 * and visibility intact for recovery.
 */
export function trashPage(input) {
    const pages = Array.isArray(input?.pages) ? structuredClone(input.pages) : [];
    const fail = (error) => ({
        pages,
        activePageIds: getActivePageIds(pages),
        error,
    });

    const actor = input?.actor ?? null;
    if (!canModifyPages(actor)) {
        return fail(`${formatRoleLabel(actor?.role)} is not allowed to trash pages`);
    }

    const pageIndex = pages.findIndex((page) => page && page.id === input?.pageId);
    if (pageIndex === -1) {
        return fail(`Page ${input?.pageId} not found`);
    }

    const page = pages[pageIndex];
    if (page.status === 'trash') {
        return fail('Page is already in the trash');
    }

    const now = input?.now;
    if (!Number.isFinite(parseTimestampMs(now))) {
        return fail('Invalid timestamp for trash operation');
    }

    pages[pageIndex] = {
        ...page,
        status: 'trash',
        previousStatus: page.status,
        trashedAt: now,
        trashedBy: actor.id ?? null,
    };

    return {
        pages,
        activePageIds: getActivePageIds(pages),
        error: null,
    };
}

/**
 * Restore a trashed page before the retention window expires, recovering its previous status,
 * parent relationship, blocks, links, attachments, and visibility.
 */
export function restoreTrashedPage(input) {
    const pages = Array.isArray(input?.pages) ? structuredClone(input.pages) : [];
    const fail = (error) => ({
        pages,
        activePageIds: getActivePageIds(pages),
        error,
    });

    const actor = input?.actor ?? null;
    if (!canModifyPages(actor)) {
        return fail(`${formatRoleLabel(actor?.role)} is not allowed to restore trashed pages`);
    }

    const pageIndex = pages.findIndex((page) => page && page.id === input?.pageId);
    if (pageIndex === -1) {
        return fail(`Page ${input?.pageId} not found`);
    }

    const page = pages[pageIndex];
    if (page.status !== 'trash') {
        return fail('Page is not in the trash');
    }

    const retentionDays =
        input?.retentionDays === undefined || input?.retentionDays === null
            ? DEFAULT_RETENTION_DAYS
            : input.retentionDays;
    if (typeof retentionDays !== 'number' || !Number.isFinite(retentionDays) || retentionDays < 0) {
        return fail('Invalid trash retention limit');
    }

    const trashedAtMs = parseTimestampMs(page.trashedAt);
    const nowMs = parseTimestampMs(input?.now);
    if (!Number.isFinite(trashedAtMs) || !Number.isFinite(nowMs)) {
        return fail('Invalid trash or current timestamp');
    }

    const elapsedMs = nowMs - trashedAtMs;
    if (elapsedMs > retentionDays * MS_PER_DAY) {
        return fail('Trashed page has passed the retention period and cannot be restored');
    }

    pages[pageIndex] = {
        ...page,
        status: page.previousStatus || 'draft',
        previousStatus: null,
        trashedAt: null,
        trashedBy: null,
    };

    return {
        pages,
        activePageIds: getActivePageIds(pages),
        error: null,
    };
}
