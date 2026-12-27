import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    applyNotificationUpdate,
    defaultNotificationPreferences,
    effectiveNotificationPreferences,
    normalizeNotificationPreferences,
    normalizePageOwnerPreferences,
    planDiscussionDelivery,
    setNotificationChannel,
    validateNotificationUpdate,
} from '../src/admin/notifications.mjs';

const notificationsPhp = fileURLToPath(new URL('../includes/notifications.php', import.meta.url));
const sharingPhp = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));

/**
 * Run a self-contained PHP harness exercising the real includes/notifications.php
 * and includes/sharing.php notification functions with lightweight WP stubs.
 */
function runPhpScenario(scenario) {
    const code = `
        define('ABSPATH', dirname($argv[1]) . '/');
        define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
        if (!class_exists('WP_Error')) {
            class WP_Error {
                public $code;
                public $message;
                public $data;
                public function __construct($code = '', $message = '', $data = '') {
                    $this->code = $code;
                    $this->message = $message;
                    $this->data = $data;
                }
                public function get_error_code() { return $this->code; }
                public function get_error_message() { return $this->message; }
                public function get_error_data() { return $this->data; }
            }
        }
        if (!class_exists('WP_Post')) {
            class WP_Post {
                public $ID = 0;
                public $post_type = 'page';
                public $post_status = 'publish';
                public $post_title = '';
                public $post_password = '';
                public $post_author = 1;
                public function __construct($props = []) {
                    foreach ($props as $k => $v) { $this->$k = $v; }
                }
            }
        }
        $GLOBALS['__opts'] = [];
        $GLOBALS['__user_opts'] = [];
        $GLOBALS['__user_opt_globals'] = [];
        $GLOBALS['__users'] = [];
        $GLOBALS['__posts'] = [];
        $GLOBALS['__grants'] = [];
        $GLOBALS['__mails'] = [];
        $GLOBALS['__before_mail'] = [];
        $GLOBALS['__inbox_events'] = [];
        $GLOBALS['__blog_id'] = 1;

        function is_wp_error($thing) { return $thing instanceof WP_Error; }
        function absint($v) { return abs((int) $v); }
        function sanitize_key($k) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $k)); }
        function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
        function sanitize_email($e) { return trim((string) $e); }
        function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
        function esc_url_raw($u) { return (string) $u; }
        function wp_strip_all_tags($s) { return strip_tags((string) $s); }
        function wp_trim_words($text, $num = 55, $more = '…') {
            $words = preg_split('/\\s+/', trim((string) $text));
            if (count($words) <= $num) return implode(' ', $words);
            return implode(' ', array_slice($words, 0, $num)) . $more;
        }
        function wp_specialchars_decode($s) { return html_entity_decode((string) $s, ENT_QUOTES); }
        function __($s) { return $s; }
        function add_action() {}
        class WP_Comment {
            public $comment_post_ID;
            public $comment_type;
            public $comment_parent = 0;
        }
        function get_comment($id) { return $GLOBALS['__comments'][$id] ?? null; }
        function doing_action($name) { return $GLOBALS['__current_action'] === $name; }
        function add_filter() {}
        function apply_filters($tag, $value) { return $value; }
        function do_action($tag, ...$args) {
            if ($tag === 'wp_mem_sharing_before_send_email') { $GLOBALS['__before_mail'][] = $args[0]; }
            if ($tag === 'wp_mem_sharing_inbox_notified') { $GLOBALS['__inbox_events'][] = ['uid' => $args[0], 'item' => $args[1]]; }
        }
        function get_bloginfo($show = '') { return 'Test Site'; }
        function get_current_user_id() { return 1; }
        function get_current_blog_id() { return $GLOBALS['__blog_id']; }
        function wp_mem_entry_workspace_url() { return 'https://workspace.test/'; }
        function get_option($name, $default = false) {
            return array_key_exists($name, $GLOBALS['__opts']) ? $GLOBALS['__opts'][$name] : $default;
        }
        function update_option($name, $value) { $GLOBALS['__opts'][$name] = $value; return true; }
        function get_user_option($name, $user_id = 0) {
            $key = $GLOBALS['__blog_id'] . ':' . $user_id . ':' . $name;
            return array_key_exists($key, $GLOBALS['__user_opts']) ? $GLOBALS['__user_opts'][$key] : false;
        }
        function update_user_option($user_id, $name, $value, $is_global = false) {
            $key = $GLOBALS['__blog_id'] . ':' . $user_id . ':' . $name;
            $GLOBALS['__user_opts'][$key] = $value;
            $GLOBALS['__user_opt_globals'][$key] = $is_global;
            return true;
        }
        function get_userdata($uid) { return $GLOBALS['__users'][(int) $uid] ?? false; }
        function get_post($id) { return $GLOBALS['__posts'][(int) $id] ?? null; }
        function get_post_meta($id, $key = '', $single = false) { return $single ? [] : []; }
        function user_can($uid, $cap, ...$args) {
            $pid = (int) ($args[0] ?? 0);
            $levels = $GLOBALS['__grants'][$pid][$uid] ?? [];
            if ($cap === 'edit_post') return in_array('edit', $levels, true);
            if ($cap === 'read_post') return in_array('read', $levels, true) || in_array('edit', $levels, true);
            return false;
        }
        function wp_mail($to, $subject, $body) {
            $GLOBALS['__mails'][] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            return true;
        }
        require $argv[1];
        require $argv[2];
        $input = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
        foreach ($input['options'] ?? [] as $k => $v) { $GLOBALS['__opts'][$k] = $v; }
        foreach ($input['userOptions'] ?? [] as $entry) {
            $GLOBALS['__blog_id'] = (int) ($entry['blog'] ?? 1);
            update_user_option((int) $entry['user'], $entry['key'], $entry['value'], false);
        }
        $GLOBALS['__blog_id'] = (int) ($input['blogId'] ?? 1);
        foreach ($input['users'] ?? [] as $u) {
            $GLOBALS['__users'][(int) $u['id']] = (object) [
                'ID' => (int) $u['id'],
                'display_name' => $u['name'],
                'user_email' => $u['email'],
            ];
        }
        foreach ($input['posts'] ?? [] as $p) {
            $GLOBALS['__posts'][(int) $p['ID']] = new WP_Post($p);
        }
        $GLOBALS['__grants'] = $input['grants'] ?? [];
        foreach ($input['authorChecks'] ?? [] as $check) {
            $comment = new WP_Comment();
            $comment->comment_post_ID = $check['post'];
            $comment->comment_type = $check['type'];
            $comment->comment_parent = (int) ($check['parent'] ?? 0);
            $GLOBALS['__comments'][81] = $comment;
            $GLOBALS['__current_action'] = $check['hook'];
            $out['authorChecks'][] = wp_mem_sharing_filter_core_notify_post_author($check['enabled'] ?? true, 81);
        }
        $default_blog = $GLOBALS['__blog_id'];
        if (!empty($input['updates'])) {
            foreach ($input['updates'] as $upd) {
                $GLOBALS['__blog_id'] = (int) ($upd['blog'] ?? $default_blog);
                $res = wp_mem_notifications_update_preferences((int) $upd['user'], $upd['patch']);
                $out['updates'][] = is_wp_error($res)
                    ? ['error' => $res->get_error_code(), 'status' => $res->get_error_data()['status'] ?? 0]
                    : $res;
            }
            $GLOBALS['__blog_id'] = $default_blog;
        }
        if (!empty($input['readUsers'])) {
            foreach ($input['readUsers'] as $uid) {
                $out['payloads'][(string) $uid] = wp_mem_notifications_payload((int) $uid);
            }
        }
        if (!empty($input['readSiteUsers'])) {
            foreach ($input['readSiteUsers'] as $entry) {
                $blog = (int) ($entry['blog'] ?? $default_blog);
                $uid = (int) $entry['user'];
                $GLOBALS['__blog_id'] = $blog;
                $out['sitePayloads'][$blog . ':' . $uid] = wp_mem_notifications_payload($uid);
            }
            $GLOBALS['__blog_id'] = $default_blog;
        }
        foreach ($input['events'] ?? [] as $ev) {
            $post = $GLOBALS['__posts'][(int) $ev['pageId']];
            $opts = [];
            if (array_key_exists('isReply', $ev)) { $opts['isReply'] = (bool) $ev['isReply']; }
            if (array_key_exists('pageAuthorId', $ev)) { $opts['pageAuthorId'] = (int) $ev['pageAuthorId']; }
            if (array_key_exists('messageId', $ev)) { $opts['messageId'] = (string) $ev['messageId']; }
            wp_mem_sharing_notify_discussion(
                $post,
                (int) $ev['actorId'],
                (string) ($ev['scope'] ?? 'comment'),
                (string) ($ev['threadId'] ?? 't1'),
                (string) ($ev['eventId'] ?? 'e1'),
                (string) ($ev['content'] ?? ''),
                $ev['mentionedIds'] ?? [],
                $ev['participantIds'] ?? [],
                [],
                $opts
            );
        }
        foreach ($input['invites'] ?? [] as $inv) {
            $out['inviteResults'][] = wp_mem_sharing_dispatch_email(
                (int) $inv['recipientId'],
                (string) $inv['email'],
                (int) $inv['pageId'],
                'invite',
                (string) $inv['subject'],
                (string) $inv['preview'],
                (string) $inv['url'],
                'invite'
            );
        }
        $out['mails'] = $GLOBALS['__mails'];
        $out['inbox'] = [];
        foreach ($GLOBALS['__users'] as $uid => $_u) {
            $items = get_user_option('wp_mem_inbox', $uid);
            $out['inbox'][(string) $uid] = is_array($items) ? $items : [];
        }
        $out['siteScoped'] = $GLOBALS['__user_opt_globals'];
        echo json_encode($out);
    `;
    const raw = execFileSync('php', ['-r', code, notificationsPhp, sharingPhp, JSON.stringify(scenario)], {
        encoding: 'utf8',
    });
    return JSON.parse(raw);
}

