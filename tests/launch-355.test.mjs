import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    allowedGrantLevels,
    allowedGrantOptions,
    clampGrantLevel,
    delegateLimitNotice,
    resharingStatusText,
} from '../src/admin/resharing.mjs';

const resharingPhp = fileURLToPath(new URL('../includes/resharing.php', import.meta.url));
const sharingPhp = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));

/**
 * Execute real includes/resharing.php + includes/sharing.php logic inside a
 * clean in-memory WordPress PHP shim so unit tests exercise the exact PHP
 * permission and policy functions without mocking their decisions.
 */
function runPhpScenario(scenarioScript) {
    const harness = String.raw`
        define('ABSPATH', __DIR__ . '/');
        define('DAY_IN_SECONDS', 86400);
        define('WP_MEM_DOCUMENT_TYPES', array('page', 'post', 'wp_mem_record'));

        class WP_Post {
            public int $ID;
            public string $post_type = 'page';
            public string $post_status = 'private';
            public int $post_author = 1;
            public string $post_title = 'Private Page';
            public string $post_content = '';
            public string $post_password = '';
            public string $post_modified_gmt = '2026-12-19 00:00:00';
            public function __construct(array $props) {
                foreach ($props as $k => $v) { $this->$k = $v; }
            }
        }
        class WP_User {
            public int $ID;
            public string $display_name;
            public string $user_email;
            public string $user_nicename;
            public function __construct(int $id, string $name, string $email) {
                $this->ID = $id;
                $this->display_name = $name;
                $this->user_email = $email;
                $this->user_nicename = strtolower($name);
            }
        }
        class WP_Error {
            public string $code;
            public string $message;
            public array $data;
            public function __construct(string $code, string $message = '', $data = array()) {
                $this->code = $code;
                $this->message = $message;
                $this->data = is_array($data) ? $data : array();
            }
            public function get_error_code(): string { return $this->code; }
            public function get_error_message(): string { return $this->message; }
            public function get_error_data() { return $this->data; }
        }
        function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
        function absint($v): int { return abs((int) $v); }
        function __(string $t): string { return $t; }
        function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }
        function sanitize_key(string $s): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($s)); }
        function sanitize_email(string $s): string { return trim($s); }
        function is_email(string $s): bool { return (bool) filter_var($s, FILTER_VALIDATE_EMAIL); }
        function add_action() {}
        function add_filter() {}
        function wp_salt(): string { return 'unit-test-salt'; }

        $GLOBALS['__posts'] = array(
            101 => new WP_Post(array('ID' => 101, 'post_author' => 1, 'post_status' => 'private', 'post_title' => 'Page A')),
            102 => new WP_Post(array('ID' => 102, 'post_author' => 1, 'post_status' => 'private', 'post_title' => 'Page B')),
            103 => new WP_Post(array('ID' => 103, 'post_author' => 1, 'post_status' => 'private', 'post_title' => 'Locked Page', 'post_password' => 'secret')),
        );
        $GLOBALS['__users'] = array(
            1 => new WP_User(1, 'Owner', 'owner@example.test'),
            2 => new WP_User(2, 'Core Editor', 'core-editor@example.test'),
            3 => new WP_User(3, 'Scoped Editor', 'scoped-editor@example.test'),
            4 => new WP_User(4, 'Commenter', 'commenter@example.test'),
            5 => new WP_User(5, 'Viewer', 'viewer@example.test'),
            6 => new WP_User(6, 'Outsider', 'outsider@example.test'),
            7 => new WP_User(7, 'Site Admin', 'admin@example.test'),
        );
        $GLOBALS['__meta'] = array();
        $GLOBALS['__current_user'] = 1;
        $GLOBALS['__password_required'] = array(103 => true);

        function get_post($id) { return $GLOBALS['__posts'][(int) $id] ?? null; }
        function get_userdata($id) { return $GLOBALS['__users'][(int) $id] ?? false; }
        function get_user_by($field, $value) {
            foreach ($GLOBALS['__users'] as $u) {
                if ('email' === $field && strtolower($u->user_email) === strtolower((string) $value)) return $u;
            }
            return false;
        }
        function get_users() { return array_values($GLOBALS['__users']); }
        function get_current_user_id(): int { return (int) $GLOBALS['__current_user']; }
        function comments_open($id): bool { return true; }
        function post_password_required($post): bool { return ! empty($GLOBALS['__password_required'][$post->ID]); }
        function get_post_meta($id, $key, $single = false) { return $GLOBALS['__meta'][(int) $id][$key] ?? ''; }
        function update_post_meta($id, $key, $val) { $GLOBALS['__meta'][(int) $id][$key] = $val; return true; }
        function user_can($uid, $cap, $object_id = 0): bool {
            $uid = (int) $uid;
            if ('manage_options' === $cap) return in_array($uid, array(1, 7), true);
            if ('edit_post' === $cap) return in_array($uid, array(1, 2, 7), true);
            if ('read_post' === $cap) return in_array($uid, array(1, 2, 7), true);
            if ('read' === $cap) return isset($GLOBALS['__users'][$uid]);
            return false;
        }

        require $argv[1];
        require $argv[2];

        // Seed scoped grants on page 101: user 3 (edit), user 4 (comment), user 5 (view).
        wp_mem_sharing_save_grants(101, array(
            array('id' => 'grt_3', 'page_id' => 101, 'user_id' => 3, 'email' => 'scoped-editor@example.test', 'level' => 'edit', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time() - 60, 'expires_at' => 0, 'revoked_at' => 0),
            array('id' => 'grt_4', 'page_id' => 101, 'user_id' => 4, 'email' => 'commenter@example.test', 'level' => 'comment', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time() - 60, 'expires_at' => 0, 'revoked_at' => 0),
            array('id' => 'grt_5', 'page_id' => 101, 'user_id' => 5, 'email' => 'viewer@example.test', 'level' => 'view', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time() - 60, 'expires_at' => 0, 'revoked_at' => 0),
        ));
    ` + '\n' + scenarioScript;

    const stdout = execFileSync('php', ['-r', harness, resharingPhp, sharingPhp], { encoding: 'utf8' });
    return JSON.parse(stdout);
}

