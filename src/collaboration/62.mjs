const DEFAULT_STALE_AFTER_MS = 30000;

function parseTimestampMs(value) {
    if (typeof value === 'number' && Number.isFinite(value)) {
        return value;
    }
    if (typeof value === 'string' && value.trim() !== '') {
        const parsed = Date.parse(value);
        return Number.isNaN(parsed) ? null : parsed;
    }
    return null;
}

/**
 * Resolve active participants and cursor positions for a page from presence events.
 * Scopes strictly to pageId, updates sessions in place, honors departures/revocations,
 * and expires stale heartbeats.
 */
export function resolvePagePresence(input) {
    if (!input || typeof input !== 'object') {
        return { pageId: null, participants: [] };
    }

    const {
        pageId = null,
        now,
        staleAfterMs = DEFAULT_STALE_AFTER_MS,
        events = [],
        allowedUserIds = null,
        viewerAuthorized = true,
    } = input;

    if (pageId === null || viewerAuthorized === false || !Array.isArray(events)) {
        return { pageId, participants: [] };
    }

    const nowMs = parseTimestampMs(now);
    const maxAgeMs =
        typeof staleAfterMs === 'number' && Number.isFinite(staleAfterMs) && staleAfterMs >= 0
            ? staleAfterMs
            : DEFAULT_STALE_AFTER_MS;

    const allowedSet = Array.isArray(allowedUserIds) ? new Set(allowedUserIds) : null;
    const sessions = new Map();
    const revokedUsers = new Map();

    for (const event of events) {
        if (!event || typeof event !== 'object' || event.pageId !== pageId) {
            continue;
        }

        const eventMs = parseTimestampMs(event.timestamp);
        if (eventMs === null) {
            continue;
        }

        if (event.type === 'revoke') {
            if (event.userId != null) {
                const prevRevoke = revokedUsers.get(event.userId);
                if (prevRevoke == null || eventMs >= prevRevoke) {
                    revokedUsers.set(event.userId, eventMs);
                }
            }
            continue;
        }

        const sessionId = event.sessionId;
        if (typeof sessionId !== 'string' || sessionId === '') {
            continue;
        }

        const existing = sessions.get(sessionId);
        if (existing && eventMs < existing.lastTimestampMs) {
            continue;
        }

        if (event.type === 'leave' || event.type === 'disconnect') {
            sessions.set(sessionId, {
                active: false,
                lastTimestampMs: eventMs,
                userId: event.userId ?? existing?.userId ?? null,
                name: event.name ?? existing?.name ?? '',
                sessionId,
                blockId: null,
                offset: null,
            });
            continue;
        }

        if (event.type === 'cursor' || event.type === 'join' || event.type === 'heartbeat') {
            const hasMode = event.mode === 'editing' || event.mode === 'viewing';
            const mode = hasMode ? event.mode : existing?.mode;
            const isViewing = mode === 'viewing';
            const hasCursor = event.blockId !== undefined;
            sessions.set(sessionId, {
                active: true,
                lastTimestampMs: eventMs,
                userId: event.userId ?? existing?.userId ?? null,
                name: typeof event.name === 'string' ? event.name : (existing?.name ?? ''),
                sessionId,
                mode,
                blockId: isViewing ? null : hasCursor ? event.blockId : (existing?.blockId ?? null),
                offset: isViewing ? null : event.offset !== undefined ? event.offset : (existing?.offset ?? null),
            });
        }
    }

    const participants = [];
    for (const state of sessions.values()) {
        if (!state.active) {
            continue;
        }

        if (allowedSet && !allowedSet.has(state.userId)) {
            continue;
        }

        const revokedAtMs = revokedUsers.get(state.userId);
        if (revokedAtMs != null && revokedAtMs >= state.lastTimestampMs) {
            continue;
        }

        if (nowMs !== null && nowMs - state.lastTimestampMs > maxAgeMs) {
            continue;
        }

        participants.push({
            userId: state.userId,
            name: state.name,
            sessionId: state.sessionId,
            ...(state.mode ? { mode: state.mode } : {}),
            blockId: state.blockId,
            offset: state.offset,
        });
    }

    return {
        pageId,
        participants,
    };
}