test('#69 workspace Notes have a single dispatcher while native comments and other post types keep their mail settings', () => {
    const result = runPhpScenario({
        posts: [{ ID: 201, post_type: 'page' }, { ID: 202, post_type: 'book' }],
        users: [{ id: 1, name: 'Author', email: 'author@example.test' }],
        grants: { 201: { 1: ['read', 'edit'] } },
        authorChecks: [
            { post: 201, type: 'note', hook: 'wp_set_comment_status' },
            { post: 201, type: 'note', hook: 'rest_insert_comment' },
            { post: 201, type: 'comment', hook: 'wp_set_comment_status' },
            { post: 202, type: 'note', hook: 'rest_insert_comment' },
            { post: 202, type: 'note', hook: 'rest_insert_comment', enabled: false },
        ],
    });
    assert.deepEqual(result.authorChecks, [false, false, true, true, false]);
});

test('#351 channel and event matrix, missing defaults, and legacy reply settings resolve accurately', () => {
    assert.deepEqual(defaultNotificationPreferences(), {
        mentions: { inbox: true, email: true },
        replies: { inbox: true, email: true },
    });

    // Site-level legacy reply-email opt-out sets default replies.email to false while preserving mentions.
    assert.deepEqual(defaultNotificationPreferences({ replyEmailsEnabled: false }), {
        mentions: { inbox: true, email: true },
        replies: { inbox: true, email: false },
    });

    // Prior per-user reply opt-out and email opt-out survive missing matrix keys and partial updates.
    const legacyReplyOptOut = normalizeNotificationPreferences(null, {}, { replyEmails: '0' });
    assert.deepEqual(legacyReplyOptOut, {
        mentions: { inbox: true, email: true },
        replies: { inbox: true, email: false },
    });
    const afterPartial = applyNotificationUpdate(legacyReplyOptOut, { mentions: { inbox: false } });
    assert.deepEqual(afterPartial, {
        mentions: { inbox: false, email: true },
        replies: { inbox: true, email: false },
    });

    const legacyEmailOptOut = normalizeNotificationPreferences({ replies: { inbox: false } }, {}, { emailOptIn: false });
    assert.deepEqual(legacyEmailOptOut, {
        mentions: { inbox: true, email: false },
        replies: { inbox: false, email: false },
    });

    // Site-wide email suppression turns off effective email delivery without losing saved user choices.
    const suppressed = effectiveNotificationPreferences(
        { mentions: { inbox: true, email: true }, replies: { inbox: false, email: true } },
        { emailEnabled: false, replyEmailsEnabled: true, emailSuppressed: true }
    );
    assert.deepEqual(suppressed, {
        mentions: { inbox: true, email: false },
        replies: { inbox: false, email: false },
    });

    // UI helper mutates immutably.
    const next = setNotificationChannel(defaultNotificationPreferences(), 'mentions', 'email', false);
    assert.equal(next.mentions.email, false);
    assert.equal(next.replies.email, true);
});