test('#355 default, allowed, and withdrawn resharing policy separates distribution from editing across all roles', () => {
    const result = runPhpScenario(`
        $actors = array(
            'owner'        => 1,
            'siteAdmin'    => 7,
            'coreEditor'   => 2,
            'scopedEditor' => 3,
            'commenter'    => 4,
            'viewer'       => 5,
            'outsider'     => 6,
        );
        $snapshot = static function (int $page_id) use ($actors): array {
            $out = array();
            foreach ($actors as $label => $uid) {
                $out[$label] = array(
                    'read'         => wp_mem_sharing_can($page_id, 'read', $uid),
                    'comment'      => wp_mem_sharing_can($page_id, 'comment', $uid),
                    'edit'         => wp_mem_sharing_can($page_id, 'edit', $uid),
                    'share'        => wp_mem_sharing_can($page_id, 'share', $uid),
                    'managePolicy' => wp_mem_sharing_can($page_id, 'manage_sharing', $uid),
                    'maxGrant'     => wp_mem_resharing_max_grant_level($page_id, $uid),
                );
            }
            return $out;
        };

        $default = $snapshot(101);

        // Allow editors up to comment.
        $resEditors = wp_mem_resharing_update_policy(101, 1, array('mode' => 'editors', 'editorMaxLevel' => 'comment'));
        $editorsAllowed = $snapshot(101);

        // Delegate specifically to coreEditor (view) and scopedEditor (comment).
        $resDelegates = wp_mem_resharing_update_policy(101, 1, array(
            'mode' => 'delegates',
            'delegates' => array(
                array('userId' => 2, 'maxLevel' => 'view'),
                array('userId' => 3, 'maxLevel' => 'comment'),
            ),
        ));
        $delegatesAllowed = $snapshot(101);
        $otherPage = $snapshot(102);

        // Withdraw resharing back to owner_only.
        $resWithdrawn = wp_mem_resharing_update_policy(101, 1, array('mode' => 'owner_only'));
        $withdrawn = $snapshot(101);

        echo json_encode(array(
            'default'          => $default,
            'editorsAllowed'   => $editorsAllowed,
            'delegatesAllowed' => $delegatesAllowed,
            'otherPage'        => $otherPage,
            'withdrawn'        => $withdrawn,
            'editorsErr'       => is_wp_error($resEditors),
            'delegatesErr'     => is_wp_error($resDelegates),
            'withdrawnErr'     => is_wp_error($resWithdrawn),
        ));
    `);

    assert.equal(result.editorsErr, false);
    assert.equal(result.delegatesErr, false);
    assert.equal(result.withdrawnErr, false);

    // Default owner_only: only owner and siteAdmin can share or manage policy; editors still edit!
    assert.deepEqual(result.default.owner, { read: true, comment: true, edit: true, share: true, managePolicy: true, maxGrant: 'edit' });
    assert.deepEqual(result.default.siteAdmin, { read: true, comment: true, edit: true, share: true, managePolicy: true, maxGrant: 'edit' });
    assert.deepEqual(result.default.coreEditor, { read: true, comment: true, edit: true, share: false, managePolicy: false, maxGrant: '' });
    assert.deepEqual(result.default.scopedEditor, { read: true, comment: true, edit: true, share: false, managePolicy: false, maxGrant: '' });
    assert.deepEqual(result.default.commenter, { read: true, comment: true, edit: false, share: false, managePolicy: false, maxGrant: '' });
    assert.deepEqual(result.default.viewer, { read: true, comment: false, edit: false, share: false, managePolicy: false, maxGrant: '' });
    assert.deepEqual(result.default.outsider, { read: false, comment: false, edit: false, share: false, managePolicy: false, maxGrant: '' });

    // Allowed editors mode (capped at comment): both coreEditor and scopedEditor gain share up to comment, never managePolicy; commenter/viewer/outsider remain blocked.
    assert.equal(result.editorsAllowed.coreEditor.share, true);
    assert.equal(result.editorsAllowed.coreEditor.managePolicy, false);
    assert.equal(result.editorsAllowed.coreEditor.maxGrant, 'comment');
    assert.equal(result.editorsAllowed.scopedEditor.share, true);
    assert.equal(result.editorsAllowed.scopedEditor.managePolicy, false);
    assert.equal(result.editorsAllowed.scopedEditor.maxGrant, 'comment');
    assert.equal(result.editorsAllowed.commenter.share, false);
    assert.equal(result.editorsAllowed.viewer.share, false);
    assert.equal(result.editorsAllowed.outsider.share, false);

    // Delegates mode: per-user caps enforced; page 102 unaffected.
    assert.equal(result.delegatesAllowed.coreEditor.maxGrant, 'view');
    assert.equal(result.delegatesAllowed.scopedEditor.maxGrant, 'comment');
    assert.equal(result.otherPage.coreEditor.share, false);
    assert.equal(result.otherPage.scopedEditor.share, false);

    // Withdrawn: immediately reverts to default; ordinary edit/comment/read preserved.
    assert.deepEqual(result.withdrawn, result.default);
});

