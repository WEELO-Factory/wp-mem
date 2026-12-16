const ELIGIBLE_EMAIL_ROLES = new Set(['administrator', 'admin', 'editor', 'author', 'contributor', 'commenter']);

function isEligibleRecipient(user, allowedUsers, actorId) {
    if (!user || typeof user !== 'object') {
        return false;
    }
    if (user.id == null || user.id === actorId) {
        return false;
    }
    if (typeof user.email !== 'string' || user.email.trim() === '') {
        return false;
    }
    if (user.emailOptIn === false) {
        return false;
    }
    if (!allowedUsers.has(user.id)) {
        return false;
    }
    if (typeof user.role === 'string' && !ELIGIBLE_EMAIL_ROLES.has(user.role.trim().toLowerCase())) {
        return false;
    }
    return true;
}

/**
 * Build email delivery payloads for discussion events respecting global/event settings,
 * user access, opt-in preferences, and private-page body redaction.
 */
export function buildDiscussionEmails(input) {
    if (!input || typeof input !== 'object') {
        return [];
    }

    const { baseUrl = '', settings, page, users = [], event } = input;

    if (!settings || settings.emailDeliveryEnabled !== true) {
        return [];
    }
    if (!page || !event || !Array.isArray(page.allowedUserIds) || !Array.isArray(users)) {
        return [];
    }

    const allowedUsers = new Set(page.allowedUserIds);
    const usersById = new Map();
    for (const user of users) {
        if (user && user.id != null) {
            usersById.set(user.id, user);
        }
    }

    const actorId = event.actorId;
    const recipientReason = new Map();

    function consider(userId, reason, upgrade) {
        const user = usersById.get(userId);
        if (!isEligibleRecipient(user, allowedUsers, actorId)) {
            return;
        }
        if (upgrade || !recipientReason.has(userId)) {
            recipientReason.set(userId, reason);
        }
    }

    if (event.type === 'new_note' && settings.notifyAuthorOnNewNote === true && page.authorId != null) {
        consider(page.authorId, 'page_author', false);
    }

    if (
        event.type === 'reply' &&
        settings.notifyParticipantsOnReply === true &&
        Array.isArray(event.participantIds)
    ) {
        for (const participantId of event.participantIds) {
            consider(participantId, 'reply', false);
        }
    }

    if (settings.notifyOnMention === true && Array.isArray(event.mentionedUserIds)) {
        for (const mentionedId of event.mentionedUserIds) {
            consider(mentionedId, 'mention', true);
        }
    }

    const normalizedBase = typeof baseUrl === 'string' ? baseUrl.replace(/\/+$/, '') : '';
    const slug = typeof page.slug === 'string' ? page.slug : '';
    const threadUrl = `${normalizedBase}/pages/${slug}#thread-${event.threadId}`;
    const isPublic = page.visibility === 'public';
    const bodyPreview = isPublic && typeof event.body === 'string' ? event.body : null;

    const emails = [];
    for (const [recipientId, reason] of recipientReason.entries()) {
        const user = usersById.get(recipientId);
        emails.push({
            recipientId,
            to: user.email,
            reason,
            threadUrl,
            bodyPreview,
        });
    }

    return emails;
}
