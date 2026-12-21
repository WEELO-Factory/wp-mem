import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const guestModule = fileURLToPath(new URL('../includes/guest-onboarding.php', import.meta.url));

function callPhp(fn, ...args) {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function __( $text, $domain ) { return $text; }
                require $argv[1];
                $args = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                echo json_encode(call_user_func_array($argv[2], $args), JSON_THROW_ON_ERROR);
            `,
            guestModule,
            fn,
        ],
        { input: JSON.stringify(args), encoding: 'utf8' }
    );
    return JSON.parse(output);
}

function callUsernameGenerator(email, taken) {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                require $argv[1];
                $payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                $taken = array_flip($payload['taken']);
                echo json_encode(
                    wp_mem_guest_generate_username($payload['email'], static fn($u) => isset($taken[$u])),
                    JSON_THROW_ON_ERROR
                );
            `,
            guestModule,
        ],
        { input: JSON.stringify({ email, taken }), encoding: 'utf8' }
    );
    return JSON.parse(output);
}

const baseInvite = {
    id: 'inv_abc123',
    page_id: 42,
    email: 'guest@example.test',
    level: 'comment',
    status: 'pending',
    created_at: 1_700_000_000,
    expires_at: 1_700_100_000,
    accepted_by: 0,
    accepted_at: 0,
    revoked_at: 0,
};

test('#357 fresh email recipient without an existing account is routed to guest onboarding', () => {
    const result = callPhp('wp_mem_guest_evaluate_invite', {
        invite: baseInvite,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 0,
        currentUserId: 0,
        currentUserEmail: '',
        hasActiveGrant: false,
    });
    assert.equal(result.allowed, true);
    assert.equal(result.action, 'onboard_new_guest');
    assert.equal(result.level, 'comment');
});

test('#357 existing account holder is prompted to sign in rather than creating a duplicate user', () => {
    const result = callPhp('wp_mem_guest_evaluate_invite', {
        invite: baseInvite,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 17,
        currentUserId: 0,
        currentUserEmail: '',
        hasActiveGrant: false,
    });
    assert.equal(result.allowed, true);
    assert.equal(result.action, 'sign_in_existing');
    assert.equal(result.code, 'existing_account');
});

test('#357 signed-in recipient matching invited email case-insensitively can redeem', () => {
    const result = callPhp('wp_mem_guest_evaluate_invite', {
        invite: baseInvite,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 17,
        currentUserId: 17,
        currentUserEmail: '  GUEST@Example.TEST ',
        hasActiveGrant: false,
    });
    assert.equal(result.allowed, true);
    assert.equal(result.action, 'redeem_existing');
    assert.equal(result.level, 'comment');
});

test('#357 wrong signed-in identity is rejected without consuming the invitation', () => {
    const result = callPhp('wp_mem_guest_evaluate_invite', {
        invite: baseInvite,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 17,
        currentUserId: 99,
        currentUserEmail: 'intruder@example.test',
        hasActiveGrant: false,
    });
    assert.equal(result.allowed, false);
    assert.equal(result.action, 'reject');
    assert.equal(result.code, 'wp_mem_invite_wrong_email');
    assert.equal(result.status, 403);
});

test('#357 invalid, wrong-page, revoked and expired invitations are rejected', () => {
    for (const [label, overrides, expectedCode] of [
        ['missing invite', { invite: null }, 'wp_mem_invite_invalid'],
        ['trashed or invalid target page', { targetPageValid: false }, 'wp_mem_invite_invalid'],
        ['mismatched page ID', { targetPageId: 99 }, 'wp_mem_invite_invalid'],
        ['revoked timestamp', { invite: { ...baseInvite, revoked_at: 1_700_000_100 } }, 'wp_mem_invite_revoked'],
        ['revoked status', { invite: { ...baseInvite, status: 'revoked' } }, 'wp_mem_invite_revoked'],
        ['expired invitation', { now: 1_700_100_000 }, 'wp_mem_invite_expired'],
        ['invalid level', { invite: { ...baseInvite, level: 'admin' } }, 'wp_mem_invite_invalid'],
    ]) {
        const result = callPhp('wp_mem_guest_evaluate_invite', {
            invite: baseInvite,
            now: 1_700_000_500,
            targetPageId: 42,
            targetPageValid: true,
            existingUserId: 0,
            currentUserId: 0,
            currentUserEmail: '',
            hasActiveGrant: false,
            ...overrides,
        });
        assert.equal(result.allowed, false, label);
        assert.equal(result.code, expectedCode, label);
        assert.equal(result.status, 403, label);
    }
});

