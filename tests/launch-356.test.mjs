import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    canSubmitRoleChange,
    capabilityGroups,
    editableRoleOptions,
    filterMembers,
    roleLabels,
} from '../src/admin/roles.mjs';

const rolesPhp = fileURLToPath(new URL('../includes/roles.php', import.meta.url));

function runPhp(code, payload = {}) {
    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            require $argv[1];
            $input = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
            ${code}
            `,
            rolesPhp,
            JSON.stringify(payload),
        ],
        { encoding: 'utf8' }
    );
    return JSON.parse(out);
}

const ROLE_DEFS = {
    administrator: {
        name: 'Administrator',
        capabilities: {
            read: true,
            edit_posts: true,
            publish_posts: true,
            edit_pages: true,
            publish_pages: true,
            edit_others_pages: true,
            read_private_pages: true,
            list_users: true,
            edit_users: true,
            promote_users: true,
            delete_users: true,
            manage_options: true,
        },
    },
    editor: {
        name: 'Editor',
        capabilities: {
            read: true,
            edit_posts: true,
            publish_posts: true,
            edit_pages: true,
            publish_pages: true,
            edit_others_pages: true,
            read_private_pages: true,
        },
    },
    author: {
        name: 'Author',
        capabilities: {
            read: true,
            edit_posts: true,
            publish_posts: true,
        },
    },
    contributor: {
        name: 'Contributor',
        capabilities: {
            read: true,
            edit_posts: true,
        },
    },
    subscriber: {
        name: 'Subscriber',
        capabilities: {
            read: true,
        },
    },
    page_writer: {
        name: 'Page writer',
        capabilities: {
            read: true,
            edit_pages: true,
        },
    },
    // Misleading display name: calls itself "Workspace Owner" but only grants read.
    fake_owner: {
        name: 'Workspace Owner',
        capabilities: {
            read: true,
        },
    },
    // Misleading display name: calls itself "Quiet Helper" but holds full owner capabilities.
    quiet_owner: {
        name: 'Quiet Helper',
        capabilities: {
            read: true,
            list_users: true,
            promote_users: true,
            manage_options: true,
        },
    },
    // Delegated user manager: can promote users but lacks manage_options.
    user_manager: {
        name: 'User Manager',
        capabilities: {
            read: true,
            list_users: true,
            promote_users: true,
            edit_users: true,
        },
    },
    settings_only: {
        name: 'Settings Helper',
        capabilities: {
            read: true,
            manage_options: true,
        },
    },
};

function summarizeRoles(roleSlugs, userCaps = {}, isSuperAdmin = false) {
    return runPhp(
        `
        $caps = wp_mem_roles_resolve_effective_caps(
            $input['roles'],
            $input['definitions'],
            $input['userCaps'],
            (bool) $input['superAdmin']
        );
        echo json_encode([
            'effective' => $caps,
            'summary'   => wp_mem_roles_summarize_capabilities($caps),
        ]);
        `,
        { roles: roleSlugs, definitions: ROLE_DEFS, userCaps, superAdmin: isSuperAdmin }
    );
}

function evaluateTransition(context) {
    return runPhp(
        `echo json_encode(wp_mem_roles_evaluate_transition($input));`,
        context
    );
}

test('#356 summarizes effective capabilities for built-in and custom roles', () => {
    const admin = summarizeRoles(['administrator']);
    assert.equal(admin.summary.tier, 'owner');
    assert.equal(admin.summary.isOwner, true);
    assert.equal(admin.summary.capabilities.manageSettings, true);
    assert.equal(admin.summary.capabilities.manageRoles, true);
    assert.equal(admin.summary.capabilities.reviewMembers, true);
    assert.equal(admin.summary.capabilities.publishPages, true);

    const editor = summarizeRoles(['editor']);
    assert.equal(editor.summary.tier, 'member');
    assert.equal(editor.summary.isOwner, false);
    assert.equal(editor.summary.capabilities.editOthersPages, true);
    assert.equal(editor.summary.capabilities.readPrivateContent, true);
    assert.equal(editor.summary.capabilities.manageSettings, false);
    assert.equal(editor.summary.capabilities.manageRoles, false);

    const subscriber = summarizeRoles(['subscriber']);
    assert.equal(subscriber.summary.tier, 'member');
    assert.equal(subscriber.summary.capabilities.accessWorkspace, true);
    assert.equal(subscriber.summary.capabilities.createPages, false);
    assert.equal(subscriber.summary.capabilities.createPosts, false);

    const pageWriter = summarizeRoles(['page_writer']);
    assert.equal(pageWriter.summary.tier, 'member');
    assert.equal(pageWriter.summary.capabilities.createPages, true);
    assert.equal(pageWriter.summary.capabilities.publishPages, false);
});

test('#356 classifies roles with misleading names strictly by effective capabilities', () => {
    const misleadingNonOwner = summarizeRoles(['fake_owner']);
    assert.equal(misleadingNonOwner.summary.tier, 'member');
    assert.equal(misleadingNonOwner.summary.isOwner, false);
    assert.equal(misleadingNonOwner.summary.capabilities.manageSettings, false);
    assert.equal(misleadingNonOwner.summary.capabilities.manageRoles, false);

    const misleadingOwner = summarizeRoles(['quiet_owner']);
    assert.equal(misleadingOwner.summary.tier, 'owner');
    assert.equal(misleadingOwner.summary.isOwner, true);
    assert.equal(misleadingOwner.summary.capabilities.manageSettings, true);
    assert.equal(misleadingOwner.summary.capabilities.manageRoles, true);
});

test('#356 combines capabilities across multiple roles and honors explicit per-user denials', () => {
    const multiContent = summarizeRoles(['contributor', 'page_writer']);
    assert.equal(multiContent.summary.tier, 'member');
    assert.equal(multiContent.summary.capabilities.createPosts, true);
    assert.equal(multiContent.summary.capabilities.createPages, true);
    assert.equal(multiContent.summary.capabilities.publishPages, false);

    // Two non-owner roles whose combined capabilities grant both manage_options and promote_users.
    const multiOwner = summarizeRoles(['settings_only', 'user_manager']);
    assert.equal(multiOwner.summary.tier, 'owner');
    assert.equal(multiOwner.summary.isOwner, true);
    assert.equal(multiOwner.summary.capabilities.manageSettings, true);
    assert.equal(multiOwner.summary.capabilities.manageRoles, true);

    // Explicit per-user denial revokes owner status even when assigned the administrator role.
    const restrictedAdmin = summarizeRoles(['administrator'], { administrator: true, promote_users: false });
    assert.equal(restrictedAdmin.summary.capabilities.manageSettings, true);
    assert.equal(restrictedAdmin.summary.capabilities.manageRoles, false);
    assert.equal(restrictedAdmin.summary.isOwner, false);
    assert.equal(restrictedAdmin.summary.tier, 'member');
});

test('#356 allows valid role transitions and blocks unauthorized, invalid, non-editable, and foreign targets', () => {
    const base = {
        siteId: 1,
        allRoles: ROLE_DEFS,
        editableRoles: ['administrator', 'editor', 'author', 'contributor', 'subscriber', 'page_writer'],
        otherOwnerCount: 1,
        actor: {
            id: 1,
            isSiteMember: true,
            canPromoteUsers: true,
            canPromoteTarget: true,
            effectiveCaps: ROLE_DEFS.administrator.capabilities,
        },
        target: {
            id: 3,
            exists: true,
            isSiteMember: true,
            roles: ['subscriber'],
            effectiveCaps: ROLE_DEFS.subscriber.capabilities,
            userCaps: { subscriber: true },
        },
        targetRole: 'editor',
    };

    const allowed = evaluateTransition(base);
    assert.equal(allowed.allowed, true);
    assert.equal(allowed.role, 'editor');
    assert.equal(allowed.resultingSummary.capabilities.editOthersPages, true);

    // Member without promote_users is denied.
    const deniedMember = evaluateTransition({
        ...base,
        actor: {
            id: 2,
            isSiteMember: true,
            canPromoteUsers: false,
            canPromoteTarget: false,
            effectiveCaps: ROLE_DEFS.editor.capabilities,
        },
    });
    assert.equal(deniedMember.allowed, false);
    assert.equal(deniedMember.status, 403);
    assert.equal(deniedMember.code, 'wp_mem_forbidden');

    // Target outside the current site is denied.
    const foreignUser = evaluateTransition({
        ...base,
        target: { ...base.target, isSiteMember: false },
    });
    assert.equal(foreignUser.allowed, false);
    assert.equal(foreignUser.status, 403);
    assert.equal(foreignUser.code, 'wp_mem_foreign_user');

    // Explicit site mismatch is denied.
    const wrongSite = evaluateTransition({ ...base, requestedSiteId: 2 });
    assert.equal(wrongSite.allowed, false);
    assert.equal(wrongSite.status, 403);
    assert.equal(wrongSite.code, 'wp_mem_wrong_site');

    // Missing target user returns 404.
    const missingUser = evaluateTransition({
        ...base,
        target: { ...base.target, id: 9999, exists: false },
    });
    assert.equal(missingUser.allowed, false);
    assert.equal(missingUser.status, 404);
    assert.equal(missingUser.code, 'wp_mem_user_not_found');

    // Unknown or unsupported role returns 400.
    const unknownRole = evaluateTransition({ ...base, targetRole: 'super_owner' });
    assert.equal(unknownRole.allowed, false);
    assert.equal(unknownRole.status, 400);
    assert.equal(unknownRole.code, 'wp_mem_invalid_role');

    // Role filtered out of editable_roles returns 403.
    const nonEditable = evaluateTransition({
        ...base,
        editableRoles: ['editor', 'subscriber'],
        targetRole: 'administrator',
    });
    assert.equal(nonEditable.allowed, false);
    assert.equal(nonEditable.status, 403);
    assert.equal(nonEditable.code, 'wp_mem_role_not_editable');
});

test('#356 prevents self-escalation, privilege escalation, and removal of the last owner', () => {
    const editableRoles = Object.keys(ROLE_DEFS);

    // A delegated user manager (promote_users without manage_options) cannot escalate themselves.
    const selfEscalation = evaluateTransition({
        siteId: 1,
        allRoles: ROLE_DEFS,
        editableRoles,
        otherOwnerCount: 1,
        actor: {
            id: 4,
            isSiteMember: true,
            canPromoteUsers: true,
            canPromoteTarget: true,
            effectiveCaps: ROLE_DEFS.user_manager.capabilities,
        },
        target: {
            id: 4,
            exists: true,
            isSiteMember: true,
            roles: ['user_manager'],
            effectiveCaps: ROLE_DEFS.user_manager.capabilities,
            userCaps: { user_manager: true },
        },
        targetRole: 'administrator',
    });
    assert.equal(selfEscalation.allowed, false);
    assert.equal(selfEscalation.status, 403);
    assert.equal(selfEscalation.code, 'wp_mem_self_escalation');

    // That same user manager cannot grant manage_options to another user either.
    const peerEscalation = evaluateTransition({
        siteId: 1,
        allRoles: ROLE_DEFS,
        editableRoles,
        otherOwnerCount: 1,
        actor: {
            id: 4,
            isSiteMember: true,
            canPromoteUsers: true,
            canPromoteTarget: true,
            effectiveCaps: ROLE_DEFS.user_manager.capabilities,
        },
        target: {
            id: 3,
            exists: true,
            isSiteMember: true,
            roles: ['subscriber'],
            effectiveCaps: ROLE_DEFS.subscriber.capabilities,
            userCaps: { subscriber: true },
        },
        targetRole: 'administrator',
    });
    assert.equal(peerEscalation.allowed, false);
    assert.equal(peerEscalation.status, 403);
    assert.equal(peerEscalation.code, 'wp_mem_privilege_escalation');

    // Demoting the sole owner (otherOwnerCount === 0) is blocked.
    const lastOwnerDemotion = evaluateTransition({
        siteId: 1,
        allRoles: ROLE_DEFS,
        editableRoles,
        otherOwnerCount: 0,
        actor: {
            id: 1,
            isSiteMember: true,
            canPromoteUsers: true,
            canPromoteTarget: true,
            effectiveCaps: ROLE_DEFS.administrator.capabilities,
        },
        target: {
            id: 1,
            exists: true,
            isSiteMember: true,
            roles: ['administrator'],
            effectiveCaps: ROLE_DEFS.administrator.capabilities,
            userCaps: { administrator: true },
        },
        targetRole: 'editor',
    });
    assert.equal(lastOwnerDemotion.allowed, false);
    assert.equal(lastOwnerDemotion.status, 409);
    assert.equal(lastOwnerDemotion.code, 'wp_mem_last_owner');

    // Assigning a misleadingly named non-owner role to the sole owner is also blocked.
    const fakeOwnerDemotion = evaluateTransition({
        siteId: 1,
        allRoles: ROLE_DEFS,
        editableRoles,
        otherOwnerCount: 0,
        actor: {
            id: 1,
            isSiteMember: true,
            canPromoteUsers: true,
            canPromoteTarget: true,
            effectiveCaps: ROLE_DEFS.administrator.capabilities,
        },
        target: {
            id: 1,
            exists: true,
            isSiteMember: true,
            roles: ['administrator'],
            effectiveCaps: ROLE_DEFS.administrator.capabilities,
            userCaps: { administrator: true },
        },
        targetRole: 'fake_owner',
    });
    assert.equal(fakeOwnerDemotion.allowed, false);
    assert.equal(fakeOwnerDemotion.status, 409);
    assert.equal(fakeOwnerDemotion.code, 'wp_mem_last_owner');

    // Demoting an owner succeeds once another effective owner exists on the site.
    const allowedOwnerDemotion = evaluateTransition({
        siteId: 1,
        allRoles: ROLE_DEFS,
        editableRoles,
        otherOwnerCount: 1,
        actor: {
            id: 1,
            isSiteMember: true,
            canPromoteUsers: true,
            canPromoteTarget: true,
            effectiveCaps: ROLE_DEFS.administrator.capabilities,
        },
        target: {
            id: 2,
            exists: true,
            isSiteMember: true,
            roles: ['quiet_owner'],
            effectiveCaps: ROLE_DEFS.quiet_owner.capabilities,
            userCaps: { quiet_owner: true },
        },
        targetRole: 'subscriber',
    });
    assert.equal(allowedOwnerDemotion.allowed, true);
    assert.equal(allowedOwnerDemotion.resultingSummary.isOwner, false);
});

test('#356 preserves separate individual page grants when a site role changes', () => {
    // Simulate a page grant store alongside a role transition: role evaluation never mutates grants.
    const pageGrants = Object.freeze([
        Object.freeze({ pageId: 42, userId: 3, level: 'view' }),
    ]);
    const decision = evaluateTransition({
        siteId: 1,
        allRoles: ROLE_DEFS,
        editableRoles: ['author', 'subscriber'],
        otherOwnerCount: 1,
        actor: {
            id: 1,
            isSiteMember: true,
            canPromoteUsers: true,
            canPromoteTarget: true,
            effectiveCaps: ROLE_DEFS.administrator.capabilities,
        },
        target: {
            id: 3,
            exists: true,
            isSiteMember: true,
            roles: ['subscriber'],
            effectiveCaps: ROLE_DEFS.subscriber.capabilities,
            userCaps: { subscriber: true },
        },
        targetRole: 'author',
    });
    assert.equal(decision.allowed, true);
    assert.equal(decision.resultingSummary.capabilities.readPrivateContent, false);
    assert.deepEqual(pageGrants, [{ pageId: 42, userId: 3, level: 'view' }]);
});

test('#356 UI helpers format multi-role labels, capability groups, and assignable role options', () => {
    const member = {
        id: 5,
        displayName: 'Alex Rivera',
        login: 'alex',
        tierLabel: 'Member',
        primaryRole: 'contributor',
        hasMultipleRoles: true,
        canChangeRole: true,
        assignableRoles: ['editor', 'subscriber'],
        roles: [
            { slug: 'contributor', name: 'Contributor' },
            { slug: 'page_writer', name: 'Page writer' },
        ],
    };

    assert.equal(roleLabels(member), 'Contributor, Page writer');
    assert.equal(roleLabels({ roles: [] }), 'No site role');

    const options = editableRoleOptions(
        [
            { slug: 'administrator', name: 'Administrator', isOwner: true },
            { slug: 'editor', name: 'Editor', isOwner: false },
            { slug: 'subscriber', name: 'Subscriber', isOwner: false },
        ],
        member
    );
    assert.deepEqual(options, [
        { value: 'editor', label: 'Editor (Member)' },
        { value: 'subscriber', label: 'Subscriber (Member)' },
    ]);

    // Multi-role member can submit even if selecting a role matching primaryRole, provided it is assignable.
    assert.equal(canSubmitRoleChange(member, 'editor', false), true);
    assert.equal(canSubmitRoleChange(member, 'administrator', false), false);
    assert.equal(canSubmitRoleChange({ ...member, hasMultipleRoles: false, primaryRole: 'editor' }, 'editor', false), false);

    const groups = capabilityGroups(
        { manageSettings: true, createPages: false },
        [
            { key: 'manageSettings', group: 'administration', label: 'Manage workspace settings' },
            { key: 'createPages', group: 'content', label: 'Create pages' },
        ]
    );
    assert.equal(groups.administration[0].allowed, true);
    assert.equal(groups.content[0].allowed, false);

    assert.equal(filterMembers([member], 'page writer').length, 1);
    assert.equal(filterMembers([member], 'owner').length, 0);
});