test('#355 invalid delegation, policy takeover attempts, cross-page entries, and revoked or expired access fail closed', () => {
    const result = runPhpScenario(`
        $errCode = static fn($v) => is_wp_error($v) ? $v->get_error_code() : 'ok';

        // Non-managers (core editor, scoped editor, commenter, viewer, outsider) cannot change policy.
        $nonManagerCodes = array();
        foreach (array(2, 3, 4, 5, 6) as $uid) {
            $nonManagerCodes[$uid] = $errCode(wp_mem_resharing_update_policy(101, $uid, array('mode' => 'editors', 'editorMaxLevel' => 'edit')));
        }

        // Invalid delegations attempted by owner.
        $invalidMode      = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'everyone')));
        $invalidEditorCap = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'editors', 'editorMaxLevel' => 'share')));
        $ownerOnlyWithDel = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'owner_only', 'delegates' => array(array('userId' => 2, 'maxLevel' => 'view')))));
        $delegateViewer   = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 5, 'maxLevel' => 'view')))));
        $delegateComment  = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 4, 'maxLevel' => 'view')))));
        $delegateOutsider = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 6, 'maxLevel' => 'view')))));
        $delegateMissing  = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 999, 'maxLevel' => 'view')))));
        $delegateOwner    = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 1, 'maxLevel' => 'view')))));
        $delegateAdmin    = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 7, 'maxLevel' => 'view')))));
        $delegateDup      = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 2, 'maxLevel' => 'view'), array('userId' => 2, 'maxLevel' => 'edit')))));
        $delegateBadLevel = $errCode(wp_mem_resharing_update_policy(101, 1, array('mode' => 'delegates', 'delegates' => array(array('userId' => 2, 'maxLevel' => 'share')))));

        // Cross-page injected meta entry on page 102 pointing to page 101 must be ignored.
        update_post_meta(102, WP_MEM_RESHARING_META_KEY, array(
            'mode' => 'delegates',
            'max_level' => 'view',
            'delegates' => array(array('page_id' => 101, 'user_id' => 2, 'max_level' => 'view')),
        ));
        $crossPageCanShare = wp_mem_sharing_can(102, 'share', 2);

        // Delegated scoped editor loses resharing immediately on expiry or revocation, and cannot change policy even while delegated.
        wp_mem_resharing_update_policy(101, 1, array(
            'mode' => 'delegates',
            'delegates' => array(array('userId' => 3, 'maxLevel' => 'comment')),
        ));
        $delegatePolicyAttempt = $errCode(wp_mem_resharing_update_policy(101, 3, array('mode' => 'editors', 'editorMaxLevel' => 'edit')));
        $beforeExpiry = wp_mem_sharing_can(101, 'share', 3);

        // Expire user 3's grant.
        $grants = wp_mem_sharing_get_grants(101);
        $grants[0]['expires_at'] = time() - 10;
        wp_mem_sharing_save_grants(101, $grants);
        $afterExpiry = wp_mem_sharing_can(101, 'share', 3);

        // Restore non-expired then revoke user 3's grant.
        $grants[0]['expires_at'] = 0;
        $grants[0]['revoked_at'] = time() - 5;
        wp_mem_sharing_save_grants(101, $grants);
        $afterRevoke = wp_mem_sharing_can(101, 'share', 3);

        // Password-locked page blocks scoped editor delegation.
        wp_mem_sharing_save_grants(103, array(
            array('id' => 'grt_lock', 'page_id' => 103, 'user_id' => 3, 'email' => 'scoped-editor@example.test', 'level' => 'edit', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time() - 60, 'expires_at' => 0, 'revoked_at' => 0),
        ));
        update_post_meta(103, WP_MEM_RESHARING_META_KEY, array('mode' => 'editors', 'max_level' => 'view', 'delegates' => array()));
        $GLOBALS['__current_user'] = 3;
        $passwordLockedScoped = wp_mem_sharing_can(103, 'share', 3);

        echo json_encode(compact(
            'nonManagerCodes', 'invalidMode', 'invalidEditorCap', 'ownerOnlyWithDel',
            'delegateViewer', 'delegateComment', 'delegateOutsider', 'delegateMissing',
            'delegateOwner', 'delegateAdmin', 'delegateDup', 'delegateBadLevel',
            'crossPageCanShare', 'delegatePolicyAttempt', 'beforeExpiry', 'afterExpiry',
            'afterRevoke', 'passwordLockedScoped'
        ));
    `);

    for (const uid of [2, 3, 4, 5, 6]) {
        assert.equal(result.nonManagerCodes[uid], 'wp_mem_forbidden');
    }
    assert.equal(result.invalidMode, 'wp_mem_invalid_policy_mode');
    assert.equal(result.invalidEditorCap, 'wp_mem_invalid_level');
    assert.equal(result.ownerOnlyWithDel, 'wp_mem_invalid_delegate');
    assert.equal(result.delegateViewer, 'wp_mem_ineligible_delegate');
    assert.equal(result.delegateComment, 'wp_mem_ineligible_delegate');
    assert.equal(result.delegateOutsider, 'wp_mem_ineligible_delegate');
    assert.equal(result.delegateMissing, 'wp_mem_invalid_delegate');
    assert.equal(result.delegateOwner, 'wp_mem_invalid_delegate');
    assert.equal(result.delegateAdmin, 'wp_mem_invalid_delegate');
    assert.equal(result.delegateDup, 'wp_mem_duplicate_delegate');
    assert.equal(result.delegateBadLevel, 'wp_mem_invalid_delegate');
    assert.equal(result.crossPageCanShare, false);
    assert.equal(result.delegatePolicyAttempt, 'wp_mem_forbidden');
    assert.equal(result.beforeExpiry, true);
    assert.equal(result.afterExpiry, false);
    assert.equal(result.afterRevoke, false);
    assert.equal(result.passwordLockedScoped, false);
});

