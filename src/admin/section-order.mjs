export const HOME_SECTION_DEFAULTS = ['assignments', 'recents', 'favorites', 'pages', 'posts', 'databases'];

export const SIDEBAR_SECTION_DEFAULTS = ['wikis', 'create', 'favorites', 'recents', 'personal', 'shared', 'databases'];

export const LONG_PRESS_DELAY_MS = 380;
export const LONG_PRESS_MOVE_TOLERANCE_PX = 10;
export const DRAG_START_DISTANCE_PX = 4;

export function normalizeSectionOrder(stored, defaults) {
    const allowed = new Set(defaults);
    const seen = new Set();
    const result = [];
    if (Array.isArray(stored)) {
        for (const item of stored) {
            if (typeof item !== 'string' || !allowed.has(item) || seen.has(item)) continue;
            seen.add(item);
            result.push(item);
        }
    }
    for (const item of defaults) {
        if (!seen.has(item)) result.push(item);
    }
    return result;
}

export function orderSections(items, order, getId = (item) => item.id) {
    if (!Array.isArray(items) || items.length < 2) return Array.isArray(items) ? [...items] : [];
    const rank = new Map();
    if (Array.isArray(order)) {
        order.forEach((id, index) => {
            if (!rank.has(id)) rank.set(id, index);
        });
    }
    return [...items].sort((a, b) => {
        const ra = rank.has(getId(a)) ? rank.get(getId(a)) : Number.MAX_SAFE_INTEGER;
        const rb = rank.has(getId(b)) ? rank.get(getId(b)) : Number.MAX_SAFE_INTEGER;
        return ra - rb;
    });
}

export function reorderSection(order, sourceId, targetId, position = 'before') {
    if (!Array.isArray(order) || !sourceId || !targetId || sourceId === targetId) return order;
    const fromIndex = order.indexOf(sourceId);
    const targetIndex = order.indexOf(targetId);
    if (fromIndex < 0 || targetIndex < 0) return order;

    const without = order.filter((id) => id !== sourceId);
    const nextTargetIndex = without.indexOf(targetId);
    const insertAt = position === 'after' ? nextTargetIndex + 1 : nextTargetIndex;
    const next = [...without.slice(0, insertAt), sourceId, ...without.slice(insertAt)];

    if (next.length === order.length && next.every((id, index) => id === order[index])) {
        return order;
    }
    return next;
}

export function stepSection(order, visibleIds, sectionId, direction) {
    if (!Array.isArray(order) || !Array.isArray(visibleIds) || visibleIds.length < 2) return order;
    const visibleIndex = visibleIds.indexOf(sectionId);
    if (visibleIndex < 0) return order;
    const targetVisibleIndex = visibleIndex + (direction < 0 ? -1 : 1);
    if (targetVisibleIndex < 0 || targetVisibleIndex >= visibleIds.length) return order;
    const targetId = visibleIds[targetVisibleIndex];
    return reorderSection(order, sectionId, targetId, direction < 0 ? 'before' : 'after');
}

export function resolveDropPlacement(rects, sourceId, pointerY) {
    if (!Array.isArray(rects) || rects.length < 2 || !sourceId || !Number.isFinite(pointerY)) {
        return null;
    }
    const sourceIndex = rects.findIndex((item) => item.id === sourceId);
    if (sourceIndex < 0) return null;

    const others = rects.filter((item) => item.id !== sourceId);
    if (!others.length) return null;

    let candidate = null;
    for (const item of others) {
        const midpoint = (item.top + item.bottom) / 2;
        if (pointerY < midpoint) {
            candidate = { targetId: item.id, position: 'before' };
            break;
        }
    }
    if (!candidate) {
        candidate = { targetId: others[others.length - 1].id, position: 'after' };
    }

    const currentIds = rects.map((item) => item.id);
    const nextIds = reorderSection(currentIds, sourceId, candidate.targetId, candidate.position);
    if (nextIds === currentIds) return null;
    return candidate;
}

export function areTreeSectionsContiguous(visibleIds) {
    if (!Array.isArray(visibleIds)) return true;
    const personalIndex = visibleIds.indexOf('personal');
    const sharedIndex = visibleIds.indexOf('shared');
    if (personalIndex < 0 || sharedIndex < 0) return true;
    return Math.abs(personalIndex - sharedIndex) === 1;
}

export function shouldIgnoreLongPressTarget(target) {
    if (!target || typeof target.closest !== 'function') return false;
    return Boolean(
        target.closest('input, textarea, select, [contenteditable="true"], a[href], .components-popover, [role="menu"]')
    );
}
