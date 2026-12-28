/**
 * Pure per-user notification preference logic (#351).
 *
 * Safe to import under Node without DOM globals. Mirrors the server-side
 * preference matrix, legacy fallback rules, validation, and channel planner.
 */

export const NOTIFICATION_EVENTS = ['mentions', 'replies'];
export const NOTIFICATION_UPDATE_EVENTS = ['mentions', 'replies', 'pageOwner'];
export const NOTIFICATION_CHANNELS = ['inbox', 'email'];

/**
 * Default explicit page-owner subscription (unmentioned discussion activity on authored pages).
 *
 * @returns {{ inbox: boolean, email: boolean }}
 */
export function defaultPageOwnerPreferences() {
    return {
        inbox: true,
        email: true,
    };
}

/**
 * Resolve stored page-owner preferences while honoring prior legacy opt-outs and
 * inheriting each saved 0.0.9 reply channel when an explicit pageOwner channel is absent (#419).
 *
 * @param {Record<string, any> | null | undefined} raw
 * @param {{ emailOptIn?: unknown, replyEmails?: unknown }} [legacy]
 * @returns {{ inbox: boolean, email: boolean }}
 */
export function normalizePageOwnerPreferences(raw, legacy = {}) {
    const prefs = defaultPageOwnerPreferences();
    const legacyEmail = parseLegacyBoolean(legacy?.emailOptIn);
    if (legacyEmail === false) {
        prefs.email = false;
    }
    const legacyReply = parseLegacyBoolean(legacy?.replyEmails);
    if (legacyReply === false) {
        prefs.email = false;
    }
    if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
        for (const key of ['emailOptIn', 'email_opt_in', 'replyEmails', 'reply_emails']) {
            if (typeof raw[key] === 'boolean' && raw[key] === false) {
                prefs.email = false;
            }
        }
        if (raw.replies && typeof raw.replies === 'object' && !Array.isArray(raw.replies)) {
            if (typeof raw.replies.inbox === 'boolean') prefs.inbox = raw.replies.inbox;
            if (typeof raw.replies.email === 'boolean') prefs.email = raw.replies.email;
        }
        const source =
            raw.pageOwner && typeof raw.pageOwner === 'object' && !Array.isArray(raw.pageOwner)
                ? raw.pageOwner
                : raw;
        if (typeof source.inbox === 'boolean') prefs.inbox = source.inbox;
        if (typeof source.email === 'boolean') prefs.email = source.email;
    }
    return prefs;
}

/**
 * Default event-by-channel matrix preserving existing account defaults and
 * site-level reply-email settings.
 *
 * @param {{ replyEmailsEnabled?: boolean }} [site]
 * @returns {{ mentions: { inbox: boolean, email: boolean }, replies: { inbox: boolean, email: boolean } }}
 */
export function defaultNotificationPreferences(site = {}) {
    return {
        mentions: {
            inbox: true,
            email: true,
        },
        replies: {
            inbox: true,
            email: site?.replyEmailsEnabled !== false,
        },
    };
}

function parseLegacyBoolean(value) {
    if (value === undefined || value === null) return null;
    if (value === true || value === 1 || value === '1') return true;
    if (value === false || value === 0 || value === '0' || value === '') return false;
    if (typeof value === 'string') {
        const lower = value.trim().toLowerCase();
        if (lower === 'true' || lower === 'yes' || lower === 'on') return true;
        if (lower === 'false' || lower === 'no' || lower === 'off') return false;
    }
    return null;
}

/**
 * Resolve stored preferences over defaults while preserving legacy opt-outs.
 *
 * @param {object|null|undefined} raw
 * @param {{ replyEmailsEnabled?: boolean }} [site]
 * @param {{ replyEmails?: unknown, emailOptIn?: unknown }} [legacy]
 */
