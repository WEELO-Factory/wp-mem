export const COMPACT_BREAKPOINT = 900;
export const SIDEBAR_DRAWER_BREAKPOINT = 600;
export const SIDEBAR_DRAWER_LANDSCAPE_MAX_WIDTH = 900;
export const SIDEBAR_DRAWER_LANDSCAPE_MAX_HEIGHT = 500;
export const SIDEBAR_DRAWER_MEDIA_QUERY = `(max-width: ${SIDEBAR_DRAWER_BREAKPOINT}px), (max-width: ${SIDEBAR_DRAWER_LANDSCAPE_MAX_WIDTH}px) and (max-height: ${SIDEBAR_DRAWER_LANDSCAPE_MAX_HEIGHT}px)`;

const STORAGE_PREFIX = 'wp-mem:sidebar-collapsed:';

export function isCompactWidth(width, breakpoint = COMPACT_BREAKPOINT) {
    const numericWidth = Number(width);
    const numericBreakpoint = Number(breakpoint);
    if (!Number.isFinite(numericWidth) || numericWidth <= 0) {
        return false;
    }
    const threshold = Number.isFinite(numericBreakpoint) && numericBreakpoint > 0
        ? numericBreakpoint
        : COMPACT_BREAKPOINT;
    return numericWidth <= threshold;
}

export function isSidebarDrawerViewport(width, height) {
    const numericWidth = Number(width);
    if (!Number.isFinite(numericWidth) || numericWidth <= 0) {
        return false;
    }
    if (numericWidth <= SIDEBAR_DRAWER_BREAKPOINT) {
        return true;
    }
    const numericHeight = Number(height);
    if (!Number.isFinite(numericHeight) || numericHeight <= 0) {
        return false;
    }
    return numericWidth <= SIDEBAR_DRAWER_LANDSCAPE_MAX_WIDTH && numericHeight <= SIDEBAR_DRAWER_LANDSCAPE_MAX_HEIGHT;
}

/**
 * When a browser already shrinks the fixed viewport (`position: fixed; inset: 0`)
 * away from a side system rail while still reporting that rail in `env(safe-area-inset-*)`,
 * compute the already-accounted-for trim so inline safe-area padding is not subtracted twice.
 */
export function computeSafeAreaTrim({ vwWidth = 0, rootLeft = 0, rootWidth = 0, rawLeft = 0, rawRight = 0 } = {}) {
    const vw = Number(vwWidth);
    const left = Math.max(0, Number(rootLeft) || 0);
    const width = Number(rootWidth);
    const safeLeft = Math.max(0, Number(rawLeft) || 0);
    const safeRight = Math.max(0, Number(rawRight) || 0);
    if (!Number.isFinite(vw) || !Number.isFinite(width) || vw <= 0 || width <= 0) {
        return { left: 0, right: 0 };
    }
    const horizontalGap = Math.max(0, vw - width);
    if (horizontalGap < 1) {
        return { left: 0, right: 0 };
    }
    if (left > 0) {
        const rightGap = Math.max(0, vw - (left + width));
        return {
            left: Math.min(safeLeft, left),
            right: Math.min(safeRight, rightGap),
        };
    }
    if (safeRight > 0 && safeLeft === 0) {
        return { left: 0, right: Math.min(safeRight, horizontalGap) };
    }
    if (safeLeft > 0 && safeRight === 0) {
        return { left: Math.min(safeLeft, horizontalGap), right: 0 };
    }
    return {
        left: 0,
        right: Math.min(safeRight, horizontalGap),
    };
}

/**
 * Build a stable localStorage key scoped to the signed-in account and current site.
 */
export function preferenceKey(config = {}) {
    const rawSite = config?.workspaceUrl || config?.adminUrl || config?.restRoot || config?.siteName || 'default';
    let sitePart = String(rawSite).trim().toLowerCase();
    try {
        const parsed = new URL(String(rawSite));
        sitePart = `${parsed.origin}${parsed.pathname}`.replace(/\/+$/, '').toLowerCase();
    } catch {
        sitePart = sitePart.replace(/\/+$/, '');
    }
    if (!sitePart) {
        sitePart = 'default';
    }

    const hasUserId = config?.userId !== undefined && config?.userId !== null && String(config.userId).trim() !== '';
    const userPart = hasUserId
        ? String(config.userId).trim()
        : String(config?.userName || 'anon').trim().toLowerCase() || 'anon';

    return `${STORAGE_PREFIX}${sitePart}:${userPart}`;
}

export function drawerState(input = {}) {
    const compact = Boolean(input?.compact);
    const prevCollapsed = Boolean(input?.collapsed);
    const prevOpen = Boolean(input?.open);
    const event = typeof input?.event === 'string' ? input.event.trim().toLowerCase() : '';

    if (event === 'resize') {
        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'toggle') {
        if (compact) {
            const nextOpen = !prevOpen;
            return {
                collapsed: prevCollapsed,
                open: nextOpen,
                trap: nextOpen,
                focus: nextOpen ? 'drawer' : 'toggle',
            };
        }

        return {
            collapsed: !prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'open') {
        if (compact) {
            return {
                collapsed: prevCollapsed,
                open: true,
                trap: true,
                focus: 'drawer',
            };
        }

        return {
            collapsed: false,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'escape' || event === 'close' || event === 'dismiss' || event === 'backdrop' || event === 'swipe') {
        if (compact && prevOpen) {
            return {
                collapsed: prevCollapsed,
                open: false,
                trap: false,
                focus: 'toggle',
            };
        }

        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'navigate') {
        if (compact && prevOpen) {
            return {
                collapsed: prevCollapsed,
                open: false,
                trap: false,
                focus: 'main',
            };
        }

        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'panel') {
        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    const open = compact ? prevOpen : false;
    return {
        collapsed: prevCollapsed,
        open,
        trap: compact && open,
        focus: null,
    };
}

export function compactActionLabel(compact, label) {
    return compact && typeof label === 'string' && label ? label : undefined;
}

export function shouldCloseCompactOptions(target) {
    const trigger = target?.closest?.('button, a');
    return Boolean(trigger && !trigger.hasAttribute('aria-haspopup'));
}