test('#357 duplicate redemption is idempotent only while the original grant stays active and rejects replay otherwise', () => {
    const accepted = { ...baseInvite, status: 'accepted', accepted_by: 17, accepted_at: 1_700_000_200 };

    // Anonymous replay cannot re-open onboarding.
    const anonReplay = callPhp('wp_mem_guest_evaluate_invite', {
        invite: accepted,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 17,
        currentUserId: 0,
        currentUserEmail: '',
        hasActiveGrant: true,
    });
    assert.equal(anonReplay.allowed, false);
    assert.equal(anonReplay.code, 'wp_mem_invite_used');

    // Another signed-in user cannot replay.
    const otherReplay = callPhp('wp_mem_guest_evaluate_invite', {
        invite: accepted,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 17,
        currentUserId: 25,
        currentUserEmail: 'guest@example.test',
        hasActiveGrant: true,
    });
    assert.equal(otherReplay.allowed, false);
    assert.equal(otherReplay.code, 'wp_mem_invite_used');

    // Accepting user cannot replay after their grant was revoked.
    const revokedGrantReplay = callPhp('wp_mem_guest_evaluate_invite', {
        invite: accepted,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 17,
        currentUserId: 17,
        currentUserEmail: 'guest@example.test',
        hasActiveGrant: false,
    });
    assert.equal(revokedGrantReplay.allowed, false);
    assert.equal(revokedGrantReplay.code, 'wp_mem_invite_revoked');

    // Same user with active grant gets an idempotent confirmation without duplicate grants.
    const idempotent = callPhp('wp_mem_guest_evaluate_invite', {
        invite: accepted,
        now: 1_700_000_500,
        targetPageId: 42,
        targetPageValid: true,
        existingUserId: 17,
        currentUserId: 17,
        currentUserEmail: 'guest@example.test',
        hasActiveGrant: true,
    });
    assert.equal(idempotent.allowed, true);
    assert.equal(idempotent.action, 'already_redeemed');
});

test('#357 password validation and unique username generation reject unsafe inputs and avoid collisions', () => {
    assert.equal(callPhp('wp_mem_guest_validate_password', 'short').valid, false);
    assert.equal(callPhp('wp_mem_guest_validate_password', '        ').valid, false);
    assert.equal(callPhp('wp_mem_guest_validate_password', 'goodpass\0bad').valid, false);
    assert.equal(callPhp('wp_mem_guest_validate_password', 'ValidGuestPass!2026').valid, true);

    assert.equal(callUsernameGenerator('alice.reviewer@example.test', []), 'alice.reviewer');
    assert.equal(callUsernameGenerator('alice@example.test', ['alice', 'alice-2']), 'alice-3');
    assert.equal(callUsernameGenerator('+++@example.test', []), 'guest');
});

test('#357 role preservation and least-privilege checks keep existing members intact and restrict new guests', () => {
    assert.deepEqual(
        callPhp('wp_mem_guest_role_plan', { existingUser: true, existingRoles: ['editor'] }),
        { createUser: false, assignedRole: '', markGuestOnly: false, preservedRoles: ['editor'] }
    );
    assert.deepEqual(
        callPhp('wp_mem_guest_role_plan', { existingUser: true, existingRoles: ['subscriber'] }),
        { createUser: false, assignedRole: '', markGuestOnly: false, preservedRoles: ['subscriber'] }
    );
    assert.deepEqual(
        callPhp('wp_mem_guest_role_plan', { existingUser: false }),
        { createUser: true, assignedRole: 'subscriber', markGuestOnly: true, preservedRoles: ['subscriber'] }
    );

    assert.equal(callPhp('wp_mem_guest_is_least_privilege', ['subscriber'], { read: true }), true);
    assert.equal(callPhp('wp_mem_guest_is_least_privilege', ['editor'], { read: true, edit_pages: true }), false);
    assert.equal(callPhp('wp_mem_guest_is_least_privilege', ['subscriber'], { read: true, list_users: true }), false);
    assert.equal(callPhp('wp_mem_guest_is_least_privilege', ['subscriber'], { read: true, edit_pages: true }), false);
    assert.equal(callPhp('wp_mem_guest_is_least_privilege', [], { read: true }), false);
});

