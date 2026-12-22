import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { frameState } from '../src/admin/frame.mjs';
import {
    adminCapabilities,
    adminPanels,
    settingsChanges,
    settingsDraftFromData,
    validateMemberDraft,
} from '../src/admin/workspace-admin.mjs';

const adminPhp = fileURLToPath(new URL('../includes/workspace-admin.php', import.meta.url));
const settingsPhp = fileURLToPath(new URL('../includes/settings.php', import.meta.url));

function callPhp(fn, ...args) {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                require $argv[1];
                $args = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                echo json_encode($argv[2](...$args), JSON_THROW_ON_ERROR);
            `,
            adminPhp,
            fn,
        ],
        { input: JSON.stringify(args), encoding: 'utf8' }
    );
    return JSON.parse(output);
}

test('#352 evaluates settings, member listing, creation and removal permissions separately', () => {
    const settingsOnly = callPhp('wp_mem_admin_evaluate_permissions', { manage_options: true }, false);
    assert.deepStrictEqual(settingsOnly, {
        manageSettings: true,
        listUsers: false,
        createUsers: false,
        removeUsers: false,
        editUsers: false,
        canAccess: true,
    });

    const listOnly = callPhp('wp_mem_admin_evaluate_permissions', { list_users: true }, false);
    assert.deepStrictEqual(listOnly, {
        manageSettings: false,
        listUsers: true,
        createUsers: false,
        removeUsers: false,
        editUsers: false,
        canAccess: true,
    });

    const singleSiteRemove = callPhp('wp_mem_admin_evaluate_permissions', { delete_users: true, remove_users: false }, false);
    assert.equal(singleSiteRemove.removeUsers, true);
    assert.equal(singleSiteRemove.canAccess, true);

    const multisiteNeedsRemove = callPhp('wp_mem_admin_evaluate_permissions', { delete_users: true, remove_users: false }, true);
    assert.equal(multisiteNeedsRemove.removeUsers, false);
    assert.equal(multisiteNeedsRemove.canAccess, false);

    const multisiteRemove = callPhp('wp_mem_admin_evaluate_permissions', { remove_users: true }, true);
    assert.equal(multisiteRemove.removeUsers, true);
    assert.equal(multisiteRemove.canAccess, true);

    const ordinaryMember = callPhp('wp_mem_admin_evaluate_permissions', { read: true, edit_pages: true }, false);
    assert.equal(ordinaryMember.canAccess, false);
});

test('#352 normalizes member search, role filter and pagination bounds', () => {
    const defaults = callPhp('wp_mem_admin_normalize_member_query', {});
    assert.deepStrictEqual(defaults, { search: '', role: '', page: 1, perPage: 20, offset: 0 });

    const clamped = callPhp('wp_mem_admin_normalize_member_query', {
        search: '  alice@example.test  ',
        role: 'Subscriber',
        page: 0,
        perPage: 500,
    });
    assert.deepStrictEqual(clamped, {
        search: 'alice@example.test',
        role: 'subscriber',
        page: 1,
        perPage: 50,
        offset: 0,
    });

    const invalidRole = callPhp('wp_mem_admin_normalize_member_query', {
        role: 'admin; DROP TABLE users',
        page: 3,
        perPage: 10,
    });
    assert.deepStrictEqual(invalidRole, {
        search: '',
        role: '',
        page: 3,
        perPage: 10,
        offset: 20,
    });

    const paginated = callPhp('wp_mem_admin_paginate_result', [{ id: 1 }, { id: 2 }], 25, 2, 10);
    assert.deepStrictEqual(paginated, {
        items: [{ id: 1 }, { id: 2 }],
        total: 25,
        totalPages: 3,
        page: 2,
        perPage: 10,
    });

    const emptyPage = callPhp('wp_mem_admin_paginate_result', [], 0, 1, 20);
    assert.equal(emptyPage.totalPages, 1);
});

test('#352 selects only safe member fields and strips credentials and private metadata', () => {
    const projected = callPhp(
        'wp_mem_admin_select_member_fields',
        {
            ID: 9,
            user_login: 'dana',
            display_name: '',
            user_email: 'dana@example.test',
            roles: ['editor', 'editor', ''],
            user_registered: '2026-12-01 10:00:00',
            user_pass: '$P$BsecretHash',
            user_activation_key: '1700000000:$P$Breset',
            session_tokens: { abc: { expiration: 999 } },
            application_passwords: ['secret'],
            meta: { wp_capabilities: ['editor'] },
        },
        {
            currentUserId: 1,
            canRemove: true,
            canEdit: true,
            editUrl: 'https://demo.invalid/wp-admin/user-edit.php?user_id=9',
            roleLabels: { editor: 'Editor' },
        }
    );
    assert.deepStrictEqual(projected, {
        id: 9,
        login: 'dana',
        displayName: 'dana',
        email: 'dana@example.test',
        roles: ['editor'],
        roleLabels: ['Editor'],
        registeredAt: '2026-12-01 10:00:00',
        isCurrentUser: false,
        canRemove: true,
        editUrl: 'https://demo.invalid/wp-admin/user-edit.php?user_id=9',
    });
    for (const secret of ['user_pass', 'user_activation_key', 'session_tokens', 'application_passwords', 'meta']) {
        assert.equal(secret in projected, false, `Must not expose ${secret}`);
    }

    const selfNoEdit = callPhp(
        'wp_mem_admin_select_member_fields',
        { ID: 1, user_login: 'admin', display_name: 'Owner', user_email: 'owner@example.test', roles: ['administrator'] },
        { currentUserId: 1, canRemove: true, canEdit: false, editUrl: 'https://demo.invalid/wp-admin/profile.php' }
    );
    assert.equal(selfNoEdit.isCurrentUser, true);
    assert.equal(selfNoEdit.canRemove, false);
    assert.equal(selfNoEdit.editUrl, '');
});

test('#352 validates supported defaults and rejects invalid values, nonces, methods and denied requests', () => {
    const baseCtx = {
        canManageSettings: true,
        nonceValid: true,
        method: 'POST',
        siteId: 2,
        isMultisite: false,
        allowedDefaultRoles: ['subscriber', 'contributor', 'author', 'editor'],
    };

    const valid = callPhp(
        'wp_mem_admin_validate_settings_update',
        {
            defaultMode: 'native',
            siteTitle: '  Team Workspace  ',
            siteTagline: 'Notes and docs',
            defaultRole: 'contributor',
            membershipOpen: true,
        },
        baseCtx
    );
    assert.deepStrictEqual(valid, {
        ok: true,
        siteId: 2,
        changes: {
            defaultMode: 'native',
            siteTitle: 'Team Workspace',
            siteTagline: 'Notes and docs',
            defaultRole: 'contributor',
            membershipOpen: true,
        },
    });

    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { defaultMode: 'native' }, { ...baseCtx, canManageSettings: false }).status, 403);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { defaultMode: 'native' }, { ...baseCtx, nonceValid: false }).status, 403);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { defaultMode: 'native' }, { ...baseCtx, method: 'GET' }).status, 405);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', {}, baseCtx).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { defaultMode: 'classic' }, baseCtx).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { siteTitle: '   ' }, baseCtx).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { defaultRole: 'administrator' }, baseCtx).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { membershipOpen: 'yes' }, baseCtx).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { membershipOpen: true }, { ...baseCtx, isMultisite: true }).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_settings_update', { adminEmail: 'x@example.test' }, baseCtx).status, 400);
});

test('#352 preserves personal override precedence and enforces site isolation', () => {
    const state = {
        siteDefaults: { 1: 'native', 2: 'workspace' },
        userOverrides: {
            1: { 10: 'workspace' },
            2: { 11: 'native' },
        },
    };
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...state, siteId: 1, userId: 10 }), 'workspace');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...state, siteId: 1, userId: 11 }), 'native');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...state, siteId: 2, userId: 10 }), 'workspace');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...state, siteId: 2, userId: 11 }), 'native');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...state, siteId: 3, userId: 10 }), 'workspace');

    // Saving a new or identical site default must preserve BOTH the saving owner's and another user's explicit options.
    const withOwnerOverride = {
        siteDefaults: { 1: 'workspace', 2: 'workspace' },
        userOverrides: {
            1: { 1: 'workspace', 10: 'workspace' },
            2: { 1: 'native' },
        },
    };
    const afterChange = callPhp('wp_mem_admin_apply_site_default', withOwnerOverride, 1, 1, 'native');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...afterChange, siteId: 1, userId: 1 }), 'workspace');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...afterChange, siteId: 1, userId: 10 }), 'workspace');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...afterChange, siteId: 1, userId: 11 }), 'native');
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...afterChange, siteId: 2, userId: 1 }), 'native');

    const afterSameSave = callPhp('wp_mem_admin_apply_site_default', afterChange, 1, 1, 'native');
    assert.deepStrictEqual(afterSameSave.userOverrides, withOwnerOverride.userOverrides);
    assert.equal(callPhp('wp_mem_admin_resolve_opening_mode', { ...afterSameSave, siteId: 1, userId: 1 }), 'workspace');

    // Verify wp_mem_settings_update_default_mode updates only the site option and rejects invalid values.
    const settingsResult = JSON.parse(execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        $GLOBALS['opts'] = [];
        $GLOBALS['user_opts'] = [1 => ['wp_mem_admin_mode' => 'workspace'], 2 => ['wp_mem_admin_mode' => 'workspace']];
        function __($s) { return $s; }
        function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
        function update_option($k, $v) {
            if (($GLOBALS['opts'][$k] ?? null) === $v) return false;
            $GLOBALS['opts'][$k] = $v;
            return true;
        }
        function add_action() {}
        require $argv[1];
        echo json_encode([
            'setNative'   => wp_mem_settings_update_default_mode('native'),
            'resaveNative'=> wp_mem_settings_update_default_mode('native'),
            'setWorkspace'=> wp_mem_settings_update_default_mode('workspace'),
            'invalid'     => wp_mem_settings_update_default_mode('bogus'),
            'userOpts'    => $GLOBALS['user_opts'],
        ], JSON_THROW_ON_ERROR);
    `, settingsPhp], { encoding: 'utf8' }));
    assert.equal(settingsResult.setNative.ok, true);
    assert.equal(settingsResult.resaveNative.ok, true);
    assert.equal(settingsResult.setWorkspace.ok, true);
    assert.equal(settingsResult.invalid.ok, false);
    assert.equal(settingsResult.invalid.status, 400);
    assert.deepStrictEqual(settingsResult.userOpts, {
        1: { wp_mem_admin_mode: 'workspace' },
        2: { wp_mem_admin_mode: 'workspace' },
    });
});

