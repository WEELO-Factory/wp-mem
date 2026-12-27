/**
 * Pure helpers for verification expiry display, inputs, and status filtering (#499, #38).
 * Safe to import in Node unit tests without a DOM.
 */

/**
 * Build an accessible label for a page's optional expiry deadline input.
 *
 * @param {string|null|undefined} title
 * @param {string|null|undefined} timezone
 * @returns {string}
 */
export function wikiExpiryLabel(title, timezone) {
    const cleanTitle = String(title || '').trim() || '(Untitled)';
    const cleanTz = String(timezone || '').trim() || 'UTC';
    return `Verification expiry for ${cleanTitle} (${cleanTz})`;
}

/**
 * Format a concise human-readable verification expiry line in the site's time zone.
 *
 * @param {{
 *   reviewStatus?: string|null,
 *   reviewStatusReason?: string|null,
 *   reviewExpired?: boolean,
 *   reviewExpiresAt?: string|null,
 *   reviewExpiresAtLocal?: string|null,
 * }|null|undefined} item
 * @returns {string}
 */
export function wikiExpirySummary(item) {
    if (!item || typeof item !== 'object') {
        return '';
    }
    if (item.reviewStatusReason === 'content_changed') return 'Page changed since verification.';
    const local = String(item.reviewExpiresAtLocal || item.reviewExpiresAt || '').trim();
    if (item.reviewExpired && local) {
        return `Verification expired ${local}`;
    }
    if (item.reviewStatus === 'verified') {
        return local ? `Expires ${local}` : 'No expiry';
    }
    return '';
}

/**
 * Compute the initial value for a datetime-local expiry input.
 *
 * Clears an already-expired past timestamp so renewing indefinitely or picking a
 * fresh deadline does not submit a stale past date by accident.
 *
 * @param {{ reviewExpired?: boolean, reviewExpiresAtInput?: string|null }|null|undefined} item
 * @returns {string}
 */
export function wikiInitialExpiryInput(item) {
    if (!item || item.reviewExpired) {
        return '';
    }
    return typeof item.reviewExpiresAtInput === 'string' ? item.reviewExpiresAtInput : '';
}

/**
 * Keep the exact UTC instant when a reviewer leaves a minute-resolution input
 * unchanged. An expired review starts with a blank deadline for renewal.
 *
 * @param {{reviewNote?: string|null, reviewExpired?: boolean, reviewExpiresAt?: string|null, reviewExpiresAtInput?: string|null}} item
 * @param {string} status
 * @param {{note?: string, expiresAt?: string}} draft
 */
export function wikiReviewPayload(item, status, draft = {}) {
    const note = draft.note ?? item.reviewNote ?? '';
    if (status !== 'verified') return { status, note };
    const initial = wikiInitialExpiryInput(item);
    const expiry = draft.expiresAt ?? initial;
    return {
        status,
        note,
        expires_at: expiry && expiry === initial && item.reviewExpiresAt ? item.reviewExpiresAt : expiry,
    };
}

/**
 * Filter a wiki index section list by effective review status.
 *
 * @template {{ reviewStatus?: string|null }} T
 * @param {T[]|null|undefined} items
 * @param {string} statusFilter 'all' | 'verified' | 'needs_review' | 'unreviewed'
 * @returns {T[]}
 */
export function filterWikiItemsByStatus(items, statusFilter = 'all') {
    const list = Array.isArray(items) ? items : [];
    if (!statusFilter || statusFilter === 'all') {
        return list;
    }
    if (statusFilter === 'unreviewed') {
        return list.filter((entry) => !entry?.reviewStatus);
    }
    return list.filter((entry) => entry?.reviewStatus === statusFilter);
}
