/**
 * Partition visible workspace pages into Personal (owner-only) and Shared sections.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {Array<{id: string, title: string, ownerId: string, sharedWith?: string[], deleted?: boolean}>} [input.pages]
 */
export function partitionSidebarSections({ viewerId, pages = [] } = /** @type {any} */ ({})) {
    const personal = [];
    const shared = [];

    for (const page of pages) {
        if (!page || page.deleted) {
            continue;
        }

        const effectiveRecipients = Array.isArray(page.sharedWith)
            ? page.sharedWith.filter((userId) => userId !== page.ownerId)
            : [];

        const isOwner = page.ownerId === viewerId;
        const isSharedRecipient = effectiveRecipients.includes(viewerId);

        if (!isOwner && !isSharedRecipient) {
            continue;
        }

        const entry = { id: page.id, title: page.title };

        if (isOwner && effectiveRecipients.length === 0) {
            personal.push(entry);
        } else {
            shared.push(entry);
        }
    }

    return { personal, shared };
}
