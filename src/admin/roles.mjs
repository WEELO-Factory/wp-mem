/**
 * Pure presentation helpers for workspace roles and effective capabilities.
 * WordPress remains the source of truth for capabilities, editable roles and persistence.
 */

export function roleLabels(member) {
    const roles = Array.isArray(member?.roles) ? member.roles : [];
    if (!roles.length) return 'No site role';
    return roles.map((role) => role?.name || role?.slug || '').filter(Boolean).join(', ');
}

export function capabilityGroups(capabilities = {}, catalog = []) {
    const groups = { administration: [], content: [] };
    for (const item of Array.isArray(catalog) ? catalog : []) {
        const entry = {
            ...item,
            allowed: Boolean(capabilities && capabilities[item.key]),
        };
        if (item.group === 'administration') groups.administration.push(entry);
        else groups.content.push(entry);
    }
    return groups;
}

export function editableRoleOptions(editableRoles = [], member = null) {
    const allowed = new Set(Array.isArray(member?.assignableRoles) ? member.assignableRoles : []);
    const options = [];
    for (const role of Array.isArray(editableRoles) ? editableRoles : []) {
        if (!role?.slug) continue;
        if (member && allowed.size && !allowed.has(role.slug) && role.slug !== member.primaryRole) {
            continue;
        }
        options.push({
            value: role.slug,
            label: `${role.name || role.slug} (${role.isOwner ? 'Owner' : 'Member'})`,
        });
    }
    return options;
}

export function filterMembers(members = [], search = '') {
    const term = typeof search === 'string' ? search.trim().toLowerCase() : '';
    if (!term) return Array.isArray(members) ? members : [];
    return (Array.isArray(members) ? members : []).filter((member) => {
        const haystack = [
            member?.displayName,
            member?.login,
            member?.tierLabel,
            ...(Array.isArray(member?.roles) ? member.roles.flatMap((role) => [role?.name, role?.slug]) : []),
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
        return haystack.includes(term);
    });
}

export const DEFAULT_MEMBER_ROLES_VIEW = Object.freeze({
    type: 'list',
    search: '',
    page: 1,
    perPage: 20,
    filters: [],
    fields: ['role', 'tier'],
});

/**
 * @typedef {{ type?: string, search?: string, page?: number, perPage?: number, filters?: Array<{ field?: string, operator?: string, value?: string }>, fields?: string[] }} MemberRolesView
 */

export function roleFilterFromView(view) {
    const filters = Array.isArray(view?.filters) ? view.filters : [];
    const match = filters.find((item) => item?.field === 'role' && typeof item?.value === 'string' && item.value.trim());
    return match ? match.value.trim() : '';
}

/**
 * @param {MemberRolesView} [view]
 */
export function memberRolesQueryParams(view = DEFAULT_MEMBER_ROLES_VIEW) {
    const search = typeof view?.search === 'string' ? view.search.trim().slice(0, 100) : '';
    const role = roleFilterFromView(view);
    const rawPage = Number(view?.page);
    const page = Number.isFinite(rawPage) && rawPage >= 1 ? Math.floor(rawPage) : 1;
    const rawPerPage = Number(view?.perPage);
    const perPage = Number.isFinite(rawPerPage) ? Math.min(100, Math.max(1, Math.floor(rawPerPage))) : 20;
    const params = { page, per_page: perPage };
    if (search) params.search = search;
    if (role) params.role = role;
    return params;
}

/**
 * @param {MemberRolesView} [current]
 * @param {MemberRolesView} [incoming]
 * @returns {MemberRolesView}
 */
export function nextMemberRolesView(current = DEFAULT_MEMBER_ROLES_VIEW, incoming = {}) {
    const prevSearch = typeof current?.search === 'string' ? current.search.trim() : '';
    const nextSearch = typeof incoming?.search === 'string' ? incoming.search.trim() : '';
    const prevRole = roleFilterFromView(current);
    const nextRole = roleFilterFromView(incoming);
    const prevPerPage = Number(current?.perPage) || 20;
    const rawPerPage = Number(incoming?.perPage);
    const nextPerPage = Number.isFinite(rawPerPage) ? Math.min(100, Math.max(1, Math.floor(rawPerPage))) : prevPerPage;
    const resetPage = prevSearch !== nextSearch || prevRole !== nextRole || prevPerPage !== nextPerPage;
    const rawPage = Number(incoming?.page);
    const page = resetPage ? 1 : Number.isFinite(rawPage) && rawPage >= 1 ? Math.floor(rawPage) : 1;

    return {
        ...DEFAULT_MEMBER_ROLES_VIEW,
        ...current,
        ...incoming,
        type: 'list',
        perPage: nextPerPage,
        page,
    };
}

export function canSubmitRoleChange(member, selectedRole, busy = false) {
    if (busy || !member?.canChangeRole || !selectedRole) return false;
    const assignable = Array.isArray(member.assignableRoles) ? member.assignableRoles : [];
    if (!assignable.includes(selectedRole)) return false;
    if (member.hasMultipleRoles) return true;
    return selectedRole !== member.primaryRole;
}
