export const COMPACT_BREAKPOINT = 900;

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