test('#351 invalid preference payloads are rejected strictly in JS and PHP', () => {
    const badInputs = [
        null,
        [],
        {},
        { mentions: {} },
        { mentions: { inbox: 'true' } },
        { replies: { email: 1 } },
        { mentions: { sms: true } },
        { invites: { email: false } },
        { userId: 2, mentions: { inbox: false } },
    ];

    for (const bad of badInputs) {
        assert.equal(validateNotificationUpdate(bad).valid, false, 'JS must reject ' + JSON.stringify(bad));
        assert.throws(() => applyNotificationUpdate(defaultNotificationPreferences(), bad), TypeError);
    }

    const phpRes = runPhpScenario({
        updates: [
            { user: 2, patch: {} },
            { user: 2, patch: { mentions: {} } },
            { user: 2, patch: { mentions: { email: 'false' } } },
            { user: 2, patch: { replies: { inbox: 0 } } },
            { user: 2, patch: { mentions: { push: true } } },
            { user: 2, patch: { userId: 1, mentions: { inbox: false } } },
            { user: 2, patch: { invites: { email: false } } },
        ],
    });
    for (const result of phpRes.updates) {
        assert.equal(result.error, 'wp_mem_invalid_notification_preferences');
        assert.equal(result.status, 400);
    }
});

test('#351 mention and reply overlap honors each enabled channel without dropping or duplicating alerts', () => {
    const users = [
        { id: 1, email: 'admin@example.test' },
        {
            id: 2,
            email: 'opposite-a@example.test',
            preferences: { mentions: { inbox: true, email: false }, replies: { inbox: false, email: true } },
        },
        {
            id: 3,
            email: 'opposite-b@example.test',
            preferences: { mentions: { inbox: false, email: true }, replies: { inbox: true, email: false } },
        },
        {
            id: 4,
            email: 'both-on@example.test',
            preferences: { mentions: { inbox: true, email: true }, replies: { inbox: true, email: true } },
        },
    ];

    // All three recipients qualify for BOTH mention and reply on the same event.
    // Self-notification (actorId = 1 in both mentionedIds and participantIds) must be excluded.
    const planned = planDiscussionDelivery({
        page: { id: 10, status: 'publish', allowedUserIds: [1, 2, 3, 4], editorUserIds: [1] },
        actorId: 1,
        actorName: 'Admin',
        eventId: 'c-42',
        content: 'Check this update',
        mentionedIds: [1, 2, 3, 4, 2],
        participantIds: [1, 2, 3, 4],
        users,
    });

    assert.equal(planned.inbox.length, 3);
    assert.equal(planned.email.length, 3);
    assert.deepEqual(
        planned.inbox.map((item) => [item.recipientId, item.kind]),
        [
            [2, 'mention'],
            [3, 'reply'],
            [4, 'mention'],
        ]
    );
    assert.deepEqual(
        planned.email.map((item) => [item.recipientId, item.kind]),
        [
            [2, 'reply'],
            [3, 'mention'],
            [4, 'mention'],
        ]
    );

    // Deduplication prevents a duplicate inbox entry on replay of the same eventKey.
    const replay = planDiscussionDelivery({
        page: { id: 10, status: 'publish', allowedUserIds: [1, 2], editorUserIds: [1] },
        actorId: 1,
        eventId: 'c-42',
        content: 'Check this update',
        mentionedIds: [2],
        participantIds: [2],
        users,
        deliveredKeys: ['comment:10:c-42:2'],
    });
    assert.equal(replay.inbox.length, 0);
});

test('#351 access loss and private preview redaction are enforced before delivery', () => {
    const users = [
        { id: 1, email: 'admin@example.test' },
        { id: 2, email: 'editor@example.test' },
        { id: 3, email: 'revoked@example.test' },
    ];

    const privateComment = planDiscussionDelivery({
        page: { id: 20, status: 'private', allowedUserIds: [1, 2], editorUserIds: [1, 2] },
        scope: 'comment',
        actorId: 1,
        actorName: 'Admin',
        eventId: 'c-99',
        content: 'TopSecretSalary999',
        mentionedIds: [2, 3],
        participantIds: [3],
        users,
    });
    assert.equal(privateComment.inbox.length, 1);
    assert.equal(privateComment.inbox[0].recipientId, 2);
    assert.equal(privateComment.inbox[0].redacted, true);
    assert.doesNotMatch(privateComment.inbox[0].message, /TopSecretSalary999/);
    assert.equal(privateComment.email.length, 1);
    assert.equal(privateComment.email[0].recipientId, 2);
    assert.equal(privateComment.email[0].preview, 'Open the workspace to view this update.');

    // Private editorial note requires editor access even on a published page.
    const privateNote = planDiscussionDelivery({
        page: { id: 21, status: 'publish', allowedUserIds: [1, 2, 3], editorUserIds: [1, 2] },
        scope: 'note',
        actorId: 1,
        actorName: 'Admin',
        eventId: 'n-1',
        content: 'InternalOnlyBudget777',
        mentionedIds: [2, 3],
        participantIds: [3],
        users,
    });
    assert.deepEqual(privateNote.inbox.map((i) => i.recipientId), [2]);
    assert.deepEqual(privateNote.email.map((e) => e.recipientId), [2]);
    assert.doesNotMatch(privateNote.inbox[0].message, /InternalOnlyBudget777/);
    assert.doesNotMatch(privateNote.email[0].preview, /InternalOnlyBudget777/);
});

