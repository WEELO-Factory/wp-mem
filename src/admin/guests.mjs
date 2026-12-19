/**
 * Pure presentation and grouping helpers for the workspace guest access
 * inventory (#358). Safe to import under Node with zero DOM/window access.
 */

export function stateLabel(state, stateReason) {
    if (state === 'active') return 'Active';
    if (state === 'pending') return 'Pending';
    if (stateReason === 'expired') return 'Ended (expired)';
    if (stateReason === 'revoked') return 'Ended (revoked)';
    return 'Ended';
}

export function levelLabel(level) {
    if (level === 'edit') return 'Can edit';
    if (level === 'comment') return 'Can comment';
    if (level === 'view') return 'Can view';
    return '';
}

export function sourceLabel(source) {
    if (source === 'invite') return 'Invited';
    if (source === 'link') return 'Share link';
    return 'Direct';
}

export function revokeActionLabel(recordKind) {
    return recordKind === 'invite' ? 'Cancel invite' : 'Revoke';
}

export function guestSummaryLine(guest) {
    if (!guest || typeof guest !== 'object') return '';
    const parts = [];
    parts.push(stateLabel(guest.status, ''));
    const active = Number(guest.activeCount || 0);
    const pending = Number(guest.pendingCount || 0);
    const ended = Number(guest.endedCount || 0);
    if (active > 0) parts.push(active === 1 ? '1 active' : `${active} active`);
    if (pending > 0) parts.push(pending === 1 ? '1 pending' : `${pending} pending`);
    if (ended > 0) parts.push(ended === 1 ? '1 ended' : `${ended} ended`);
    const highest = levelLabel(guest.highestLevel);
    if (highest) parts.push(highest);
    return parts.join(' · ');
}

export function groupInventoryItems(data) {
    const items = Array.isArray(data?.items) ? data.items : [];
    const guests = Array.isArray(data?.guests) ? data.guests : [];
    const byKey = new Map(guests.map((g) => [g.guestKey, g]));
    const groups = new Map();

    for (const item of items) {
        if (!item || typeof item !== 'object') continue;
        const key = String(item.guestKey || '');
        if (!groups.has(key)) {
            const summary = byKey.get(key) || {
                guestKey: key,
                userId: Number(item.userId || 0),
                name: item.guestName || item.guestEmail || 'Guest',
                email: item.guestEmail || '',
                status: item.state || 'ended',
                activeCount: item.state === 'active' ? 1 : 0,
                pendingCount: item.state === 'pending' ? 1 : 0,
                endedCount: item.state === 'ended' ? 1 : 0,
                revocableCount: item.revocable ? 1 : 0,
                pageCount: item.state === 'ended' ? 0 : 1,
                highestLevel: item.state === 'ended' ? '' : item.level || '',
                sources: item.source ? [item.source] : [],
            };
            groups.set(key, { guest: summary, items: [] });
        }
        groups.get(key).items.push(item);
    }

    return [...groups.values()];
}