test('#355 every link, invitation, and grant mutation enforces ceiling, self-promotion guard, and ownership', () => {
    const result = runPhpScenario(`
        $check = static fn($v) => true === $v ? 'allow' : $v->get_error_code();

        // Delegate coreEditor (2) with maxLevel = comment.
        wp_mem_resharing_update_policy(101, 1, array(
            'mode' => 'delegates',
            'delegates' => array(array('userId' => 2, 'maxLevel' => 'comment')),
        ));

        $ownerLink     = array('id' => 'lnk_owner', 'created_by' => 1, 'level' => 'view');
        $ownLink       = array('id' => 'lnk_own', 'created_by' => 2, 'level' => 'comment');
        $ownerInvite   = array('id' => 'inv_owner', 'invited_by' => 1, 'level' => 'view');
        $ownInvite     = array('id' => 'inv_own', 'invited_by' => 2, 'level' => 'view');
        $ownerGrant    = array('id' => 'grt_owner', 'user_id' => 5, 'granted_by' => 1, 'level' => 'view');
        $ownGrant      = array('id' => 'grt_own', 'user_id' => 6, 'granted_by' => 2, 'level' => 'view');

        $allowed = array(
            'createLinkView'      => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_link', array('level' => 'view'))),
            'createLinkComment'   => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_link', array('level' => 'comment'))),
            'revokeOwnLink'       => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_link', array('record' => $ownLink))),
            'createInviteComment' => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_invite', array('level' => 'comment', 'email' => 'guest@example.test'))),
            'revokeOwnInvite'     => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_invite', array('record' => $ownInvite))),
            'createGrantView'     => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_grant', array('level' => 'view', 'target_user_id' => 6))),
            'updateOwnGrant'      => $check(wp_mem_resharing_authorize_mutation(101, 2, 'update_grant', array('level' => 'comment', 'record' => $ownGrant))),
            'revokeOwnGrant'      => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_grant', array('record' => $ownGrant))),
            'ownerRevokesDelLink' => $check(wp_mem_resharing_authorize_mutation(101, 1, 'revoke_link', array('record' => $ownLink))),
        );

        $denied = array(
            'createLinkEdit'      => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_link', array('level' => 'edit'))),
            'createInviteEdit'    => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_invite', array('level' => 'edit', 'email' => 'guest@example.test'))),
            'createGrantEdit'     => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_grant', array('level' => 'edit', 'target_user_id' => 6))),
            'updateGrantEdit'     => $check(wp_mem_resharing_authorize_mutation(101, 2, 'update_grant', array('level' => 'edit', 'record' => $ownGrant))),
            'inviteSelf'          => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_invite', array('level' => 'view', 'email' => 'core-editor@example.test'))),
            'inviteOwner'         => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_invite', array('level' => 'view', 'email' => 'owner@example.test'))),
            'grantSelf'           => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_grant', array('level' => 'view', 'target_user_id' => 2))),
            'grantOwner'          => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_grant', array('level' => 'view', 'target_user_id' => 1))),
            'revokeOwnerLink'     => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_link', array('record' => $ownerLink))),
            'revokeOwnerInvite'   => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_invite', array('record' => $ownerInvite))),
            'overwriteOwnerGrant' => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_grant', array('level' => 'comment', 'target_user_id' => 5, 'record' => $ownerGrant))),
            'updateOwnerGrant'    => $check(wp_mem_resharing_authorize_mutation(101, 2, 'update_grant', array('level' => 'comment', 'record' => $ownerGrant))),
            'revokeOwnerGrant'    => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_grant', array('record' => $ownerGrant))),
        );

        // After withdrawal, every mutation is denied for the former delegate.
        wp_mem_resharing_update_policy(101, 1, array('mode' => 'owner_only'));
        $afterWithdraw = array(
            'createLink'   => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_link', array('level' => 'view'))),
            'revokeLink'   => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_link', array('record' => $ownLink))),
            'createInvite' => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_invite', array('level' => 'view', 'email' => 'guest@example.test'))),
            'revokeInvite' => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_invite', array('record' => $ownInvite))),
            'createGrant'  => $check(wp_mem_resharing_authorize_mutation(101, 2, 'create_grant', array('level' => 'view', 'target_user_id' => 6))),
            'updateGrant'  => $check(wp_mem_resharing_authorize_mutation(101, 2, 'update_grant', array('level' => 'view', 'record' => $ownGrant))),
            'revokeGrant'  => $check(wp_mem_resharing_authorize_mutation(101, 2, 'revoke_grant', array('record' => $ownGrant))),
        );

        echo json_encode(compact('allowed', 'denied', 'afterWithdraw'));
    `);

    for (const [name, status] of Object.entries(result.allowed)) {
        assert.equal(status, 'allow', name);
    }
    assert.equal(result.denied.createLinkEdit, 'wp_mem_resharing_level_exceeded');
    assert.equal(result.denied.createInviteEdit, 'wp_mem_resharing_level_exceeded');
    assert.equal(result.denied.createGrantEdit, 'wp_mem_resharing_level_exceeded');
    assert.equal(result.denied.updateGrantEdit, 'wp_mem_resharing_level_exceeded');
    assert.equal(result.denied.inviteSelf, 'wp_mem_resharing_self_target');
    assert.equal(result.denied.inviteOwner, 'wp_mem_resharing_manager_target');
    assert.equal(result.denied.grantSelf, 'wp_mem_resharing_self_target');
    assert.equal(result.denied.grantOwner, 'wp_mem_resharing_manager_target');
    assert.equal(result.denied.revokeOwnerLink, 'wp_mem_resharing_not_owner');
    assert.equal(result.denied.revokeOwnerInvite, 'wp_mem_resharing_not_owner');
    assert.equal(result.denied.overwriteOwnerGrant, 'wp_mem_resharing_not_owner');
    assert.equal(result.denied.updateOwnerGrant, 'wp_mem_resharing_not_owner');
    assert.equal(result.denied.revokeOwnerGrant, 'wp_mem_resharing_not_owner');

    for (const [name, status] of Object.entries(result.afterWithdraw)) {
        assert.equal(status, 'wp_mem_forbidden', name);
    }
});

