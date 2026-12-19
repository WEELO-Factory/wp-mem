/**
 * Pure presentation helpers for workspace roles and effective capabilities (#356).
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

export function canSubmitRoleChange(member, selectedRole, busy = false) {
    if (busy || !member?.canChangeRole || !selectedRole) return false;
    const assignable = Array.isArray(member.assignableRoles) ? member.assignableRoles : [];
    if (!assignable.includes(selectedRole)) return false;
    if (member.hasMultipleRoles) return true;
    return selectedRole !== member.primaryRole;
}
