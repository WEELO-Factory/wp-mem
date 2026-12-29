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

    assert.equal(check({ resourceType: 'attachment', resourceId: 90, parentId: 42, requestedAction: 'read' }), true, 'Attachments are allowed only for read when attached to the explicitly granted page.');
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
        class WP_Post {
            public $post_author = 1;
            public function __construct($props = []) {
                foreach ((array) $props as $key => $value) { $this->$key = $value; }
            }
        }
        function get_post($id) { return new WP_Post((object) ['ID' => $id, 'post_author' => 1, 'post_type' => 'page', 'post_status' => 'publish']); }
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
    assert.equal(dbOnboard.allowed, true, 'Database invitation evaluation allows view/edit and rejects comment or unsupported target type.');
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

    assert.equal(dbCheck({ requestedAction: 'read' }), true, 'Database-scoped guest resource policy allows granted DB + workspace/own-draft records, denies unshared/private.');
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

test('#357 extra guest capabilities preserve scoped-guest isolation and block Internal reads (#547)', () => {
    // Pure scoped-account recognition: extra capabilities never drop isolation; only role promotion or super admin does.
    assert.equal(callPhp('wp_mem_guest_is_scoped_account', true, ['subscriber'], false), true);
    assert.equal(callPhp('wp_mem_guest_is_scoped_account', true, [], false), true);
    assert.equal(callPhp('wp_mem_guest_is_scoped_account', false, ['subscriber'], false), false);
    assert.equal(callPhp('wp_mem_guest_is_scoped_account', true, ['editor'], false), false);
    assert.equal(callPhp('wp_mem_guest_is_scoped_account', true, ['subscriber', 'editor'], false), false);
    assert.equal(callPhp('wp_mem_guest_is_scoped_account', true, ['administrator'], false), false);
    assert.equal(callPhp('wp_mem_guest_is_scoped_account', true, ['subscriber'], true), false);

    // Combined wp_mem_guest_is_scoped_guest() + wp_mem_internal_read_caps() check with upload_files and edit_posts caps.
    const visibilityModule = fileURLToPath(new URL('../includes/visibility.php', import.meta.url));
    const result = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                    define('ABSPATH', dirname($argv[1]) . '/');
                    function add_action() {}
                    function add_filter() {}
                    function absint($v) { return abs((int) $v); }
                    class WP_Post {
                        public $ID = 55;
                        public $post_type = 'page';
                        public $post_status = 'private';
                        public $post_password = '';
                    }
                    class WP_User {
                        public $ID;
                        public $roles;
                        public $allcaps;
                        public function __construct($id, $roles, $allcaps) {
                            $this->ID = $id;
                            $this->roles = $roles;
                            $this->allcaps = $allcaps;
                        }
                    }
                    $GLOBALS['users'] = [
                        10 => new WP_User(10, ['subscriber'], ['read' => true, 'upload_files' => true]),
                        11 => new WP_User(11, ['subscriber'], ['read' => true, 'edit_posts' => true, 'read_private_pages' => true]),
                        12 => new WP_User(12, [], ['read' => true, 'upload_files' => true]),
                        13 => new WP_User(13, ['editor'], ['read' => true, 'edit_pages' => true]),
                        14 => new WP_User(14, ['subscriber'], ['read' => true, 'upload_files' => true]),
                    ];
                    $GLOBALS['guest_marker'] = [10 => 1, 11 => 1, 12 => 1, 13 => 1];
                    function get_user_option($opt, $uid) { return $GLOBALS['guest_marker'][$uid] ?? false; }
                    function get_userdata($uid) { return $GLOBALS['users'][$uid] ?? false; }
                    function get_post($id) { return $id === 55 ? new WP_Post() : null; }
                    function get_post_meta($id, $key) { return $key === '_wp_mem_audience' ? 'internal' : ''; }
                    function wp_mem_permissions_record_db_id($post) { return 0; }
                    function is_user_member_of_blog($uid) { return isset($GLOBALS['users'][$uid]); }
                    require $argv[1];
                    require $argv[2];
                    echo json_encode([
                        'guestWithUpload'        => wp_mem_guest_is_scoped_guest(10),
                        'guestWithEditAndPriv'   => wp_mem_guest_is_scoped_guest(11),
                        'guestWithoutRole'       => wp_mem_guest_is_scoped_guest(12),
                        'promotedEditor'         => wp_mem_guest_is_scoped_guest(13),
                        'ordinarySubscriber'     => wp_mem_guest_is_scoped_guest(14),
                        'internalGuestUpload'    => wp_mem_internal_read_caps(['read_private_pages'], 'read_post', 10, [55]),
                        'internalGuestNoRole'    => wp_mem_internal_read_caps(['read_private_pages'], 'read_post', 12, [55]),
                        'internalPromotedEditor' => wp_mem_internal_read_caps(['read_private_pages'], 'read_post', 13, [55]),
                        'internalOrdinarySub'    => wp_mem_internal_read_caps(['read_private_pages'], 'read_post', 14, [55]),
                    ], JSON_THROW_ON_ERROR);
                `,
                guestModule,
                visibilityModule,
            ],
            { encoding: 'utf8' }
        )
    );

    assert.equal(result.guestWithUpload, true);
    assert.equal(result.guestWithEditAndPriv, true);
    assert.equal(result.guestWithoutRole, true);
    assert.equal(result.promotedEditor, false);
    assert.equal(result.ordinarySubscriber, false);
    assert.deepEqual(result.internalGuestUpload, ['read_private_pages']);
    assert.deepEqual(result.internalGuestNoRole, ['read_private_pages']);
    assert.deepEqual(result.internalPromotedEditor, ['read']);
    assert.deepEqual(result.internalOrdinarySub, ['read']);
});

test('#357 mention discovery denies view-only, database and global guest queries and keeps guest people self-only (#554)', () => {
    const mentionsModule = fileURLToPath(new URL('../includes/features/66.php', import.meta.url));
    const result = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                    define('ABSPATH', dirname($argv[1]) . '/');
                    function add_action() {}
                    function add_filter() {}
                    function __( $text, $domain = '' ) { return $text; }
                    function sanitize_key($k) { return strtolower(preg_replace('/[^a-z0-9_-]/', '', (string) $k)); }
                    function sanitize_title($s) { return strtolower(preg_replace('/[^a-z0-9-]+/', '-', trim((string) $s))); }
                    function is_email($s) { return (bool) filter_var($s, FILTER_VALIDATE_EMAIL); }
                    function esc_url_raw($u) { return (string) $u; }
                    function get_author_posts_url($id) { return 'https://example.test/author/' . (int) $id . '/'; }
                    class WP_User {
                        public $ID;
                        public $display_name;
                        public $user_nicename;
                        public function __construct($id, $name, $nice) {
                            $this->ID = $id;
                            $this->display_name = $name;
                            $this->user_nicename = $nice;
                        }
                    }
                    $GLOBALS['users'] = [
                        1 => new WP_User(1, 'Admin User', 'admin'),
                        2 => new WP_User(2, 'Editor User', 'editor'),
                        3 => new WP_User(3, 'Reader User', 'reader'),
                        10 => new WP_User(10, 'Guest Reviewer', 'guest-reviewer'),
                        11 => new WP_User(11, 'guest-email@example.test', 'guest-email@example.test'),
                    ];
                    function get_userdata($id) { return $GLOBALS['users'][$id] ?? false; }
                    function wp_mem_guest_is_scoped_guest($id) { return in_array((int) $id, [10, 11], true); }
                    function user_can($id, $cap) {
                        if ($cap !== 'edit_posts') return false;
                        // Even give guest 10 edit_posts to verify scoped guests stay denied globally.
                        return in_array((int) $id, [1, 2, 10], true);
                    }
                    function wp_mem_sharing_get_valid_page($id) {
                        // Page 42 = valid document; 77 = database (not valid document).
                        return (int) $id === 42 ? (object) ['ID' => 42, 'post_type' => 'page'] : null;
                    }
                    function wp_mem_sharing_can($page_id, $level, $user_id) {
                        if ((int) $page_id !== 42) return false;
                        $grants = [
                            1  => ['read', 'comment', 'edit'],
                            3  => ['read', 'comment'],
                            10 => ['read', 'comment'],
                            11 => ['read'], // view-only guest
                        ];
                        return in_array($level, $grants[(int) $user_id] ?? [], true);
                    }
                    require $argv[1];
                    echo json_encode([
                        'callerComment'       => wp_mem_mentions_required_caller_level('comment'),
                        'callerBody'          => wp_mem_mentions_required_caller_level('body'),
                        'callerNote'          => wp_mem_mentions_required_caller_level('note'),
                        'candidateComment'    => wp_mem_mentions_required_candidate_level('comment'),
                        'candidateBody'       => wp_mem_mentions_required_candidate_level('body'),
                        'candidateNote'       => wp_mem_mentions_required_candidate_level('note'),
                        'viewGuestComment'    => wp_mem_mentions_can_suggest(42, 'comment', 11),
                        'viewGuestBody'       => wp_mem_mentions_can_suggest(42, 'body', 11),
                        'viewGuestNote'       => wp_mem_mentions_can_suggest(42, 'note', 11),
                        'guestDatabase'       => wp_mem_mentions_can_suggest(77, 'comment', 10),
                        'guestGlobalWithCap'  => wp_mem_mentions_can_suggest(0, 'body', 10),
                        'commentGuestComment' => wp_mem_mentions_can_suggest(42, 'comment', 10),
                        'commentGuestBody'    => wp_mem_mentions_can_suggest(42, 'body', 10),
                        'commentGuestNote'    => wp_mem_mentions_can_suggest(42, 'note', 10),
                        'editorGlobal'        => wp_mem_mentions_can_suggest(0, 'body', 2),
                        'readerGlobal'        => wp_mem_mentions_can_suggest(0, 'body', 3),
                        'readerComment'       => wp_mem_mentions_can_suggest(42, 'comment', 3),
                        'readerNote'          => wp_mem_mentions_can_suggest(42, 'note', 3),
                        'selfEmpty'           => wp_mem_mentions_self_only_person(10, ''),
                        'selfMatch'           => wp_mem_mentions_self_only_person(10, 'reviewer'),
                        'selfOtherQuery'      => wp_mem_mentions_self_only_person(10, 'editor'),
                        'selfEmailSafe'       => wp_mem_mentions_self_only_person(11, ''),
                    ], JSON_THROW_ON_ERROR);
                `,
                mentionsModule,
            ],
            { encoding: 'utf8' }
        )
    );

    assert.equal(result.callerComment, 'comment');
    assert.equal(result.callerBody, 'edit');
    assert.equal(result.callerNote, 'edit');
    assert.equal(result.candidateComment, 'read');
    assert.equal(result.candidateBody, 'read');
    assert.equal(result.candidateNote, 'edit');

    assert.equal(result.viewGuestComment, false);
    assert.equal(result.viewGuestBody, false);
    assert.equal(result.viewGuestNote, false);
    assert.equal(result.guestDatabase, false);
    assert.equal(result.guestGlobalWithCap, false);
    assert.equal(result.commentGuestComment, true);
    assert.equal(result.commentGuestBody, false);
    assert.equal(result.commentGuestNote, false);

    assert.equal(result.editorGlobal, true);
    assert.equal(result.readerGlobal, false);
    assert.equal(result.readerComment, true);
    assert.equal(result.readerNote, false);

    assert.equal(result.selfEmpty.id, 10);
    assert.equal(result.selfEmpty.label, 'Guest Reviewer');
    assert.equal(result.selfMatch.id, 10);
    assert.equal(result.selfOtherQuery, null);
    assert.equal(result.selfEmailSafe.id, 11);
    assert.equal(result.selfEmailSafe.label.includes('@'), false);
    assert.equal(result.selfEmailSafe.handle.includes('@'), false);
});
