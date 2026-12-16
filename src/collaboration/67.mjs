/**
 * Plan deduplicated, access-checked mention and reply notifications for a thread event.
 * Prefers explicit 'mention' over 'reply', excludes the event actor and users without access,
 * and skips already-delivered (eventId, recipientId) pairs when provided.
 */
export function planThreadNotifications(input) {
    if (!input || typeof input !== 'object') {
        return [];
    }

    const { page, thread, event, deliveredKeys = [] } = input;
    if (!page || !thread || !event || !Array.isArray(page.allowedUserIds)) {
        return [];
    }

    const allowedUsers = new Set(page.allowedUserIds);
    const deliveredSet = new Set(Array.isArray(deliveredKeys) ? deliveredKeys : []);
    const recipientReason = new Map();
    const actorId = event.actorId;
    const eventId = event.id;

    function isEligible(userId) {
        if (userId == null || userId === actorId || !allowedUsers.has(userId)) {
            return false;
        }
        if (eventId != null && deliveredSet.has(`${eventId}:${userId}`)) {
            return false;
        }
        return true;
    }

    if (event.type === 'reply' && Array.isArray(thread.participantIds)) {
        for (const participantId of thread.participantIds) {
            if (isEligible(participantId) && !recipientReason.has(participantId)) {
                recipientReason.set(participantId, 'reply');
            }
        }
    }

    if (Array.isArray(event.mentionedUserIds)) {
        for (const mentionedId of event.mentionedUserIds) {
            if (isEligible(mentionedId)) {
                recipientReason.set(mentionedId, 'mention');
            }
        }
    }

    const slug = typeof page.slug === 'string' ? page.slug : '';
    const href = `/pages/${slug}#thread-${thread.id}`;
    const excerpt = typeof event.excerpt === 'string' ? event.excerpt : '';
    const notifications = [];

    for (const [recipientId, reason] of recipientReason.entries()) {
        notifications.push({
            recipientId,
            pageId: page.id,
            threadId: thread.id,
            reason,
            href,
            excerpt,
        });
    }

    return notifications;
}