test('#352 validates member creation with default role and enforces safe removal guards', () => {
    const createCtx = {
        canCreateUsers: true,
        nonceValid: true,
        defaultRole: 'contributor',
        allowedDefaultRoles: ['subscriber', 'contributor', 'editor'],
        existingLogins: ['admin'],
        existingEmails: ['admin@example.test'],
    };

    const created = callPhp(
        'wp_mem_admin_validate_member_creation',
        { login: 'newmember', email: 'new@example.test', displayName: 'New Member', sendNotification: false },
        createCtx
    );
    assert.deepStrictEqual(created, {
        ok: true,
        member: {
            login: 'newmember',
            email: 'new@example.test',
            displayName: 'New Member',
            role: 'contributor',
            sendNotification: false,
        },
    });

    assert.equal(callPhp('wp_mem_admin_validate_member_creation', { login: 'x', email: 'x@example.test' }, { ...createCtx, canCreateUsers: false }).status, 403);
    assert.equal(callPhp('wp_mem_admin_validate_member_creation', { login: 'x', email: 'x@example.test', role: 'administrator' }, createCtx).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_member_creation', { login: 'admin', email: 'unique@example.test' }, createCtx).status, 409);
    assert.equal(callPhp('wp_mem_admin_validate_member_creation', { login: 'unique', email: 'admin@example.test' }, createCtx).status, 409);
    assert.equal(callPhp('wp_mem_admin_validate_member_creation', { login: 'unique', email: 'not-an-email' }, createCtx).status, 400);

    const removeBase = {
        canRemoveUsers: true,
        canRemoveTarget: true,
        nonceValid: true,
        actorId: 1,
        targetId: 5,
        targetExists: true,
        sameSite: true,
        targetIsAdmin: false,
        adminCount: 1,
        isMultisite: false,
        authoredContentCount: 0,
    };
    assert.deepStrictEqual(callPhp('wp_mem_admin_validate_member_removal', removeBase), { ok: true });
    assert.equal(callPhp('wp_mem_admin_validate_member_removal', { ...removeBase, canRemoveUsers: false }).status, 403);
    assert.equal(callPhp('wp_mem_admin_validate_member_removal', { ...removeBase, canRemoveTarget: false }).status, 403);
    assert.equal(callPhp('wp_mem_admin_validate_member_removal', { ...removeBase, targetId: 1 }).status, 400);
    assert.equal(callPhp('wp_mem_admin_validate_member_removal', { ...removeBase, sameSite: false }).status, 404);
    assert.equal(callPhp('wp_mem_admin_validate_member_removal', { ...removeBase, targetIsAdmin: true, adminCount: 1 }).status, 409);
    assert.equal(callPhp('wp_mem_admin_validate_member_removal', { ...removeBase, authoredContentCount: 2 }).status, 409);
    assert.deepStrictEqual(callPhp('wp_mem_admin_validate_member_removal', { ...removeBase, isMultisite: true, authoredContentCount: 2 }), { ok: true });
});

test('#352 UI helpers gate administration access and compute minimal settings diffs', () => {
    assert.equal(adminCapabilities({}).canAccess, false);
    assert.equal(adminCapabilities({ admin: { canManageSettings: true } }).canAccess, true);
    assert.equal(frameState({ active: 'admin', canAdmin: false }).active, 'home');
    assert.equal(frameState({ active: 'admin', canAdmin: true }).active, 'admin');

    const initial = settingsDraftFromData({
        defaultMode: 'workspace',
        siteTitle: 'Workspace',
        siteTagline: 'Notes',
        defaultRole: 'subscriber',
        membershipOpen: false,
    });
    assert.deepStrictEqual(settingsChanges(initial, { ...initial }), {});
    assert.deepStrictEqual(
        settingsChanges(initial, { ...initial, defaultMode: 'native', membershipOpen: true }, true),
        { defaultMode: 'native' }
    );
    assert.equal(validateMemberDraft({ login: 'alice', email: 'alice@example.test' }).valid, true);
    assert.equal(validateMemberDraft({ login: '', email: 'alice@example.test' }).valid, false);
    assert.equal(validateMemberDraft({ login: 'alice', email: 'bad' }).valid, false);

    // #69 workspace and WordPress Discussion email delivery switches validate strictly and diff cleanly.
    const emailValid = callPhp(
        'wp_mem_admin_validate_settings_update',
        {
            workspaceEmailsEnabled: false,
            workspaceReplyEmailsEnabled: false,
            commentsNotify: false,
            notesNotify: true,
        },
        {
            canManageSettings: true,
            nonceValid: true,
            method: 'POST',
            siteId: 1,
            isMultisite: false,
            allowedDefaultRoles: ['subscriber', 'editor'],
        }
    );
    assert.deepStrictEqual(emailValid, {
        ok: true,
        siteId: 1,
        changes: {
            workspaceEmailsEnabled: false,
            workspaceReplyEmailsEnabled: false,
            commentsNotify: false,
            notesNotify: true,
        },
    });
    assert.equal(
        callPhp(
            'wp_mem_admin_validate_settings_update',
            { commentsNotify: 'no' },
            { canManageSettings: true, nonceValid: true, method: 'POST', siteId: 1, isMultisite: false, allowedDefaultRoles: ['subscriber'] }
        ).status,
        400
    );
    assert.deepStrictEqual(
        settingsChanges(initial, { ...initial, workspaceEmailsEnabled: false, notesNotify: false }),
        { workspaceEmailsEnabled: false, notesNotify: false }
    );
    // Narrow custom roles: every role with canAccess gets a real panel without granting additional access.
    const removeOnlyCaps = adminCapabilities({ admin: { canRemoveUsers: true } });
    assert.equal(removeOnlyCaps.canAccess, true);
    assert.deepStrictEqual(adminPanels(removeOnlyCaps), {
        showSettings: false,
        showMemberDirectory: false,
        showAddMember: false,
        showRemoveOnlyGuidance: true,
        showMembersCard: true,
        hasPanel: true,
    });
    assert.deepStrictEqual(
        callPhp('wp_mem_admin_visible_panels', { manageSettings: false, listUsers: false, createUsers: false, removeUsers: true }),
        {
            showSettings: false,
            showMemberDirectory: false,
            showAddMember: false,
            showRemoveGuidance: true,
            showMembersCard: true,
            hasPanel: true,
        }
    );
    assert.equal(adminPanels(adminCapabilities({})).hasPanel, false);
});

test('#417 choosing Site default clears just the current override and follows subsequent site changes', () => {
    const accountPhp = fileURLToPath(new URL('../includes/features/347.php', import.meta.url));
    const states = JSON.parse(execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        function add_action() {}
        function __($s) { return $s; }
        $site = 'workspace';
        $choices = [1 => 'workspace', 2 => 'workspace'];
        function get_option($key, $fallback = false) { return $GLOBALS['site']; }
        function update_option($key, $mode) { $GLOBALS['site'] = $mode; return true; }
        function get_user_option($key, $id) { return $GLOBALS['choices'][$id] ?? false; }
        function delete_user_option($id, $key, $global) {
            if ($global || $key !== WP_MEM_MODE_OPTION) throw new RuntimeException('Unexpected option scope');
            unset($GLOBALS['choices'][$id]);
            return true;
        }
        require $argv[1];
        require $argv[2];
        function modes() {
            return array_map(static fn($id) => wp_mem_account_get_preference_state($id)['effectiveMode'], [1, 2]);
        }
        wp_mem_settings_update_default_mode('native');
        $states = [modes()];
        wp_mem_account_persist_preference(1, 'default');
        $states[] = modes();
        wp_mem_settings_update_default_mode('workspace');
        $states[] = modes();
        echo json_encode($states, JSON_THROW_ON_ERROR);
    `, settingsPhp, accountPhp], { encoding: 'utf8' }));
    assert.deepEqual(states, [['workspace', 'workspace'], ['native', 'workspace'], ['workspace', 'workspace']]);
});