test('#351 PHP dispatcher enforces per-user matrix, overlap, site suppression, legacy opt-outs, site scope, and invites', () => {
    const result = runPhpScenario({
        blogId: 3,
        users: [
            { id: 1, name: 'Admin', email: 'admin@example.test' },
            { id: 2, name: 'Reader', email: 'reader@example.test' },
            { id: 3, name: 'Legacy', email: 'legacy@example.test' },
            { id: 4, name: 'Revoked', email: 'revoked@example.test' },
        ],
        posts: [
            { ID: 100, post_status: 'publish', post_title: 'Public Doc', post_author: 1 },
            { ID: 101, post_status: 'private', post_title: 'Private Doc', post_author: 1 },
        ],
        grants: {
            100: { 1: ['read', 'edit'], 2: ['read'], 3: ['read'] },
            101: { 1: ['read', 'edit'], 2: ['read'] },
        },
        userOptions: [
            // Legacy user opted out of reply emails previously on blog 3.
            { blog: 3, user: 3, key: 'wp_mem_sharing_reply_emails', value: '0' },
            // Reader has different choices on blog 2 that must NOT leak into blog 3.
            {
                blog: 2,
                user: 2,
                key: 'wp_mem_notification_preferences',
                value: { mentions: { inbox: false, email: false }, replies: { inbox: false, email: false } },
            },
        ],
        updates: [
            // Reader sets opposite channels on blog 3.
            { user: 2, patch: { mentions: { inbox: true, email: false }, replies: { inbox: false, email: true } } },
            // Legacy updates only mentions.inbox, preserving replies.email = false.
            { user: 3, patch: { mentions: { inbox: false } } },
        ],
        readUsers: [2, 3],
        events: [
            // Event 1: mention-only to reader (user 2) & legacy (user 3) & actor self (1) & revoked (4)
            {
                pageId: 100,
                actorId: 1,
                eventId: 'c-1',
                content: 'Mention body one',
                mentionedIds: [1, 2, 3, 4],
                participantIds: [],
            },
            // Event 2: reply-only to reader (2) & legacy (3)
            {
                pageId: 100,
                actorId: 1,
                eventId: 'c-2',
                content: 'Reply body two',
                mentionedIds: [],
                participantIds: [1, 2, 3, 4],
            },
            // Event 3: overlap (both mention and reply) to reader (2) on private doc -> both channels fire once, redacted!
            {
                pageId: 101,
                actorId: 1,
                eventId: 'c-3',
                content: 'ConfidentialSecretPhrase',
                mentionedIds: [2, 4],
                participantIds: [2, 4],
            },
            // Event 4: duplicate eventId for event 3 -> deduplicated in inbox.
            {
                pageId: 101,
                actorId: 1,
                eventId: 'c-3',
                content: 'ConfidentialSecretPhrase',
                mentionedIds: [2],
                participantIds: [],
            },
        ],
        // Even if reader disables all discussion emails, invitations still deliver.
        invites: [
            {
                recipientId: 2,
                email: 'reader@example.test',
                pageId: 100,
                subject: 'Invited to collaborate',
                preview: 'Admin invited you.',
                url: 'https://workspace.test/?wp_mem_invite=tok',
            },
        ],
    });

    // Persisted as site-scoped (is_global === false).
    assert.equal(result.siteScoped['3:2:wp_mem_notification_preferences'], false);
    assert.equal(result.payloads['2'].siteId, 3);
    assert.deepEqual(result.payloads['2'].preferences, {
        mentions: { inbox: true, email: false },
        replies: { inbox: false, email: true },
    });
    // Legacy opt-out preserved across partial update.
    assert.deepEqual(result.payloads['3'].preferences, {
        mentions: { inbox: false, email: true },
        replies: { inbox: true, email: false },
    });

    // Admin never receives self-notifications.
    assert.equal(result.inbox['1'].length, 0);
    // Revoked user receives nothing.
    assert.equal(result.inbox['4'].length, 0);

    // Reader inbox: Event 1 (mention) + Event 3 (mention, redacted, deduplicated against Event 4). NO Event 2 (reply).
    assert.equal(result.inbox['2'].length, 2);
    assert.equal(result.inbox['2'][0].kind, 'mention');
    assert.match(result.inbox['2'][0].message, /private discussion/);
    assert.doesNotMatch(result.inbox['2'][0].message, /ConfidentialSecretPhrase/);
    assert.equal(result.inbox['2'][1].kind, 'mention');
    assert.match(result.inbox['2'][1].message, /Mention body one/);

    // Reader emails: Event 2 (reply) + Event 3 (reply, redacted) + Invite. NO Event 1 (mention email off).
    const readerMails = result.mails.filter((m) => m.to === 'reader@example.test');
    assert.equal(readerMails.length, 3);
    assert.match(readerMails[0].subject, /New reply/);
    assert.match(readerMails[0].body, /Reply body two/);
    assert.match(readerMails[1].subject, /New reply/);
    assert.match(readerMails[1].body, /Open the workspace to view this update/);
    assert.doesNotMatch(readerMails[1].body, /ConfidentialSecretPhrase/);
    assert.equal(readerMails[2].subject, 'Invited to collaborate');
    assert.equal(result.inviteResults[0], true);

    // Legacy user: Event 1 email only (mentions.inbox=false), Event 2 inbox only (replies.email=false).
    assert.equal(result.inbox['3'].length, 1);
    assert.equal(result.inbox['3'][0].kind, 'reply');
    const legacyMails = result.mails.filter((m) => m.to === 'legacy@example.test');
    assert.equal(legacyMails.length, 1);
    assert.match(legacyMails[0].subject, /mentioned you/);

    // Site-wide email suppression blocks discussion emails while keeping inbox delivery active.
    const suppressed = runPhpScenario({
        options: { wp_mem_sharing_email_enabled: false },
        users: [
            { id: 1, name: 'Admin', email: 'admin@example.test' },
            { id: 2, name: 'Reader', email: 'reader@example.test' },
        ],
        posts: [{ ID: 100, post_status: 'publish', post_title: 'Public Doc', post_author: 1 }],
        grants: { 100: { 1: ['read', 'edit'], 2: ['read'] } },
        readUsers: [2],
        events: [
            {
                pageId: 100,
                actorId: 1,
                eventId: 'c-suppressed',
                content: 'Site email off',
                mentionedIds: [2],
                participantIds: [],
            },
        ],
    });
    assert.equal(suppressed.payloads['2'].site.emailEnabled, false);
    assert.equal(suppressed.payloads['2'].effective.mentions.email, false);
    assert.equal(suppressed.payloads['2'].preferences.mentions.email, true);
    assert.equal(suppressed.inbox['2'].length, 1);
    assert.equal(suppressed.mails.length, 0);
});