test('#357 page-scoped guest policy isolates nested pages, files, databases, records and member admin', () => {
    const granted = { 42: 'comment' };
    const check = (overrides) =>
        callPhp('wp_mem_guest_resource_allowed', {
            isScopedGuest: true,
            resourceType: 'page',
            resourceId: 42,
            parentId: 0,
            requestedAction: 'read',
            grantedPages: granted,
            ...overrides,
        });

    // Granted page allows read and comment, never edit or share.
    assert.equal(check({ requestedAction: 'read' }), true);
    assert.equal(check({ requestedAction: 'comment' }), true);
    assert.equal(check({ requestedAction: 'edit' }), false);
    assert.equal(check({ requestedAction: 'share' }), false);

    // Unshared private parent (41), child (43), and sibling (44) are denied.
    assert.equal(check({ resourceId: 41 }), false);
    assert.equal(check({ resourceId: 43, parentId: 42 }), false);
    assert.equal(check({ resourceId: 44 }), false);

    // Attachments are allowed only for read when attached to the explicitly granted page.
    assert.equal(check({ resourceType: 'attachment', resourceId: 90, parentId: 42, requestedAction: 'read' }), true);
    assert.equal(check({ resourceType: 'attachment', resourceId: 90, parentId: 42, requestedAction: 'edit' }), false);
    assert.equal(check({ resourceType: 'attachment', resourceId: 91, parentId: 44, requestedAction: 'read' }), false);
    assert.equal(check({ resourceType: 'attachment', resourceId: 92, parentId: 0, requestedAction: 'read' }), false);

    // Databases, records, and member administration are always denied for scoped guests.
    assert.equal(check({ resourceType: 'wp_mem_db', resourceId: 50 }), false);
    assert.equal(check({ resourceType: 'wp_mem_record', resourceId: 51 }), false);
    assert.equal(check({ resourceType: 'users', resourceId: 0, requestedAction: 'read' }), false);
    assert.equal(check({ resourceType: 'page', resourceId: 42, requestedAction: 'manage_users' }), false);
});

