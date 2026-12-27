/**
 * Pure, Node-safe helpers for the workspace administration screen (#352).
 */

export function adminCapabilities(config) {
    const raw =
        config && typeof config === 'object' && config.admin && typeof config.admin === 'object'
            ? config.admin
            : {};
    const canManageSettings = Boolean(raw.canManageSettings);
    const canListUsers = Boolean(raw.canListUsers);
    const canCreateUsers = Boolean(raw.canCreateUsers);
    const canRemoveUsers = Boolean(raw.canRemoveUsers);
    return {
        canManageSettings,
        canListUsers,
        canCreateUsers,
        canRemoveUsers,
        canAccess: canManageSettings || canListUsers || canCreateUsers || canRemoveUsers,
    };
}

export function adminPanels(caps) {
    const showSettings = Boolean(caps?.canManageSettings);
    const showMemberDirectory = Boolean(caps?.canListUsers);
    const showAddMember = Boolean(caps?.canCreateUsers);
    const canRemoveUsers = Boolean(caps?.canRemoveUsers);
    const showMembersCard = showMemberDirectory || showAddMember || canRemoveUsers;
    const showRemoveOnlyGuidance = canRemoveUsers && !showMemberDirectory && !showAddMember;
    return {
        showSettings,
        showMemberDirectory,
        showAddMember,
        showRemoveOnlyGuidance,
        showMembersCard,
        hasPanel: showSettings || showMembersCard,
    };
}

export function settingsDraftFromData(data) {
    return {
        defaultMode: data?.defaultMode === 'native' ? 'native' : 'workspace',
        verificationChangeThreshold: String(data?.verificationChangeThreshold ?? 0),
        siteTitle: typeof data?.siteTitle === 'string' ? data.siteTitle : '',
        siteTagline: typeof data?.siteTagline === 'string' ? data.siteTagline : '',
        defaultRole: typeof data?.defaultRole === 'string' ? data.defaultRole : 'subscriber',
        membershipOpen: Boolean(data?.membershipOpen),
        workspaceEmailsEnabled: data?.workspaceEmailsEnabled !== false,
        workspaceReplyEmailsEnabled: data?.workspaceReplyEmailsEnabled !== false,
        commentsNotify: data?.commentsNotify !== false,
        notesNotify: data?.notesNotify !== false,
    };
}

export function settingsChanges(initial, draft, isMultisite = false) {
    if (!initial || !draft) return {};
    const changes = {};
    if (draft.defaultMode !== initial.defaultMode) {
        changes.defaultMode = draft.defaultMode;
    }
    if (draft.verificationChangeThreshold !== initial.verificationChangeThreshold) {
        changes.verificationChangeThreshold = Number(draft.verificationChangeThreshold);
    }
    const nextTitle = typeof draft.siteTitle === 'string' ? draft.siteTitle.trim() : '';
    if (nextTitle !== (initial.siteTitle || '').trim()) {
        changes.siteTitle = nextTitle;
    }
    const nextTagline = typeof draft.siteTagline === 'string' ? draft.siteTagline.trim() : '';
    if (nextTagline !== (initial.siteTagline || '').trim()) {
        changes.siteTagline = nextTagline;
    }
    if (draft.defaultRole !== initial.defaultRole) {
        changes.defaultRole = draft.defaultRole;
    }
    if (!isMultisite && Boolean(draft.membershipOpen) !== Boolean(initial.membershipOpen)) {
        changes.membershipOpen = Boolean(draft.membershipOpen);
    }
    for (const key of ['workspaceEmailsEnabled', 'workspaceReplyEmailsEnabled', 'commentsNotify', 'notesNotify']) {
        if (Boolean(draft[key]) !== Boolean(initial[key])) {
            changes[key] = Boolean(draft[key]);
        }
    }
    return changes;
}

export function validateMemberDraft(draft) {
    const login = typeof draft?.login === 'string' ? draft.login.trim() : '';
    const email = typeof draft?.email === 'string' ? draft.email.trim() : '';
    const displayName = typeof draft?.displayName === 'string' ? draft.displayName.trim() : '';
    const sendNotification = draft?.sendNotification !== false;
    const valid = login.length > 0 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
    return { valid, login, email, displayName, sendNotification };
}