export function normalizeNotificationPreferences(raw, site = {}, legacy = {}) {
    const prefs = defaultNotificationPreferences(site);

    const legacyEmail = parseLegacyBoolean(legacy?.emailOptIn);
    if (legacyEmail === false) {
        prefs.mentions.email = false;
        prefs.replies.email = false;
    }

    const legacyReply = parseLegacyBoolean(legacy?.replyEmails);
    if (legacyReply !== null) {
        prefs.replies.email = legacyReply;
    }

    if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
        for (const key of ['emailOptIn', 'email_opt_in']) {
            if (typeof raw[key] === 'boolean' && raw[key] === false) {
                prefs.mentions.email = false;
                prefs.replies.email = false;
            }
        }
        for (const key of ['replyEmails', 'reply_emails']) {
            if (typeof raw[key] === 'boolean') {
                prefs.replies.email = raw[key];
            }
        }
        for (const event of NOTIFICATION_EVENTS) {
            const group = raw[event];
            if (!group || typeof group !== 'object' || Array.isArray(group)) continue;
            for (const channel of NOTIFICATION_CHANNELS) {
                if (typeof group[channel] === 'boolean') {
                    prefs[event][channel] = group[channel];
                }
            }
        }
    }

    return prefs;
}

/**
 * Strictly validate a partial or full preference update payload.
 *
 * @param {unknown} input
 * @returns {{ valid: true, patch: Record<string, Record<string, boolean>> } | { valid: false, error: string }}
 */
export function validateNotificationUpdate(input) {
    if (!input || typeof input !== 'object' || Array.isArray(input)) {
        return {
            valid: false,
            error: 'Provide mentions or replies notification preferences with boolean inbox or email values.',
        };
    }

    const keys = Object.keys(input);
    if (keys.length === 0) {
        return {
            valid: false,
            error: 'Provide mentions or replies notification preferences with boolean inbox or email values.',
        };
    }

    const patch = {};
    for (const event of keys) {
        if (!NOTIFICATION_UPDATE_EVENTS.includes(event)) {
            return { valid: false, error: `Unknown notification preference key: ${event}.` };
        }
        const channels = input[event];
        if (!channels || typeof channels !== 'object' || Array.isArray(channels)) {
            return { valid: false, error: `Notification channels for ${event} must be a non-empty object.` };
        }
        const channelKeys = Object.keys(channels);
        if (channelKeys.length === 0) {
            return { valid: false, error: `Notification channels for ${event} must be a non-empty object.` };
        }
        patch[event] = {};
        for (const channel of channelKeys) {
            if (!NOTIFICATION_CHANNELS.includes(channel)) {
                return { valid: false, error: `Unknown notification channel: ${channel}.` };
            }
            if (typeof channels[channel] !== 'boolean') {
                return { valid: false, error: `Preference ${event}.${channel} must be a boolean.` };
            }
            patch[event][channel] = channels[channel];
        }
    }

    return { valid: true, patch };
}

/**
 * Merge a validated preference update onto an existing preference matrix.
 *
 * @param {Record<string, any> | null | undefined} current
 * @param {unknown} update
 */
export function applyNotificationUpdate(current, update) {
    const check = validateNotificationUpdate(update);
    if ('error' in check) {
        throw new TypeError(check.error);
    }
    /** @type {{ mentions: { inbox: boolean, email: boolean }, replies: { inbox: boolean, email: boolean }, pageOwner?: { inbox: boolean, email: boolean } }} */
    const base = normalizeNotificationPreferences(current);
    // Capture inherited channels before a change to replies can change their fallback.
    const preserveOwner =
        Boolean(check.patch.replies || check.patch.pageOwner) ||
        Boolean(current && typeof current === 'object' && !Array.isArray(current) && current.pageOwner);
    if (preserveOwner) {
        base.pageOwner = normalizePageOwnerPreferences(current);
    }
    for (const [event, channels] of Object.entries(check.patch)) {
        for (const [channel, enabled] of Object.entries(channels)) {
            base[event][channel] = enabled;
        }
    }
    return base;
}

/**
 * Resolve effective per-channel delivery combining user preferences with site settings.
 *
 * @param {Record<string, any> | null | undefined} preferences
 * @param {{ emailEnabled?: boolean, replyEmailsEnabled?: boolean, emailSuppressed?: boolean, commentsNotify?: boolean, notesNotify?: boolean }} [site]
 */