test('#357 invitation details are visible only to managers and the still-authorized inviter', () => {
    const result = execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        function get_post($id) { return (object) ['post_author' => 1]; }
        function user_can($id, $cap) { return $id === 4 && $cap === 'manage_options'; }
        function wp_mem_sharing_can($page, $level, $id) { return $page === 11 && $level === 'share' && $id !== 5; }
        function wp_mem_sharing_get_invites($id) {
            return [['id' => 'inv_A', 'invited_by' => 2], ['id' => 'inv_B', 'invited_by' => 5]];
        }
        require $argv[1];
        echo json_encode([
            wp_mem_guest_can_inspect_invite(11, 1, 'inv_A'),
            wp_mem_guest_can_inspect_invite(11, 2, 'inv_A'),
            wp_mem_guest_can_inspect_invite(11, 3, 'inv_A'),
            wp_mem_guest_can_inspect_invite(11, 4, 'inv_A'),
            wp_mem_guest_can_inspect_invite(11, 5, 'inv_B'),
            wp_mem_guest_can_inspect_invite(12, 2, 'inv_A'),
        ]);
    `, guestModule], { encoding: 'utf8' });
    assert.deepEqual(JSON.parse(result), [true, true, false, true, false, false]);
});

test('#357 shared scoped object resolver supports pages and databases and rejects unsupported or trashed targets', () => {
    const supported = callPhp('wp_mem_guest_supported_object_types');
    assert.ok(supported.includes('page'));
    assert.ok(supported.includes('post'));
    assert.ok(supported.includes('wp_mem_record'));
    assert.ok(supported.includes('wp_mem_db'));

    // Target type + status validation.
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'page', 'private'), true);
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'wp_mem_db', 'private'), true);
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'wp_mem_db', 'publish'), true);
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'wp_mem_db', 'draft'), true);
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'wp_mem_db', 'trash'), false);
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'page', 'auto-draft'), false);
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'attachment', 'inherit'), false);
    assert.equal(callPhp('wp_mem_guest_is_supported_target', 'revision', 'inherit'), false);

    // Target route & level descriptions.
    assert.equal(callPhp('wp_mem_guest_target_route', 'wp_mem_db', 77), '#/database/77');
    assert.equal(callPhp('wp_mem_guest_target_route', 'page', 42), '#/read/42');
    assert.equal(callPhp('wp_mem_guest_level_description', 'view', 'wp_mem_db'), 'View one shared database');
    assert.equal(callPhp('wp_mem_guest_level_description', 'edit', 'wp_mem_db'), 'Edit one shared database');

    // Database invitation evaluation allows view/edit and rejects comment or unsupported target type.
    const dbInvite = { ...baseInvite, page_id: 77, level: 'edit' };
    const dbOnboard = callPhp('wp_mem_guest_evaluate_invite', {
        invite: dbInvite,
        now: 1_700_000_500,
        targetPageId: 77,
        targetPageValid: true,
        targetPostType: 'wp_mem_db',
        existingUserId: 0,
        currentUserId: 0,
        currentUserEmail: '',
        hasActiveGrant: false,
    });
    assert.equal(dbOnboard.allowed, true);
    assert.equal(dbOnboard.action, 'onboard_new_guest');
    assert.equal(dbOnboard.level, 'edit');

    const dbCommentRejected = callPhp('wp_mem_guest_evaluate_invite', {
        invite: { ...dbInvite, level: 'comment' },
        now: 1_700_000_500,
        targetPageId: 77,
        targetPageValid: true,
        targetPostType: 'wp_mem_db',
        existingUserId: 0,
        currentUserId: 0,
        currentUserEmail: '',
        hasActiveGrant: false,
    });
    assert.equal(dbCommentRejected.allowed, false);
    assert.equal(dbCommentRejected.code, 'wp_mem_invite_invalid');

    const unsupportedTypeRejected = callPhp('wp_mem_guest_evaluate_invite', {
        invite: dbInvite,
        now: 1_700_000_500,
        targetPageId: 77,
        targetPageValid: true,
        targetPostType: 'attachment',
        existingUserId: 0,
        currentUserId: 0,
        currentUserEmail: '',
        hasActiveGrant: false,
    });
    assert.equal(unsupportedTypeRejected.allowed, false);
    assert.equal(unsupportedTypeRejected.code, 'wp_mem_invite_invalid');

    // Database-scoped guest resource policy allows granted DB + workspace/own-draft records, denies unshared/private.
    const dbCheck = (overrides) =>
        callPhp('wp_mem_guest_resource_allowed', {
            isScopedGuest: true,
            resourceType: 'wp_mem_db',
            resourceId: 77,
            parentId: 0,
            requestedAction: 'read',
            grantedPages: { 77: 'edit' },
            ...overrides,
        });

    assert.equal(dbCheck({ requestedAction: 'read' }), true);
    assert.equal(dbCheck({ requestedAction: 'edit' }), true);
    assert.equal(dbCheck({ requestedAction: 'comment' }), false);
    assert.equal(dbCheck({ requestedAction: 'share' }), false);
    assert.equal(dbCheck({ resourceId: 88 }), false, 'Unshared database must stay denied');
    assert.equal(dbCheck({ resourceType: 'wp_mem_record', resourceId: 91, parentId: 77, requestedAction: 'read' }), true);
    assert.equal(dbCheck({ resourceType: 'wp_mem_record', resourceId: 91, parentId: 77, requestedAction: 'edit' }), true);
    assert.equal(dbCheck({ resourceType: 'wp_mem_record', resourceId: 92, parentId: 77, isOwnDraft: true, requestedAction: 'edit' }), true);
    assert.equal(dbCheck({ resourceType: 'wp_mem_record', resourceId: 93, parentId: 77, isRestricted: true, requestedAction: 'read' }), false);
    assert.equal(dbCheck({ resourceType: 'wp_mem_record', resourceId: 94, parentId: 88, requestedAction: 'read' }), false);
    assert.equal(dbCheck({ resourceType: 'wp_mem_record', resourceId: 92, parentId: 77, grantedPages: { 77: 'view' }, isOwnDraft: true, requestedAction: 'read' }), false);
    assert.equal(dbCheck({ resourceType: 'wp_mem_record', resourceId: 91, parentId: 77, grantedPages: { 77: 'view' }, requestedAction: 'edit' }), false);
    assert.equal(dbCheck({ resourceType: 'page', resourceId: 42, requestedAction: 'read' }), false, 'Unshared page must stay denied');
});