test('#351 top-level mention of page author never falls back to reply, while threaded replies and explicit pageOwner resolve independently', () => {
    const users = [
        { id: 1, email: 'admin@example.test' },
        {
            id: 2,
            email: 'author@example.test',
            preferences: { mentions: { inbox: true, email: false }, replies: { inbox: false, email: true } },
            pageOwner: { inbox: true, email: true },
        },
        {
            id: 3,
            email: 'starter@example.test',
            preferences: { mentions: { inbox: true, email: false }, replies: { inbox: false, email: true } },
        },
    ];

    // 1. Top-level comment mentioning page author (id=2): must NOT emit a reply email or page_author fallback.
    const topLevelMention = planDiscussionDelivery({
        page: { id: 50, status: 'publish', allowedUserIds: [1, 2, 3], editorUserIds: [1, 2] },
        scope: 'comment',
        actorId: 1,
        actorName: 'Admin',
        eventId: 'c-top-1',
        content: 'Top-level mention for @author',
        mentionedIds: [2],
        participantIds: [],
        isReply: false,
        pageAuthorId: 2,
        users,
    });
    assert.deepEqual(
        topLevelMention.inbox.map((i) => [i.recipientId, i.kind]),
        [[2, 'mention']]
    );
    assert.equal(topLevelMention.email.length, 0, 'Opted-out top-level mention must not fall back to reply or page_author email');

    // 2. Top-level comment WITHOUT mentioning page author: explicit pageOwner subscription emits page_author.
    const topLevelUnmentioned = planDiscussionDelivery({
        page: { id: 50, status: 'publish', allowedUserIds: [1, 2, 3], editorUserIds: [1, 2] },
        scope: 'comment',
        actorId: 1,
        actorName: 'Admin',
        eventId: 'c-top-2',
        content: 'General comment on author page',
        mentionedIds: [],
        participantIds: [],
        isReply: false,
        pageAuthorId: 2,
        users,
    });
    assert.deepEqual(
        topLevelUnmentioned.inbox.map((i) => [i.recipientId, i.kind]),
        [[2, 'page_author']]
    );
    assert.deepEqual(
        topLevelUnmentioned.email.map((e) => [e.recipientId, e.kind]),
        [[2, 'page_author']]
    );

    // 3. Threaded reply to starter (id=3) on author's (id=2) page mentioning starter:
    // starter qualifies for BOTH mention and reply -> inbox gets mention, email gets reply; author gets page_author.
    const threadedOverlap = planDiscussionDelivery({
        page: { id: 50, status: 'publish', allowedUserIds: [1, 2, 3], editorUserIds: [1, 2] },
        scope: 'comment',
        actorId: 1,
        actorName: 'Admin',
        eventId: 'c-rep-1',
        content: 'Following up with @starter',
        mentionedIds: [3],
        participantIds: [3],
        isReply: true,
        pageAuthorId: 2,
        users,
    });
    assert.deepEqual(
        threadedOverlap.inbox.map((i) => [i.recipientId, i.kind]),
        [
            [3, 'mention'],
            [2, 'page_author'],
        ]
    );
    assert.deepEqual(
        threadedOverlap.email.map((e) => [e.recipientId, e.kind]),
        [
            [3, 'reply'],
            [2, 'page_author'],
        ]
    );

    // 4. PHP dispatcher mirrors exact top-level vs reply classification, explicit pageOwner opt-out,
    // and WordPress Discussion comments_notify / wp_notes_notify switches (#69, #351).
    const phpCheck = runPhpScenario({
        users: [
            { id: 1, name: 'Admin', email: 'admin@example.test' },
            { id: 2, name: 'Author', email: 'author@example.test' },
            { id: 3, name: 'Starter', email: 'starter@example.test' },
        ],
        posts: [{ ID: 200, post_status: 'private', post_title: 'Private Spec', post_author: 2 }],
        grants: { 200: { 1: ['read', 'edit'], 2: ['read', 'edit'], 3: ['read', 'edit'] } },
        updates: [
            {
                user: 2,
                patch: {
                    mentions: { inbox: true, email: false },
                    replies: { inbox: false, email: true },
                    pageOwner: { inbox: true, email: true },
                },
            },
        ],
        readUsers: [2],
        events: [
            // Top-level comment mentioning page author -> 1 mention in inbox, 0 emails.
            {
                pageId: 200,
                scope: 'comment',
                actorId: 1,
                threadId: 'comment-10',
                eventId: 'c-10',
                messageId: '10',
                content: 'SecretTopLevelMention',
                mentionedIds: [2],
                participantIds: [],
                isReply: false,
                pageAuthorId: 2,
            },
            // Threaded private note reply where Starter started the note on Author's page (no mention).
            {
                pageId: 200,
                scope: 'note',
                actorId: 1,
                threadId: 'note_abc',
                eventId: 'nr-1',
                messageId: 'rep_1',
                content: 'SecretNoteReplyBody',
                mentionedIds: [],
                participantIds: [3],
                isReply: true,
                pageAuthorId: 2,
            },
        ],
    });

    assert.equal(phpCheck.payloads['2'].pageOwner.email, true);
    const authorMails = phpCheck.mails.filter((m) => m.to === 'author@example.test');
    const starterMails = phpCheck.mails.filter((m) => m.to === 'starter@example.test');
    assert.equal(authorMails.length, 1, 'Author gets only the unmentioned private note page_author email, never the opted-out top-level mention');
    assert.match(authorMails[0].subject, /New note/);
    assert.doesNotMatch(authorMails[0].subject, /New reply/);
    assert.doesNotMatch(authorMails[0].body, /SecretNoteReplyBody/);
    assert.match(authorMails[0].body, /wp_mem_scope=note&wp_mem_thread=note_abc&wp_mem_message=rep_1#\/read\/200/);

    assert.equal(starterMails.length, 1, 'Thread starter receives redacted reply email without re-mention');
    assert.match(starterMails[0].subject, /New reply/);
    assert.doesNotMatch(starterMails[0].body, /SecretNoteReplyBody/);
    assert.match(starterMails[0].body, /wp_mem_scope=note&wp_mem_thread=note_abc&wp_mem_message=rep_1#\/read\/200/);

    // Disabling WordPress core comments_notify blocks comment emails while allowing notes and invitations (#69).
    const coreDiscussionGate = runPhpScenario({
        options: { comments_notify: '', wp_notes_notify: '1' },
        users: [
            { id: 1, name: 'Admin', email: 'admin@example.test' },
            { id: 2, name: 'Editor', email: 'editor@example.test' },
        ],
        posts: [{ ID: 201, post_status: 'publish', post_title: 'Open Doc', post_author: 1 }],
        grants: { 201: { 1: ['read', 'edit'], 2: ['read', 'edit'] } },
        readUsers: [2],
        events: [
            {
                pageId: 201,
                scope: 'comment',
                actorId: 1,
                threadId: 'comment-21',
                eventId: 'c-21',
                content: 'Comment blocked by comments_notify',
                mentionedIds: [2],
                participantIds: [],
                isReply: false,
            },
            {
                pageId: 201,
                scope: 'note',
                actorId: 1,
                threadId: 'note_21',
                eventId: 'n-21',
                content: 'Note still allowed by wp_notes_notify',
                mentionedIds: [2],
                participantIds: [],
                isReply: false,
            },
        ],
        invites: [
            {
                recipientId: 2,
                email: 'editor@example.test',
                pageId: 201,
                subject: 'Invite unaffected by Discussion switches',
                preview: 'Invited.',
                url: 'https://workspace.test/?wp_mem_invite=tok2',
            },
        ],
    });
    assert.equal(coreDiscussionGate.payloads['2'].site.commentsNotify, false);
    assert.equal(coreDiscussionGate.payloads['2'].site.notesNotify, true);
    assert.equal(coreDiscussionGate.inbox['2'].length, 2, 'Inbox alerts continue even when core Discussion email switch is off');
    assert.equal(coreDiscussionGate.mails.length, 2, 'Comment email blocked; note email and invitation still delivered');
    assert.match(coreDiscussionGate.mails[0].subject, /mentioned you/);
    assert.match(coreDiscussionGate.mails[0].body, /wp_mem_scope=note&wp_mem_thread=note_21#\/read\/201/);
    assert.equal(coreDiscussionGate.mails[1].subject, 'Invite unaffected by Discussion switches');
});

test('#351 (#419) 0.0.9 saved reply channels inherit into pageOwner across partial saves, explicit overrides, fresh accounts, two sites, and revocation', () => {
    const combinations = [
        { inbox: false, email: false },
        { inbox: false, email: true },
        { inbox: true, email: false },
        { inbox: true, email: true },
    ];

    // 1. JS normalization, partial pageOwner updates, explicit overrides, fresh defaults, and delivery planning.
    assert.deepEqual(normalizePageOwnerPreferences(null), { inbox: true, email: true });
    assert.deepEqual(normalizePageOwnerPreferences(undefined), { inbox: true, email: true });

    for (const replies of combinations) {
        const legacy009 = {
            mentions: { inbox: false, email: false },
            replies: { ...replies },
        };
        assert.deepEqual(normalizePageOwnerPreferences(legacy009), replies);

        for (const status of ['publish', 'private']) {
            const planned = planDiscussionDelivery({
                page: { id: 419, status, allowedUserIds: [1, 2], editorUserIds: [1, 2] },
                scope: 'comment',
                actorId: 1,
                actorName: 'Admin',
                eventId: `c-${status}-${replies.inbox ? 1 : 0}${replies.email ? 1 : 0}`,
                content: 'PrivateSecret419Body',
                mentionedIds: [],
                participantIds: [],
                isReply: false,
                pageAuthorId: 2,
                users: [
                    { id: 1, email: 'admin@example.test' },
                    { id: 2, email: 'author@example.test', preferences: legacy009 },
                ],
            });
            assert.equal(planned.inbox.length, replies.inbox ? 1 : 0);
            assert.equal(planned.email.length, replies.email ? 1 : 0);
            if (replies.inbox) assert.equal(planned.inbox[0].kind, 'page_author');
            if (replies.email) {
                assert.equal(planned.email[0].kind, 'page_author');
                if (status === 'private') {
                    assert.doesNotMatch(planned.email[0].preview, /PrivateSecret419Body/);
                }
            }
        }
    }

    // Per-channel inheritance when pageOwner only overrides one channel, plus explicit full override.
    assert.deepEqual(
        normalizePageOwnerPreferences({
            mentions: { inbox: false, email: false },
            replies: { inbox: false, email: false },
            pageOwner: { email: true },
        }),
        { inbox: false, email: true }
    );
    assert.deepEqual(
        normalizePageOwnerPreferences({
            mentions: { inbox: false, email: false },
            replies: { inbox: false, email: false },
            pageOwner: { inbox: true, email: true },
        }),
        { inbox: true, email: true }
    );
    assert.deepEqual(
        applyNotificationUpdate(
            { mentions: { inbox: false, email: false }, replies: { inbox: false, email: true } },
            { pageOwner: { email: false } }
        ),
        {
            mentions: { inbox: false, email: false },
            replies: { inbox: false, email: true },
            pageOwner: { inbox: false, email: false },
        }
    );

    // 2. PHP replay of all four 0.0.9 combinations across two sites, published & private pages, and partial saves.
    for (const replies of combinations) {
        const legacy009 = {
            mentions: { inbox: false, email: false },
            replies: { ...replies },
        };
        const oppositeSite2 = {
            mentions: { inbox: true, email: true },
            replies: { inbox: !replies.inbox, email: !replies.email },
        };

        // A) Read & deliver before any new save.
        const beforeSave = runPhpScenario({
            blogId: 1,
            users: [
                { id: 1, name: 'Admin', email: 'admin@example.test' },
                { id: 2, name: 'Author', email: 'author@example.test' },
                { id: 3, name: 'Fresh', email: 'fresh@example.test' },
            ],
            posts: [
                { ID: 4191, post_status: 'publish', post_title: 'Public 419', post_author: 2 },
                { ID: 4192, post_status: 'private', post_title: 'Private 419', post_author: 2 },
            ],
            grants: {
                4191: { 1: ['read', 'edit'], 2: ['read', 'edit'], 3: ['read'] },
                4192: { 1: ['read', 'edit'], 2: ['read', 'edit'] },
            },
            userOptions: [
                { blog: 1, user: 2, key: 'wp_mem_notification_preferences', value: legacy009 },
                { blog: 2, user: 2, key: 'wp_mem_notification_preferences', value: oppositeSite2 },
            ],
            readSiteUsers: [
                { blog: 1, user: 2 },
                { blog: 2, user: 2 },
                { blog: 1, user: 3 },
            ],
            authorChecks: [{ post: 4191, type: 'comment', hook: 'comment_post', parent: 0 }],
            events: [
                {
                    pageId: 4191,
                    scope: 'comment',
                    actorId: 1,
                    threadId: 'comment-4191',
                    eventId: 'c-4191',
                    content: 'PublicOwnerComment419',
                    mentionedIds: [],
                    participantIds: [],
                    isReply: false,
                    pageAuthorId: 2,
                },
                {
                    pageId: 4192,
                    scope: 'comment',
                    actorId: 1,
                    threadId: 'comment-4192',
                    eventId: 'c-4192',
                    content: 'PrivateOwnerSecret419',
                    mentionedIds: [],
                    participantIds: [],
                    isReply: false,
                    pageAuthorId: 2,
                },
            ],
        });

        assert.equal(beforeSave.sitePayloads['1:2'].pageOwner.inbox, replies.inbox);
        assert.equal(beforeSave.sitePayloads['1:2'].pageOwner.email, replies.email);
        assert.equal(beforeSave.sitePayloads['2:2'].pageOwner.inbox, !replies.inbox);
        assert.equal(beforeSave.sitePayloads['2:2'].pageOwner.email, !replies.email);
        assert.equal(beforeSave.sitePayloads['1:3'].pageOwner.inbox, true);
        assert.equal(beforeSave.sitePayloads['1:3'].pageOwner.email, true);
        assert.equal(beforeSave.authorChecks[0], replies.email);

        assert.equal(beforeSave.inbox['2'].length, replies.inbox ? 2 : 0);
        const authorMails = beforeSave.mails.filter((m) => m.to === 'author@example.test');
        assert.equal(authorMails.length, replies.email ? 2 : 0);
        if (replies.email) {
            assert.match(authorMails[0].body, /PublicOwnerComment419/);
            assert.doesNotMatch(authorMails[1].body, /PrivateOwnerSecret419/);
        }

        // B) Unrelated partial update on Site 1 persists inherited pageOwner without leaking to Site 2.
        const afterUnrelated = runPhpScenario({
            blogId: 1,
            users: [
                { id: 1, name: 'Admin', email: 'admin@example.test' },
                { id: 2, name: 'Author', email: 'author@example.test' },
            ],
            posts: [{ ID: 4193, post_status: 'publish', post_title: 'After Partial 419', post_author: 2 }],
            grants: { 4193: { 1: ['read', 'edit'], 2: ['read', 'edit'] } },
            userOptions: [
                { blog: 1, user: 2, key: 'wp_mem_notification_preferences', value: legacy009 },
                { blog: 2, user: 2, key: 'wp_mem_notification_preferences', value: oppositeSite2 },
            ],
            updates: [{ blog: 1, user: 2, patch: { mentions: { inbox: true } } }],
            readSiteUsers: [
                { blog: 1, user: 2 },
                { blog: 2, user: 2 },
            ],
            events: [
                {
                    pageId: 4193,
                    scope: 'comment',
                    actorId: 1,
                    threadId: 'comment-4193',
                    eventId: 'c-4193',
                    content: 'PostPartialComment419',
                    mentionedIds: [],
                    participantIds: [],
                    isReply: false,
                    pageAuthorId: 2,
                },
            ],
        });

        assert.equal(afterUnrelated.siteScoped['1:2:wp_mem_notification_preferences'], false);
        assert.equal(afterUnrelated.sitePayloads['1:2'].preferences.mentions.inbox, true);
        assert.equal(afterUnrelated.sitePayloads['1:2'].pageOwner.inbox, replies.inbox);
        assert.equal(afterUnrelated.sitePayloads['1:2'].pageOwner.email, replies.email);
        assert.equal(afterUnrelated.sitePayloads['2:2'].pageOwner.inbox, !replies.inbox);
        assert.equal(afterUnrelated.sitePayloads['2:2'].pageOwner.email, !replies.email);
        assert.equal(afterUnrelated.inbox['2'].length, replies.inbox ? 1 : 0);
        assert.equal(
            afterUnrelated.mails.filter((m) => m.to === 'author@example.test').length,
            replies.email ? 1 : 0
        );
    }

    // 3. Re-enabling replies on a 0.0.9 opt-out never silently turns pageOwner on;
    //    explicit per-channel and full overrides win; fresh accounts keep defaults across sites and site switches.
    const edgeCases = runPhpScenario({
        blogId: 1,
        options: { wp_mem_sharing_reply_emails: '0' },
        users: [
            { id: 1, name: 'Admin', email: 'admin@example.test' },
            { id: 2, name: 'OptOutReplies', email: 'optout@example.test' },
            { id: 3, name: 'PartialOverride', email: 'partial@example.test' },
            { id: 4, name: 'ExplicitWin', email: 'explicit@example.test' },
            { id: 5, name: 'FreshAccount', email: 'fresh5@example.test' },
            { id: 6, name: 'RevokedAuthor', email: 'revoked6@example.test' },
        ],
        posts: [
            { ID: 4201, post_status: 'private', post_title: 'Revoked Private 419', post_author: 6 },
            { ID: 4202, post_status: 'publish', post_title: 'Overlap 419', post_author: 3 },
        ],
        grants: {
            // User 6 has NO grant on private page 4201 (revoked access).
            4201: { 1: ['read', 'edit'] },
            4202: { 1: ['read', 'edit'], 3: ['read', 'edit'] },
        },
        userOptions: [
            // User 2: 0.0.9 option with both reply channels disabled.
            {
                blog: 1,
                user: 2,
                key: 'wp_mem_notification_preferences',
                value: { mentions: { inbox: false, email: false }, replies: { inbox: false, email: false } },
            },
            // User 3: 0.0.9 option with mentions inbox-only, replies email-only; will explicitly override only pageOwner.inbox.
            {
                blog: 1,
                user: 3,
                key: 'wp_mem_notification_preferences',
                value: { mentions: { inbox: true, email: false }, replies: { inbox: false, email: true } },
            },
            // User 4: stored partial pageOwner (only email=true) over replies={false, false}.
            {
                blog: 1,
                user: 4,
                key: 'wp_mem_notification_preferences',
                value: {
                    mentions: { inbox: false, email: false },
                    replies: { inbox: false, email: false },
                    pageOwner: { email: true },
                },
            },
            // User 6: explicitly enabled pageOwner, but revoked from private page 4201.
            {
                blog: 1,
                user: 6,
                key: 'wp_mem_notification_preferences',
                value: {
                    mentions: { inbox: true, email: true },
                    replies: { inbox: true, email: true },
                    pageOwner: { inbox: true, email: true },
                },
            },
        ],
        updates: [
            // Re-enabling replies on user 2 must NOT silently turn on inherited pageOwner opt-outs.
            { blog: 1, user: 2, patch: { replies: { inbox: true, email: true } } },
            // User 3 updates only pageOwner.inbox -> keeps inherited pageOwner.email=true.
            { blog: 1, user: 3, patch: { pageOwner: { inbox: true } } },
            // Fresh user 5 saves replies=false on a site with replyEmailsEnabled=false -> keeps fresh pageOwner defaults.
            { blog: 1, user: 5, patch: { replies: { inbox: false, email: false } } },
        ],
        readSiteUsers: [
            { blog: 1, user: 2 },
            { blog: 2, user: 2 },
            { blog: 1, user: 3 },
            { blog: 1, user: 4 },
            { blog: 1, user: 5 },
        ],
        events: [
            // Revoked author receives nothing on private page even with pageOwner enabled.
            {
                pageId: 4201,
                scope: 'comment',
                actorId: 1,
                threadId: 'comment-revoked-419',
                eventId: 'c-revoked-419',
                content: 'RevokedAuthorSecret419',
                mentionedIds: [6],
                participantIds: [6],
                isReply: true,
                pageAuthorId: 6,
            },
            // User 3 has mentions={inbox:true,email:false}, replies={inbox:false,email:true} (site replyEmails=0),
            // pageOwner={inbox:true,email:true}. Real top-level mention produces 1 mention inbox and 0 emails.
            {
                pageId: 4202,
                scope: 'comment',
                actorId: 1,
                threadId: 'comment-top-419',
                eventId: 'c-top-419',
                content: 'TopMentionNoFallback419',
                mentionedIds: [3],
                participantIds: [],
                isReply: false,
                pageAuthorId: 3,
            },
        ],
    });

    assert.equal(edgeCases.sitePayloads['1:2'].preferences.replies.inbox, true);
    assert.equal(edgeCases.sitePayloads['1:2'].preferences.replies.email, true);
    assert.equal(edgeCases.sitePayloads['1:2'].pageOwner.inbox, false);
    assert.equal(edgeCases.sitePayloads['1:2'].pageOwner.email, false);
    // Blog 2 for user 2 remains a fresh account.
    assert.equal(edgeCases.sitePayloads['2:2'].pageOwner.inbox, true);
    assert.equal(edgeCases.sitePayloads['2:2'].pageOwner.email, true);
    // User 3 explicit pageOwner.inbox=true kept inherited pageOwner.email=true.
    assert.equal(edgeCases.sitePayloads['1:3'].pageOwner.inbox, true);
    assert.equal(edgeCases.sitePayloads['1:3'].pageOwner.email, true);
    // User 4 partial stored pageOwner inherited missing inbox=false while keeping explicit email=true.
    assert.equal(edgeCases.sitePayloads['1:4'].pageOwner.inbox, false);
    assert.equal(edgeCases.sitePayloads['1:4'].pageOwner.email, true);
    // Fresh user 5 kept fresh pageOwner defaults despite saving replies=false on a replyEmails=0 site.
    assert.equal(edgeCases.sitePayloads['1:5'].pageOwner.inbox, true);
    assert.equal(edgeCases.sitePayloads['1:5'].pageOwner.email, true);
    // Revoked user 6 received zero inbox alerts and zero emails.
    assert.equal(edgeCases.inbox['6'].length, 0);
    assert.equal(edgeCases.mails.filter((m) => m.to === 'revoked6@example.test').length, 0);
    // User 3 top-level mention delivered 1 mention inbox and 0 emails (no pageOwner/reply fallback).
    assert.equal(edgeCases.inbox['3'].length, 1);
    assert.equal(edgeCases.inbox['3'][0].kind, 'mention');
    assert.equal(edgeCases.mails.filter((m) => m.to === 'partial@example.test').length, 0);
});

test('#419 changing replies after upgrade leaves the inherited page-owner channels unchanged', () => {
    const current = { replies: { inbox: false, email: false } };
    const next = applyNotificationUpdate(current, { replies: { email: true } });
    assert.deepEqual(next.replies, { inbox: false, email: true });
    assert.deepEqual(normalizePageOwnerPreferences(next), current.replies);
    const fresh = applyNotificationUpdate({}, { replies: { inbox: false } });
    assert.deepEqual(normalizePageOwnerPreferences(fresh), { email: true, inbox: true });
});