export function effectiveNotificationPreferences(preferences, site = {}) {
    const prefs = normalizeNotificationPreferences(preferences, site);
    const siteEmailActive = site?.emailEnabled !== false && site?.emailSuppressed !== true;
    const discussionScopeActive = site?.commentsNotify !== false || site?.notesNotify !== false;
    const siteReplyActive = site?.replyEmailsEnabled !== false;
    return {
        mentions: {
            inbox: Boolean(prefs.mentions.inbox),
            email: Boolean(prefs.mentions.email) && siteEmailActive && discussionScopeActive,
        },
        replies: {
            inbox: Boolean(prefs.replies.inbox),
            email: Boolean(prefs.replies.email) && siteEmailActive && discussionScopeActive && siteReplyActive,
        },
    };
}

/**
 * Check whether site workspace and WordPress Discussion switches allow email for a scope.
 *
 * @param {'comment'|'note'|'invite'|''} scope
 * @param {{ emailEnabled?: boolean, emailSuppressed?: boolean, commentsNotify?: boolean, notesNotify?: boolean }} [site]
 * @returns {boolean}
 */
export function isScopeEmailActive(scope = '', site = {}) {
    if (site?.emailEnabled === false || site?.emailSuppressed === true) return false;
    if (scope === 'comment') return site?.commentsNotify !== false;
    if (scope === 'note') return site?.notesNotify !== false;
    return true;
}

/**
 * Toggle a single event/channel entry in a UI draft immutably.
 *
 * @param {Record<string, any>} preferences
 * @param {'mentions'|'replies'} event
 * @param {'inbox'|'email'} channel
 * @param {boolean} enabled
 */
export function setNotificationChannel(preferences, event, channel, enabled) {
    const next = normalizeNotificationPreferences(preferences);
    if (NOTIFICATION_EVENTS.includes(event) && NOTIFICATION_CHANNELS.includes(channel)) {
        next[event] = { ...next[event], [channel]: Boolean(enabled) };
    }
    return next;
}

/**
 * Plan per-channel discussion deliveries honoring user preferences, site settings,
 * mention/reply overlap (without dropping an enabled channel or duplicating alerts),
 * self-exclusion, deduplication, access checks, and private preview redaction.
 *
 * @param {{ page?: Record<string, any>, scope?: 'comment'|'note'|'invite'|'', actorId?: number | string, actorName?: string, eventId?: string, content?: string, mentionedIds?: Array<number | string>, participantIds?: Array<number | string>, isReply?: boolean, pageAuthorId?: number | string | null, users?: Array<Record<string, any>>, deliveredKeys?: Iterable<string>, site?: Record<string, any> } | null | undefined} input
 * @returns {{ inbox: Array<Record<string, any>>, email: Array<Record<string, any>> }}
 */