test('#355 UI resharing helpers clamp allowed grant levels and surface clear status and limits', () => {
    assert.deepEqual(allowedGrantLevels(null), ['view', 'comment', 'edit']);
    assert.deepEqual(
        allowedGrantOptions({ allowedGrantLevels: ['view', 'comment'] }),
        [
            { value: 'view', label: 'Can view' },
            { value: 'comment', label: 'Can comment' },
        ]
    );
    assert.equal(clampGrantLevel('edit', { allowedGrantLevels: ['view'] }), 'view');
    assert.equal(clampGrantLevel('comment', { allowedGrantLevels: ['view', 'comment'] }), 'comment');
    assert.equal(resharingStatusText({ canShare: false, canManagePolicy: false }), 'Resharing restricted to the page owner');
    assert.equal(
        resharingStatusText({ canShare: true, canManagePolicy: false, maxGrantLevel: 'comment' }),
        'You can share up to Can comment'
    );
    assert.equal(
        resharingStatusText({ canShare: true, canManagePolicy: true, mode: 'editors', editorMaxLevel: 'view' }),
        'Sharing: Page editors (up to Can view)'
    );
    assert.match(
        delegateLimitNotice({ canShare: true, canManagePolicy: false, maxGrantLevel: 'view' }),
        /Can view.*owner or a site administrator/
    );
    assert.equal(delegateLimitNotice({ canShare: true, canManagePolicy: true, maxGrantLevel: 'edit' }), '');
});

test('#355 uses the workspace object resolver for database policies and rejects excluded objects', () => {
    const result = runPhpScenario(`
        function wp_mem_permissions_get_object($id) {
            return $id === 201 ? get_post($id) : null;
        }
        $GLOBALS['__posts'][201] = new WP_Post(array('ID' => 201, 'post_type' => 'wp_mem_db'));
        echo json_encode(array(
            wp_mem_resharing_can_manage_policy(201, 1),
            wp_mem_resharing_can_share(201, 1),
            wp_mem_resharing_can_manage_policy(201, 2),
            wp_mem_resharing_can_share(201, 3),
            wp_mem_resharing_can_manage_policy(101, 1),
        ));
    `);
    assert.deepEqual(result, [true, true, false, false, false]);
});
