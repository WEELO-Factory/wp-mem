const HANDLE_PATTERN = /^sess_[0-9a-f]{24}$/;

export function isValidSessionHandle(handle) {
    return typeof handle === 'string' && HANDLE_PATTERN.test(handle);
}

export function normalizeSessionList(payload) {
    const data = payload && typeof payload === 'object' ? payload : {};
    const sessions = Array.isArray(data.sessions)
        ? data.sessions
              .filter((item) => item && typeof item === 'object' && isValidSessionHandle(item.id))
              .map((item) => ({
                  id: item.id,
                  isCurrent: Boolean(item.isCurrent),
                  deviceLabel:
                      typeof item.deviceLabel === 'string' && item.deviceLabel.trim()
                          ? item.deviceLabel.trim()
                          : 'Unknown device',
                  browser: typeof item.browser === 'string' && item.browser.trim() ? item.browser.trim() : 'Unknown',
                  platform:
                      typeof item.platform === 'string' && item.platform.trim() ? item.platform.trim() : 'Unknown',
                  deviceType: ['desktop', 'mobile', 'tablet', 'unknown'].includes(item.deviceType)
                      ? item.deviceType
                      : 'unknown',
                  ip: typeof item.ip === 'string' ? item.ip.trim() : '',
                  loginAt: typeof item.loginAt === 'string' && item.loginAt ? item.loginAt : null,
                  loginTimestamp: Number.isFinite(Number(item.loginTimestamp)) ? Math.max(0, Number(item.loginTimestamp)) : 0,
                  expiresAt: typeof item.expiresAt === 'string' && item.expiresAt ? item.expiresAt : null,
                  expiresTimestamp: Number.isFinite(Number(item.expiresTimestamp))
                      ? Math.max(0, Number(item.expiresTimestamp))
                      : 0,
              }))
        : [];

    const current = sessions.find((item) => item.isCurrent) || null;
    const hasCurrentSession = Boolean(data.hasCurrentSession && current);
    const otherCount = hasCurrentSession ? Math.max(0, sessions.length - 1) : sessions.length;

    return {
        callerContext: hasCurrentSession ? 'browser' : 'non-browser',
        hasCurrentSession,
        currentSessionId: hasCurrentSession ? current.id : null,
        totalCount: sessions.length,
        otherCount,
        canRevokeOthers: hasCurrentSession && otherCount > 0,
        sessions,
        message: typeof data.message === 'string' ? data.message : '',
    };
}

export function formatSessionTime(isoString) {
    if (typeof isoString !== 'string' || !isoString.trim()) {
        return 'Unknown time';
    }
    const parsed = new Date(isoString);
    if (Number.isNaN(parsed.getTime())) {
        return 'Unknown time';
    }
    return parsed.toISOString().replace('T', ' ').replace(/\.\d{3}Z$/, ' UTC');
}

export function sessionMetadataSummary(session) {
    if (!session || typeof session !== 'object') {
        return '';
    }
    const parts = [];
    if (session.loginAt) {
        parts.push('Signed in ' + formatSessionTime(session.loginAt));
    }
    if (session.expiresAt) {
        parts.push('Expires ' + formatSessionTime(session.expiresAt));
    }
    if (session.ip) {
        parts.push('IP ' + session.ip);
    }
    return parts.join(' · ');
}

export function applyRevokeResult(result) {
    const state = normalizeSessionList(result);
    const revoked = Boolean(result?.revoked);
    const currentSessionEnded = Boolean(result?.currentSessionEnded);
    const fallbackMessage = currentSessionEnded
        ? 'This browser session ended. Sign in again to continue.'
        : revoked
          ? 'Session ended.'
          : 'No active sessions were changed.';

    return {
        state,
        revoked,
        revokedCount: Number.isFinite(Number(result?.revokedCount)) ? Math.max(0, Number(result.revokedCount)) : 0,
        currentSessionEnded,
        noticeStatus: currentSessionEnded ? 'warning' : revoked ? 'success' : 'info',
        noticeMessage: typeof result?.message === 'string' && result.message.trim() ? result.message.trim() : fallbackMessage,
    };
}