export function planDiscussionDelivery(input) {
    if (!input || typeof input !== 'object') {
        return { inbox: [], email: [] };
    }

    const {
        page,
        scope = 'comment',
        actorId,
        actorName = 'A collaborator',
        eventId = 'evt',
        content = '',
        mentionedIds = [],
        participantIds = [],
        isReply = Array.isArray(participantIds) && participantIds.length > 0,
        pageAuthorId = null,
        users = [],
        deliveredKeys = [],
        site = {},
    } = input;

    if (!page || typeof page !== 'object') {
        return { inbox: [], email: [] };
    }

    const usersById = new Map();
    for (const user of Array.isArray(users) ? users : []) {
        if (user && user.id != null) {
            usersById.set(user.id, user);
        }
    }

    const mentionSet = new Set();
    for (const uid of Array.isArray(mentionedIds) ? mentionedIds : []) {
        if (uid != null && uid !== actorId) mentionSet.add(uid);
    }

    const replySet = new Set();
    if (isReply) {
        for (const uid of Array.isArray(participantIds) ? participantIds : []) {
            if (uid != null && uid !== actorId) replySet.add(uid);
        }
    }

    const authorSet = new Set();
    const resolvedAuthorId = pageAuthorId ?? null;
    if (resolvedAuthorId != null && resolvedAuthorId !== actorId) {
        authorSet.add(resolvedAuthorId);
    }

    const deliveredSet = new Set(Array.isArray(deliveredKeys) ? deliveredKeys : []);
    const allowedRead = new Set(Array.isArray(page.allowedUserIds) ? page.allowedUserIds : []);
    const allowedEdit = new Set(Array.isArray(page.editorUserIds) ? page.editorUserIds : []);
    const isRestricted = page.status !== 'publish' || Boolean(page.password) || scope === 'note';
    const scopeEmailActive = isScopeEmailActive(scope, site);

    const recipientIds = [...new Set([...mentionSet, ...replySet, ...authorSet])];
    const inbox = [];
    const email = [];

    for (const uid of recipientIds) {
        const hasAccess = scope === 'note' ? allowedEdit.has(uid) : allowedRead.has(uid);
        if (!hasAccess) continue;

        const user = usersById.get(uid) || { id: uid };
        const effective = effectiveNotificationPreferences(
            normalizeNotificationPreferences(user.preferences, site, user.legacy),
            site
        );
        const pageOwnerBase = normalizePageOwnerPreferences(user.preferences, user.legacy);
        const pageOwnerPrefs =
            user.pageOwner && typeof user.pageOwner === 'object' && !Array.isArray(user.pageOwner)
                ? {
                      inbox: typeof user.pageOwner.inbox === 'boolean' ? user.pageOwner.inbox : pageOwnerBase.inbox,
                      email: typeof user.pageOwner.email === 'boolean' ? user.pageOwner.email : pageOwnerBase.email,
                  }
                : pageOwnerBase;

        const isMention = mentionSet.has(uid);
        const isReplyParticipant = replySet.has(uid);
        const isPageAuthor = authorSet.has(uid);

        let inboxKind = null;
        let emailKind = null;

        if (isMention || isReplyParticipant) {
            inboxKind =
                isMention && effective.mentions.inbox
                    ? 'mention'
                    : isReplyParticipant && effective.replies.inbox
                      ? 'reply'
                      : null;

            emailKind =
                isMention && effective.mentions.email && scopeEmailActive
                    ? 'mention'
                    : isReplyParticipant && effective.replies.email && scopeEmailActive
                      ? 'reply'
                      : null;
        } else if (isPageAuthor) {
            inboxKind = pageOwnerPrefs.inbox ? 'page_author' : null;
            emailKind = pageOwnerPrefs.email && scopeEmailActive ? 'page_author' : null;
        }

        const eventKey = `${scope}:${page.id}:${eventId}:${uid}`;
        if (inboxKind && !deliveredSet.has(eventKey)) {
            deliveredSet.add(eventKey);
            let message;
            if (isRestricted) {
                if (inboxKind === 'mention') message = `${actorName} mentioned you in a private discussion.`;
                else if (inboxKind === 'page_author')
                    message =
                        scope === 'note'
                            ? `${actorName} added a note in a private discussion.`
                            : `${actorName} commented in a private discussion.`;
                else message = `${actorName} replied in a private discussion.`;
            } else if (inboxKind === 'mention') {
                message = `${actorName} mentioned you: ${content}`;
            } else if (inboxKind === 'page_author') {
                message = `${actorName} commented: ${content}`;
            } else {
                message = `${actorName} replied: ${content}`;
            }
            inbox.push({
                recipientId: uid,
                pageId: page.id,
                kind: inboxKind,
                eventKey,
                message,
                redacted: isRestricted,
            });
        }

        if (emailKind && typeof user.email === 'string' && user.email.trim()) {
            email.push({
                recipientId: uid,
                to: user.email.trim(),
                pageId: page.id,
                kind: emailKind,
                preview: isRestricted ? 'Open the workspace to view this update.' : content,
                redacted: isRestricted,
            });
        }
    }

    return { inbox, email };
}
