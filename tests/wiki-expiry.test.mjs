import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    filterWikiItemsByStatus,
    wikiExpiryLabel,
    wikiExpirySummary,
    wikiInitialExpiryInput,
    wikiReviewPayload,
} from '../src/admin/wiki-expiry.mjs';

const ROOT = fileURLToPath(new URL('..', import.meta.url));

function runPhpScenario(body) {
    const script = `
define('ABSPATH', ${JSON.stringify(ROOT + '/')});
define('WP_MEM_DIR', ${JSON.stringify(ROOT + '/')});
define('WP_MEM_URL', 'https://workspace.example.test/wp-content/plugins/wp-mem/');

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code = '', $message = '', $data = []) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error($thing) { return $thing instanceof WP_Error; }
function __($text) { return $text; }
function absint($v) { return abs((int) $v); }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $k)); }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_textarea_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_email($v) { return trim((string) $v); }
function is_email($v) { return (bool) filter_var($v, FILTER_VALIDATE_EMAIL); }
function wp_strip_all_tags($v) { return strip_tags((string) $v); }
function esc_url_raw($v) { return (string) $v; }
function home_url($p = '') { return 'https://workspace.example.test' . $p; }
function wp_mem_entry_workspace_url() { return 'https://workspace.example.test/wp-admin/admin.php?page=wp-mem'; }
function wp_generate_uuid4() {
    global $__uuid_seq;
    $__uuid_seq = ($__uuid_seq ?? 0) + 1;
    return sprintf('00000000-0000-4000-8000-%012d', $__uuid_seq);
}

class WP_Post {
    public $ID;
    public $post_type = 'page';
    public $post_status = 'publish';
    public $post_title = '';
    public $post_content = '';
    public $post_author = 1;
    public $post_parent = 0;
    public $post_password = '';
    public $menu_order = 0;
    public function __construct($props = []) {
        foreach ($props as $k => $v) { $this->$k = $v; }
    }
}

class WP_User {
    public $ID;
    public $display_name;
    public $user_email;
    public function __construct($id, $name, $email) {
        $this->ID = (int) $id;
        $this->display_name = $name;
        $this->user_email = $email;
    }
}

$__now = 1780000000;
$__tz = 'UTC';
$__options = [
    'date_format' => 'Y-m-d',
    'time_format' => 'H:i',
    'wp_mem_sharing_email_enabled' => true,
    'wp_mem_sharing_reply_emails' => true,
    'comments_notify' => true,
    'wp_notes_notify' => true,
];
$__posts = [];
$__post_meta = [];
$__users = [];
$__user_options = [];
$__user_caps = [];
$__current_user_id = 1;
$__cron = [];
$__mails = [];
$__hooks = [];

class WP_Mem_Lock_Mock_Wpdb {
    public $options = 'wp_options';
    public $postmeta = 'wp_postmeta';
    public function prepare($sql, ...$args) {
        return ['sql' => $sql, 'args' => $args];
    }
    public function get_var($q) {
        global $__options;
        $name = $q['args'][0];
        return array_key_exists($name, $__options) ? (string) $__options[$name] : null;
    }
    public function query($q) {
        global $__options;
        $sql = $q['sql'];
        $args = $q['args'];
        if (str_starts_with($sql, 'INSERT IGNORE')) {
            [$name, $value] = $args;
            if (array_key_exists($name, $__options)) {
                return 0;
            }
            $__options[$name] = (string) $value;
            return 1;
        }
        if (str_starts_with($sql, 'UPDATE')) {
            [$next, $name, $expected] = $args;
            if (($__options[$name] ?? null) === $expected) {
                $__options[$name] = (string) $next;
                return 1;
            }
            return 0;
        }
        if (str_starts_with($sql, 'DELETE')) {
            $name = $args[0];
            if (isset($args[1])) {
                if (($__options[$name] ?? null) === $args[1]) {
                    unset($__options[$name]);
                    return 1;
                }
                return 0;
            }
            if (array_key_exists($name, $__options)) {
                unset($__options[$name]);
                return 1;
            }
            return 0;
        }
        return 0;
    }
}
$wpdb = new WP_Mem_Lock_Mock_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

function add_action($tag, $fn, $prio = 10, $args = 1) {
    global $__hooks;
    $__hooks[$tag][] = $fn;
}
function add_filter($tag, $fn, $prio = 10, $args = 1) {
    global $__hooks;
    $__hooks[$tag][] = $fn;
}
function apply_filters($tag, $value, ...$args) {
    global $__hooks;
    if (!empty($__hooks[$tag])) {
        foreach ($__hooks[$tag] as $fn) {
            $value = $fn($value, ...$args);
        }
    }
    return $value;
}
function do_action($tag, ...$args) {
    global $__hooks;
    if (!empty($__hooks[$tag])) {
        foreach ($__hooks[$tag] as $fn) {
            $fn(...$args);
        }
    }
}

function wp_timezone_string() { global $__tz; return $__tz; }
function wp_timezone() { global $__tz; return new DateTimeZone($__tz ?: 'UTC'); }
function wp_date($format, $ts = null, $tz = null) {
    $dt = new DateTimeImmutable('@' . ($ts ?? time()));
    return $dt->setTimezone($tz ?: wp_timezone())->format($format);
}
function get_option($key, $default = false) {
    global $__options;
    return array_key_exists($key, $__options) ? $__options[$key] : $default;
}
function add_option($key, $val, $deprecated = '', $autoload = 'yes') {
    global $__options;
    if (array_key_exists($key, $__options)) {
        return false;
    }
    $__options[$key] = $val;
    return true;
}
function update_option($key, $val) { global $__options; $__options[$key] = $val; return true; }
function delete_option($key) { global $__options; unset($__options[$key]); return true; }
function wp_is_post_revision($id) { return false; }
function wp_unslash($value) { return $value; }
function wp_verify_nonce($nonce, $action) { return $nonce === 'valid' && $action === 'wp_mem_wiki_meta_box'; }
function delete_transient($key) { return true; }
function set_transient($key, $value, $ttl) { return true; }
function get_current_blog_id() { return 1; }
function get_current_user_id() { global $__current_user_id; return $__current_user_id; }
function get_userdata($id) { global $__users; return $__users[(int) $id] ?? false; }
function get_post($id) {
    global $__posts;
    if ($id instanceof WP_Post) return $id;
    return $__posts[(int) $id] ?? null;
}
function get_posts($args = []) {
    global $__posts;
    $statuses = (array) ($args['post_status'] ?? ['publish']);
    $out = [];
    foreach ($__posts as $p) {
        if ($p->post_type === ($args['post_type'] ?? 'page') && in_array($p->post_status, $statuses, true)) {
            $out[] = $p;
        }
    }
    return $out;
}
function get_the_title($post) { return $post instanceof WP_Post ? $post->post_title : ''; }
function get_permalink($post) { return 'https://workspace.example.test/?page_id=' . ($post instanceof WP_Post ? $post->ID : (int) $post); }
function get_edit_post_link($id) { return 'https://workspace.example.test/wp-admin/post.php?post=' . (int) $id . '&action=edit'; }
function metadata_exists($type, $id, $key) {
    global $__post_meta;
    return $type === 'post' && array_key_exists($key, $__post_meta[(int) $id] ?? []);
}
function get_post_meta($id, $key, $single = false) {
    global $__post_meta;
    $val = $__post_meta[(int) $id][$key] ?? null;
    if ($single) return null === $val ? '' : $val;
    return null === $val ? [] : [$val];
}
function add_post_meta($id, $key, $value, $unique = false) {
    global $__post_meta;
    if ($unique && array_key_exists($key, $__post_meta[(int) $id] ?? [])) {
        return false;
    }
    $__post_meta[(int) $id][$key] = $value;
    return 1;
}
function update_post_meta($id, $key, $value) {
    global $__post_meta;
    $__post_meta[(int) $id][$key] = $value;
    do_action('updated_post_meta', 1, (int) $id, $key, $value);
    return true;
}
function delete_post_meta($id, $key) {
    global $__post_meta;
    unset($__post_meta[(int) $id][$key]);
    do_action('deleted_post_meta', [1], (int) $id, $key, '');
    return true;
}
function get_user_option($key, $user_id) {
    global $__user_options;
    return array_key_exists($key, $__user_options[(int) $user_id] ?? []) ? $__user_options[(int) $user_id][$key] : false;
}
function update_user_option($user_id, $key, $value, $global = false) {
    global $__user_options;
    $__user_options[(int) $user_id][$key] = $value;
    return true;
}
function user_can($user_id, $cap, ...$args) {
    global $__user_caps, $__posts;
    $caps = $__user_caps[(int) $user_id] ?? [];
    if (isset($caps[$cap])) {
        return is_callable($caps[$cap]) ? (bool) $caps[$cap](...$args) : (bool) $caps[$cap];
    }
    if ($cap === 'read_post' && !empty($args[0])) {
        $p = $__posts[(int) $args[0]] ?? null;
        if (!$p) return false;
        if ($p->post_status === 'publish') return !empty($caps['read']);
        if ($p->post_status === 'private') return !empty($caps['read_private_pages']) || ((int) $p->post_author === (int) $user_id && !empty($caps['read']));
    }
    return false;
}
function wp_schedule_single_event($ts, $hook, $args = []) {
    global $__cron;
    $key = md5(serialize($args));
    $__cron[(int) $ts][$hook][$key] = ['schedule' => false, 'args' => $args];
    return true;
}
function _get_cron_array() { global $__cron; return $__cron; }
function wp_unschedule_event($ts, $hook, $args = []) {
    global $__cron;
    $key = md5(serialize($args));
    unset($__cron[(int) $ts][$hook][$key]);
    if (empty($__cron[(int) $ts][$hook])) unset($__cron[(int) $ts][$hook]);
    if (empty($__cron[(int) $ts])) unset($__cron[(int) $ts]);
    return true;
}
function wp_mail($to, $subject, $body) {
    global $__mails;
    $__mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    return true;
}

if ( ! defined( 'WP_MEM_DOCUMENT_TYPES' ) ) {
    define( 'WP_MEM_DOCUMENT_TYPES', array( 'page', 'post', 'wp_mem_record' ) );
}
require_once ABSPATH . 'includes/permissions.php';
require_once ABSPATH . 'includes/notifications.php';
require_once ABSPATH . 'includes/sharing-live.php';
require_once ABSPATH . 'includes/wiki-expiry.php';
require_once ABSPATH . 'includes/features/38.php';

add_filter('wp_mem_wiki_expiry_now', function () {
    global $__now;
    return $__now;
});

${body}
`;
    const out = execFileSync('php', ['-r', script], { encoding: 'utf8' });
    return JSON.parse(out);
}

test('#38 (#499) pure JS wiki-expiry helpers format site-timezone deadlines, labels, initial inputs, and status filters', () => {
    assert.equal(wikiExpiryLabel('Security Policy', 'America/New_York'), 'Verification expiry for Security Policy (America/New_York)');
    assert.equal(wikiExpiryLabel('', ''), 'Verification expiry for (Untitled) (UTC)');

    assert.equal(
        wikiExpirySummary({
            reviewStatus: 'verified',
            reviewExpired: false,
            reviewExpiresAtLocal: '2026-09-01 10:00 (America/New_York)',
        }),
        'Expires 2026-09-01 10:00 (America/New_York)',
    );
    assert.equal(wikiExpirySummary({ reviewStatus: 'verified', reviewExpired: false, reviewExpiresAtLocal: null }), 'No expiry');
    assert.equal(
        wikiExpirySummary({
            reviewStatus: 'needs_review',
            reviewExpired: true,
            reviewExpiresAtLocal: '2026-09-01 10:00 (America/New_York)',
        }),
        'Verification expired 2026-09-01 10:00 (America/New_York)',
    );
    assert.equal(wikiExpirySummary({ reviewStatus: 'needs_review', reviewExpired: false }), '');
    assert.equal(wikiExpirySummary({ reviewStatus: null }), '');

    assert.equal(
        wikiInitialExpiryInput({ reviewExpired: false, reviewExpiresAtInput: '2026-09-01T10:00' }),
        '2026-09-01T10:00',
    );
    assert.equal(
        wikiInitialExpiryInput({ reviewExpired: true, reviewExpiresAtInput: '2026-09-01T10:00' }),
        '',
    );

    const rows = [
        { id: 1, reviewStatus: 'verified' },
        { id: 2, reviewStatus: 'needs_review' },
        { id: 3, reviewStatus: null },
    ];
    assert.deepEqual(filterWikiItemsByStatus(rows, 'all').map((r) => r.id), [1, 2, 3]);
    assert.deepEqual(filterWikiItemsByStatus(rows, 'verified').map((r) => r.id), [1]);
    assert.deepEqual(filterWikiItemsByStatus(rows, 'needs_review').map((r) => r.id), [2]);
    assert.deepEqual(filterWikiItemsByStatus(rows, 'unreviewed').map((r) => r.id), [3]);
});

test('#38 (#499) review actions preserve notes and precise deadlines until a reviewer changes them', () => {
    const item = {
        reviewNote: 'Check the backup schedule',
        reviewExpiresAt: '2026-09-10T18:00:25Z',
        reviewExpiresAtInput: '2026-09-10T14:00',
    };
    assert.deepEqual(wikiReviewPayload(item, 'verified'), {
        status: 'verified', note: item.reviewNote, expires_at: item.reviewExpiresAt,
    });
    assert.deepEqual(wikiReviewPayload(item, 'verified', { note: '', expiresAt: item.reviewExpiresAtInput }), {
        status: 'verified', note: '', expires_at: item.reviewExpiresAt,
    });
    assert.equal(wikiReviewPayload(item, 'verified', { expiresAt: '' }).expires_at, '');
    assert.equal(wikiReviewPayload({ ...item, reviewExpired: true }, 'verified').expires_at, '');
    assert.equal(wikiReviewPayload(item, 'verified', { expiresAt: '2027-01-02T11:00' }).expires_at, '2027-01-02T11:00');
    assert.deepEqual(wikiReviewPayload(item, 'needs_review'), { status: 'needs_review', note: item.reviewNote });
});

test('#38 (#499) note-only metabox saves retain the exact deadline through its final minute', () => {
    const result = runPhpScenario(`
        $__tz = 'America/New_York';
        $__now = strtotime('2026-11-01T04:00:00Z');
        $__users[1] = new WP_User(1, 'Reviewer', 'reviewer@example.test');
        $__user_caps[1] = ['read' => true, 'edit_post' => true];
        $__posts[11] = new WP_Post(['ID' => 11, 'post_title' => 'Guide']);
        // The second 01:30 after the clocks go back is a different instant from the first.
        WP_Mem_Feature_38_Wiki::set_review_status(11, 'verified', 'Original', 1, null, '2026-11-01T06:30:45Z');
        $save = static function ($note, $value) use (&$__posts) {
            $current = WP_Mem_Feature_38_Wiki::get_page_review_context($__posts[11], 1);
            $_POST = [
                'wp_mem_wiki_meta_box_nonce' => 'valid',
                'wp_mem_wiki_initial_status' => 'verified',
                'wp_mem_wiki_review_status' => 'verified',
                'wp_mem_wiki_initial_note' => $current['reviewNote'],
                'wp_mem_wiki_review_note' => $note,
                'wp_mem_wiki_initial_expires_at' => $current['reviewExpiresAtInput'],
                'wp_mem_wiki_review_expires_at' => $value,
            ];
            WP_Mem_Feature_38_Wiki::save_meta_box(11, $__posts[11]);
            $after = WP_Mem_Feature_38_Wiki::get_page_review_context($__posts[11], 1);
            return [$after['reviewNote'], $after['reviewExpiresAt'], array_keys(_get_cron_array())];
        };
        $before = $save('First edit', '2026-11-01T01:30');
        $__now = strtotime('2026-11-01T06:30:44Z');
        $last = $save('Last second', '2026-11-01T01:30');
        $changed = $save('Later', '2026-11-01T02:05');
        $cleared = $save('No expiry', '');
        echo json_encode(compact('before', 'last', 'changed', 'cleared'));
    `);
    const exact = '2026-11-01T06:30:45Z';
    assert.deepEqual(result.before, ['First edit', exact, [Date.parse(exact) / 1000]]);
    assert.deepEqual(result.last, ['Last second', exact, [Date.parse(exact) / 1000]]);
    assert.deepEqual(result.changed, ['Later', '2026-11-01T07:05:00Z', [Date.parse('2026-11-01T07:05:00Z') / 1000]]);
    assert.deepEqual(result.cleared, ['No expiry', null, []]);
});

test('#38 (#499) saving a section without a review decision preserves an expired verification', () => {
    const result = runPhpScenario(`
        $__now = strtotime('2026-07-01T10:00:00Z');
        $__users[1] = new WP_User(1, 'Reviewer', 'reviewer@example.test');
        $__user_caps[1] = ['read' => true, 'edit_post' => true];
        $__posts[10] = new WP_Post(['ID' => 10, 'post_title' => 'Handbook']);
        $__posts[11] = new WP_Post(['ID' => 11, 'post_parent' => 10, 'post_title' => 'Guide']);
        update_option(WP_Mem_Feature_38_Wiki::OPTION_ROOT_PAGE_ID, 10);
        WP_Mem_Feature_38_Wiki::set_review_status(11, 'verified', 'Last human review', 1, 'guide', '2026-07-02');
        $__now = strtotime('2026-07-03T10:00:00Z');
        $_POST = [
            'wp_mem_wiki_meta_box_nonce' => 'valid',
            'wp_mem_wiki_category' => 'policy',
            'wp_mem_wiki_original_category' => 'guide',
            'wp_mem_wiki_section_home' => 10,
        ];
        WP_Mem_Feature_38_Wiki::save_meta_box(11, $__posts[11]);
        echo json_encode(WP_Mem_Feature_38_Wiki::get_page_review_context($__posts[11], 1));
    `);
    assert.equal(result.section, 'policies');
    assert.equal(result.reviewStatus, 'needs_review');
    assert.equal(result.reviewExpired, true);
    assert.equal(result.reviewNote, 'Last human review');
});

test('#38 (#499) controlled clock evaluates effective review status before, at, and after expiry across site timezones without mutating ownership or human review', () => {
    const res = runPhpScenario(`
        $__tz = 'America/New_York';
        // 2026-06-01 10:00:00 America/New_York (EDT = UTC-4) => 2026-06-01T14:00:00Z
        $__now = strtotime('2026-06-01T14:00:00Z');
        $__users[1] = new WP_User(1, 'Reviewer Carol', 'carol@example.test');
        $__users[10] = new WP_User(10, 'Author Alice', 'alice@example.test');
        $__user_caps[1] = ['read' => true, 'edit_post' => true, 'read_private_pages' => true];
        $__user_caps[10] = ['read' => true];

        $__posts[100] = new WP_Post(['ID' => 100, 'post_title' => 'Team Wiki', 'post_author' => 1]);
        $__posts[101] = new WP_Post(['ID' => 101, 'post_title' => 'Runbook', 'post_author' => 10, 'post_parent' => 100]);
        $__posts[102] = new WP_Post(['ID' => 102, 'post_title' => 'Legacy Indefinite', 'post_author' => 10, 'post_parent' => 100]);
        update_option(WP_Mem_Feature_38_Wiki::OPTION_ROOT_PAGE_ID, 100);
        update_post_meta(101, '_wp_mem_wiki_category', 'guide');
        update_post_meta(102, '_wp_mem_wiki_category', 'policy');

        // Existing verification with no expiry stays indefinite.
        update_post_meta(102, '_wp_mem_wiki_review_status', 'verified');
        update_post_meta(102, '_wp_mem_wiki_reviewed_by', 1);
        update_post_meta(102, '_wp_mem_wiki_reviewed_at', '2026-01-01T00:00:00Z');

        // Site-local deadline: 2026-06-01T12:00 in America/New_York => 2026-06-01T16:00:00Z
        $verified = WP_Mem_Feature_38_Wiki::set_review_status(101, 'verified', 'Checked steps', 1, 'guide', '2026-06-01T12:00');
        $expires_ts = strtotime('2026-06-01T16:00:00Z');

        // Before expiry (1 second prior)
        $__now = $expires_ts - 1;
        $before_index = WP_Mem_Feature_38_Wiki::build_index(100, 1);
        $before_ctx = WP_Mem_Feature_38_Wiki::get_page_review_context($__posts[101], 10);

        // Exact boundary (at expiry) without running cron
        $__now = $expires_ts;
        $at_index = WP_Mem_Feature_38_Wiki::build_index(100, 1);
        $at_ctx = WP_Mem_Feature_38_Wiki::get_page_review_context($__posts[101], 10);

        // Well after expiry (late cron, +2 hours) and +1 year for indefinite page
        $__now = $expires_ts + 7200;
        $after_index = WP_Mem_Feature_38_Wiki::build_index(100, 1);
        $after_ctx = WP_Mem_Feature_38_Wiki::get_page_review_context($__posts[101], 10);
        $indefinite_after = WP_Mem_Feature_38_Wiki::get_page_review_context($__posts[102], 10);

        echo json_encode([
            'verified' => $verified,
            'beforeIndex' => $before_index,
            'beforeCtx' => $before_ctx,
            'atIndex' => $at_index,
            'atCtx' => $at_ctx,
            'afterIndex' => $after_index,
            'afterCtx' => $after_ctx,
            'indefiniteAfter' => $indefinite_after,
            'postAuthor' => $__posts[101]->post_author,
            'postStatus' => $__posts[101]->post_status,
            'mailCount' => count($__mails),
        ]);
    `);

    assert.equal(res.verified.reviewStatus, 'verified');
    assert.equal(res.verified.reviewExpiresAt, '2026-06-01T16:00:00Z');
    assert.equal(res.verified.reviewExpiresAtLocal, '2026-06-01 12:00 (America/New_York)');
    assert.equal(res.verified.reviewExpiresAtInput, '2026-06-01T12:00');
    assert.equal(res.verified.siteTimezone, 'America/New_York');

    assert.deepEqual(res.beforeIndex.countsByStatus, { verified: 2, needs_review: 0 });
    assert.equal(res.beforeCtx.reviewStatus, 'verified');
    assert.equal(res.beforeCtx.reviewExpired, false);

    assert.deepEqual(res.atIndex.countsByStatus, { verified: 1, needs_review: 1 }, 'At expiry (exact boundary, no cron run): immediately Needs review, last human review preserved.');
    assert.equal(res.atCtx.reviewStatus, 'needs_review');
    assert.equal(res.atCtx.reviewStatusLabel, 'Needs review');
    assert.equal(res.atCtx.reviewExpired, true);
    assert.equal(res.atCtx.reviewStatusReason, 'expired');
    assert.equal(res.atCtx.reviewedByName, 'Reviewer Carol');
    assert.equal(res.atCtx.reviewNote, 'Checked steps');

    assert.deepEqual(res.afterIndex.countsByStatus, { verified: 1, needs_review: 1 }, 'After expiry (late cron): still Needs review; legacy indefinite page stays Verified; ownership/status untouched; reads never send mail.');
    assert.equal(res.afterCtx.reviewStatus, 'needs_review');
    assert.equal(res.indefiniteAfter.reviewStatus, 'verified');
    assert.equal(res.indefiniteAfter.reviewExpiresAt, null);
    assert.equal(res.postAuthor, 10);
    assert.equal(res.postStatus, 'publish');
    assert.equal(res.mailCount, 0);
});

test('#38 (#499) rejects invalid, past, current-second, needs_review-with-expiry, and unauthorized writes without disturbing current verification', () => {
    const res = runPhpScenario(`
        $__tz = 'America/New_York';
        $__now = strtotime('2026-06-01T14:00:00Z');
        $__users[1] = new WP_User(1, 'Editor One', 'editor@example.test');
        $__users[2] = new WP_User(2, 'Reader Two', 'reader@example.test');
        $__user_caps[1] = ['read' => true, 'edit_post' => true];
        $__user_caps[2] = ['read' => true, 'edit_post' => false];
        $__posts[201] = new WP_Post(['ID' => 201, 'post_title' => 'Policy', 'post_author' => 1]);

        $initial = WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Initial OK', 1, 'policy', '2026-06-10T09:00:00Z');
        $initial_token = get_post_meta(201, WP_MEM_WIKI_META_REVIEW_TOKEN, true);

        $cases = [
            'springGap' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Bad', 1, null, '2027-03-14T02:30'),
            'feb30' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Bad', 1, null, '2026-02-30'),
            'garbage' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Bad', 1, null, 'next-tuesday'),
            'nonString' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Bad', 1, null, 12345),
            'past' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Past', 1, null, '2026-06-01T13:59:59Z'),
            'exactNow' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Now', 1, null, '2026-06-01T14:00:00Z'),
            'needsWithExpiry' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'needs_review', 'Note', 1, null, '2026-06-12T00:00:00Z'),
            'unauthorized' => WP_Mem_Feature_38_Wiki::set_review_status(201, 'verified', 'Sneaky', 2, null, '2026-06-20T00:00:00Z'),
        ];

        $errors = [];
        foreach ($cases as $name => $out) {
            $errors[$name] = is_wp_error($out)
                ? ['code' => $out->get_error_code(), 'status' => $out->get_error_data()['status'] ?? null]
                : ['unexpected' => $out];
        }

        $after = WP_Mem_Feature_38_Wiki::format_page_entry($__posts[201], ['Policy'], 1);
        $after_token = get_post_meta(201, WP_MEM_WIKI_META_REVIEW_TOKEN, true);

        echo json_encode([
            'errors' => $errors,
            'initial' => $initial,
            'after' => $after,
            'tokenUnchanged' => $initial_token === $after_token,
        ]);
    `);

    assert.equal(res.errors.springGap.status, 400);
    assert.equal(res.errors.feb30.status, 400);
    assert.equal(res.errors.garbage.status, 400);
    assert.equal(res.errors.nonString.status, 400);
    assert.equal(res.errors.past.status, 400);
    assert.equal(res.errors.past.code, 'past_expiry');
    assert.equal(res.errors.exactNow.status, 400);
    assert.equal(res.errors.exactNow.code, 'past_expiry');
    assert.equal(res.errors.needsWithExpiry.status, 400);
    assert.equal(res.errors.unauthorized.status, 403);

    assert.equal(res.after.reviewStatus, 'verified');
    assert.equal(res.after.reviewNote, 'Initial OK');
    assert.equal(res.after.reviewExpiresAt, '2026-06-10T09:00:00Z');
    assert.equal(res.tokenUnchanged, true);
});

test('#38 (#499) cron resolves credited post_author at delivery, deduplicates late/repeated jobs, respects #351 opt-outs and access, resolves on renewal, and ignores obsolete work', () => {
    const res = runPhpScenario(`
        $__tz = 'Europe/Rome';
        $__now = strtotime('2026-06-01T10:00:00Z');
        $__users[10] = new WP_User(10, 'Alice Author', 'alice@example.test');
        $__users[20] = new WP_User(20, 'Bob Reassigned', 'bob@example.test');
        $__users[30] = new WP_User(30, 'Carol Reviewer', 'carol@example.test');
        $__user_caps[10] = ['read' => true, 'edit_post' => true];
        $__user_caps[20] = ['read' => true, 'edit_post' => true];
        $__user_caps[30] = ['read' => true, 'edit_post' => true, 'read_private_pages' => true];

        // Page 301: Alice authors, Carol verifies with expiry, then reassigned to Bob before expiry.
        $__posts[301] = new WP_Post(['ID' => 301, 'post_title' => 'Deploy Checklist', 'post_author' => 10]);
        WP_Mem_Feature_38_Wiki::set_review_status(301, 'verified', 'v1', 30, 'guide', '2026-06-02T10:00:00Z');
        $token_v1 = get_post_meta(301, WP_MEM_WIKI_META_REVIEW_TOKEN, true);

        // Early cron firing before expiry must be ignored.
        $early = wp_mem_wiki_expiry_handle_cron(301, $token_v1);

        // Explicit reassignment to Bob before delivery.
        $__posts[301]->post_author = 20;

        // Advance clock past expiry (late cron execution) and fire twice.
        $__now = strtotime('2026-06-02T13:30:00Z');
        $first_run = wp_mem_wiki_expiry_handle_cron(301, $token_v1);
        $second_run = wp_mem_wiki_expiry_handle_cron(301, $token_v1);

        $alice_inbox_after_v1 = get_user_option('wp_mem_inbox', 10);
        $bob_inbox_after_v1 = get_user_option('wp_mem_inbox', 20);
        $mails_after_v1 = $__mails;

        // Re-verify replaces deadline and resolves Bob's outstanding reminder.
        WP_Mem_Feature_38_Wiki::set_review_status(301, 'verified', 'v2 renewed', 30, 'guide', '2026-06-10T10:00:00Z');
        $token_v2 = get_post_meta(301, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $bob_inbox_after_renew = get_user_option('wp_mem_inbox', 20);
        // Firing old v1 token after renewal is ignored.
        $stale_token_run = wp_mem_wiki_expiry_handle_cron(301, $token_v1);

        // Page 302: pageOwner opt-outs (#351) — Bob disables email, keeps inbox.
        wp_mem_notifications_update_preferences(20, ['pageOwner' => ['inbox' => true, 'email' => false]]);
        $__posts[302] = new WP_Post(['ID' => 302, 'post_title' => 'Opt-Out Policy', 'post_author' => 20]);
        WP_Mem_Feature_38_Wiki::set_review_status(302, 'verified', 'check', 30, 'policy', '2026-06-03T10:00:00Z');
        $tok302 = get_post_meta(302, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $__now = strtotime('2026-06-03T10:00:00Z');
        $optout_run = wp_mem_wiki_expiry_handle_cron(302, $tok302);

        // Page 303: private page email must not reveal title; access revoked at delivery sends nothing.
        wp_mem_notifications_update_preferences(10, ['pageOwner' => ['inbox' => true, 'email' => true]]);
        $__posts[303] = new WP_Post(['ID' => 303, 'post_title' => 'Top Secret Merger', 'post_author' => 10, 'post_status' => 'private']);
        WP_Mem_Feature_38_Wiki::set_review_status(303, 'verified', 'priv', 30, 'decision', '2026-06-04T10:00:00Z');
        $tok303 = get_post_meta(303, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $__now = strtotime('2026-06-04T10:00:00Z');
        $priv_mail_before = count($__mails);
        $priv_run = wp_mem_wiki_expiry_handle_cron(303, $tok303);
        $priv_mail = $__mails[$priv_mail_before] ?? null;

        // Page 304: access revoked before delivery -> access_denied, 0 inbox, 0 email.
        $__users[40] = new WP_User(40, 'Revoked User', 'revoked@example.test');
        $__user_caps[40] = ['read' => false];
        $__posts[304] = new WP_Post(['ID' => 304, 'post_title' => 'Revoked Page', 'post_author' => 40, 'post_status' => 'private']);
        WP_Mem_Feature_38_Wiki::set_review_status(304, 'verified', 'ok', 30, 'guide', '2026-06-05T10:00:00Z');
        $tok304 = get_post_meta(304, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $__now = strtotime('2026-06-05T10:00:00Z');
        $revoked_run = wp_mem_wiki_expiry_handle_cron(304, $tok304);

        // Page 305: external #495-style status flip to needs_review makes cron obsolete.
        $__posts[305] = new WP_Post(['ID' => 305, 'post_title' => 'Edited Page', 'post_author' => 10]);
        WP_Mem_Feature_38_Wiki::set_review_status(305, 'verified', 'ok', 30, 'guide', '2026-06-06T10:00:00Z');
        $tok305 = get_post_meta(305, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        update_post_meta(305, '_wp_mem_wiki_review_status', 'needs_review');
        $__now = strtotime('2026-06-06T10:00:00Z');
        $edited_obsolete = wp_mem_wiki_expiry_handle_cron(305, $tok305);

        // Page 306: trashed page makes cron obsolete.
        $__posts[306] = new WP_Post(['ID' => 306, 'post_title' => 'Trashed Page', 'post_author' => 10]);
        WP_Mem_Feature_38_Wiki::set_review_status(306, 'verified', 'ok', 30, 'guide', '2026-06-07T10:00:00Z');
        $tok306 = get_post_meta(306, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $__posts[306]->post_status = 'trash';
        wp_mem_wiki_expiry_on_status_transition('trash', 'publish', $__posts[306]);
        $__now = strtotime('2026-06-07T10:00:00Z');
        $trashed_obsolete = wp_mem_wiki_expiry_handle_cron(306, $tok306);

        // Page 307: site workspace email switch off suppresses email while keeping inbox.
        $__options['wp_mem_sharing_email_enabled'] = false;
        $__posts[307] = new WP_Post(['ID' => 307, 'post_title' => 'Site Email Off', 'post_author' => 10]);
        WP_Mem_Feature_38_Wiki::set_review_status(307, 'verified', 'ok', 30, 'guide', '2026-06-08T10:00:00Z');
        $tok307 = get_post_meta(307, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $__now = strtotime('2026-06-08T10:00:00Z');
        $site_email_off_run = wp_mem_wiki_expiry_handle_cron(307, $tok307);

        echo json_encode([
            'early' => $early,
            'firstRun' => $first_run,
            'secondRun' => $second_run,
            'aliceInboxV1' => $alice_inbox_after_v1,
            'bobInboxV1' => $bob_inbox_after_v1,
            'mailsV1' => $mails_after_v1,
            'bobInboxAfterRenew' => $bob_inbox_after_renew,
            'staleTokenRun' => $stale_token_run,
            'tokenChanged' => $token_v1 !== $token_v2,
            'optoutRun' => $optout_run,
            'privRun' => $priv_run,
            'privMail' => $priv_mail,
            'revokedRun' => $revoked_run,
            'editedObsolete' => $edited_obsolete,
            'trashedObsolete' => $trashed_obsolete,
            'siteEmailOffRun' => $site_email_off_run,
        ]);
    `);

    assert.equal(res.early.status, 'not_due');
    assert.equal(res.firstRun.status, 'delivered');
    assert.equal(res.firstRun.ownerId, 20);
    assert.equal(res.firstRun.inboxSent, true);
    assert.equal(res.firstRun.emailSent, true);
    assert.equal(res.secondRun.status, 'duplicate');
    assert.equal(res.secondRun.inboxSent, false);
    assert.equal(res.secondRun.emailSent, false);

    assert.equal(res.aliceInboxV1, false, 'Previous owner Alice must receive no inbox reminder');
    assert.equal(res.bobInboxV1.length, 1);
    assert.equal(res.bobInboxV1[0].kind, 'verification_expired');
    assert.match(res.bobInboxV1[0].message, /Europe\/Rome/);
    assert.equal(res.mailsV1.length, 1);
    assert.equal(res.mailsV1[0].to, 'bob@example.test');
    assert.match(res.mailsV1[0].subject, /Deploy Checklist/);

    assert.equal(res.tokenChanged, true);
    assert.equal(res.bobInboxAfterRenew.length, 0, 'Re-verifying must resolve Bob’s outstanding reminder');
    assert.equal(res.staleTokenRun.status, 'obsolete_token');

    assert.equal(res.optoutRun.inboxSent, true);
    assert.equal(res.optoutRun.emailSent, false);

    assert.equal(res.privRun.emailSent, true);
    assert.doesNotMatch(res.privMail.subject, /Top Secret Merger/);
    assert.doesNotMatch(res.privMail.body, /Top Secret Merger/);

    assert.equal(res.revokedRun.status, 'access_denied');
    assert.equal(res.revokedRun.inboxSent, false);
    assert.equal(res.revokedRun.emailSent, false);

    assert.equal(res.editedObsolete.status, 'obsolete_status');
    assert.equal(res.trashedObsolete.status, 'obsolete_post');

    assert.equal(res.siteEmailOffRun.inboxSent, true);
    assert.equal(res.siteEmailOffRun.emailSent, false);
});

test('#38 (#499) atomic DB claim allows one winner across interleaved overlapping jobs and keeps obsolete jobs from interfering with renewal', () => {
    const res = runPhpScenario(`
        $__tz = 'UTC';
        $__now = strtotime('2026-06-01T10:00:00Z');
        $__users[10] = new WP_User(10, 'Alice Owner', 'alice@example.test');
        $__users[30] = new WP_User(30, 'Carol Reviewer', 'carol@example.test');
        $__user_caps[10] = ['read' => true, 'edit_post' => true];
        $__user_caps[30] = ['read' => true, 'edit_post' => true];

        $__posts[401] = new WP_Post(['ID' => 401, 'post_title' => 'Interleaved Policy', 'post_author' => 10]);
        WP_Mem_Feature_38_Wiki::set_review_status(401, 'verified', 'v1', 30, 'policy', '2026-06-02T10:00:00Z');
        $tok_v1 = get_post_meta(401, WP_MEM_WIKI_META_REVIEW_TOKEN, true);

        // Interleave a second overlapping execution right inside the postmeta write hook.
        $__now = strtotime('2026-06-02T10:00:00Z');
        $nested_result = null;
        $interleaved = false;
        add_action('updated_post_meta', function ($mid, $pid, $key) use (&$nested_result, &$interleaved, $tok_v1) {
            if (!$interleaved && $pid === 401 && $key === WP_MEM_WIKI_META_REMINDER_SENT_TOKEN) {
                $interleaved = true;
                $nested_result = wp_mem_wiki_expiry_handle_cron(401, $tok_v1);
            }
        }, 10, 3);

        $first_result = wp_mem_wiki_expiry_handle_cron(401, $tok_v1);
        $alice_inbox = get_user_option('wp_mem_inbox', 10);
        $mails_after_race = $__mails;

        // Renew page 401 with v2, fire stale v1 token (must not interfere), then fire v2 at its deadline.
        WP_Mem_Feature_38_Wiki::set_review_status(401, 'verified', 'v2', 30, 'policy', '2026-06-05T10:00:00Z');
        $tok_v2 = get_post_meta(401, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $stale_after_renew = wp_mem_wiki_expiry_handle_cron(401, $tok_v1);

        $__now = strtotime('2026-06-05T10:00:00Z');
        $v2_result = wp_mem_wiki_expiry_handle_cron(401, $tok_v2);
        $alice_inbox_v2 = get_user_option('wp_mem_inbox', 10);

        echo json_encode([
            'firstResult' => $first_result,
            'nestedResult' => $nested_result,
            'inboxCountAfterRace' => is_array($alice_inbox) ? count($alice_inbox) : 0,
            'mailCountAfterRace' => count($mails_after_race),
            'staleAfterRenew' => $stale_after_renew,
            'v2Result' => $v2_result,
            'inboxCountAfterV2' => is_array($alice_inbox_v2) ? count($alice_inbox_v2) : 0,
            'totalMails' => count($__mails),
        ]);
    `);

    assert.equal(res.firstResult.status, 'delivered');
    assert.equal(res.nestedResult.status, 'duplicate');
    assert.equal(res.inboxCountAfterRace, 1);
    assert.equal(res.mailCountAfterRace, 1);
    assert.equal(res.staleAfterRenew.status, 'obsolete_token');
    assert.equal(res.v2Result.status, 'delivered');
    assert.equal(res.inboxCountAfterV2, 1);
    assert.equal(res.totalMails, 2);
});

test('#38 (#495) counts changed bytes in a saved field, including short, empty and markup-only edits', () => {
    const result = runPhpScenario(`
        require_once ABSPATH . 'includes/wiki-changes.php';
        $base = str_repeat('a', 100);
        echo json_encode([
            'same' => wp_mem_wiki_exceeds_threshold('a', 'a', 0),
            'addition' => wp_mem_wiki_exceeds_threshold($base, $base . 'abcde', 5),
            'deletion' => wp_mem_wiki_exceeds_threshold($base, substr($base, 6), 5),
            'middle' => wp_mem_wiki_exceeds_threshold('abcde', 'abXcde', 20),
            'replacement' => wp_mem_wiki_exceeds_threshold($base, 'X' . substr($base, 2) . 'Y', 2),
            'more' => wp_mem_wiki_exceeds_threshold($base, 'X' . substr($base, 3) . 'YZ', 2),
            'empty' => wp_mem_wiki_exceeds_threshold('', 'A', 100),
            'short' => wp_mem_wiki_exceeds_threshold('x', 'y', 99),
            'block' => wp_mem_wiki_exceeds_threshold('<!-- wp:image {"id":1} /-->', '<!-- wp:image {"id":2} /-->', 0),
            'media' => wp_mem_wiki_exceeds_threshold('<img src="a">', '<img src="b">', 0),
        ]);
    `);
    assert.deepEqual(result, {
        same: false, addition: false, deletion: true, middle: false, replacement: false,
        more: true, empty: true, short: true, block: true, media: true,
    });
    assert.equal(wikiExpirySummary({ reviewStatusReason: 'content_changed' }), 'Page changed since verification.');
});

function runPageChangeScenario(body) {
    return runPhpScenario(`
        require_once ABSPATH . 'includes/wiki-changes.php';
        function wp_save_post_revision($id) {
            global $__posts, $revisions;
            $rev = clone $__posts[$id];
            $rev->post_type = 'revision';
            $rev->post_parent = $id;
            $rev->ID = count($revisions) + 100;
            $revisions[$rev->ID] = $rev;
        }
        function wp_get_post_revisions($id) { global $revisions; return array_reverse($revisions); }
        function wp_get_post_revision($id) { global $revisions; return $revisions[$id] ?? null; }
        function wp_is_post_autosave($post) { return false; }
        $revisions = [];
        $__users[1] = new WP_User(1, 'Reviewer', 'reviewer@example.test');
        $__user_caps[1] = ['read' => true, 'edit_post' => true];
        $__posts[11] = new WP_Post(['ID' => 11, 'post_title' => 'Draft', 'post_status' => 'draft']);
        $edit = static function ($fields) {
            global $__posts;
            $before = $__posts[11];
            $__posts[11] = clone $before;
            foreach ($fields as $key => $value) $__posts[11]->$key = $value;
            wp_mem_wiki_check_page_change(11, $__posts[11], $before);
            return wp_mem_wiki_expiry_get_page_state(11)['effectiveStatus'];
        };
        $verify = static function () {
            WP_Mem_Feature_38_Wiki::set_review_status(11, 'verified', 'Last human note', 1);
        };
        $base = str_repeat('x', 100);
        ${body}
    `);
}

test('#38 (#495) only explicit verification resets cumulative changes and an absent baseline fails closed', () => {
    const result = runPageChangeScenario(`
        $unreviewed = $edit(['post_content' => $base]);
        $verify();
        $revision = clone $revisions[100];
        $revision->post_content = 'Autosave';
        wp_mem_wiki_check_page_change(100, $revision, $revisions[100]);
        $meta = $edit(['post_parent' => 7, 'post_author' => 2]);
        $default = $edit(['post_title' => 'Guide']);
        $verify();
        update_option('wp_mem_verification_change_threshold', 5);
        // A competing save leaves a newer revision before the baseline is recorded.
        $snapshot = clone $__posts[11];
        $__posts[11]->post_content = $base . '12345';
        wp_mem_wiki_record_baseline($snapshot, 'verified');
        wp_mem_wiki_confirm_verification($snapshot);
        $five = wp_mem_wiki_expiry_get_page_state(11)['effectiveStatus'];
        $six = $edit(['post_content' => $base . '123456']);
        $revert = $edit(['post_content' => $base]);
        $verify();
        $revisions = [];
        $noop = $edit(['post_content' => $base]);
        $pruned = $edit(['post_content' => $base . '1']);
        echo json_encode(compact('unreviewed', 'meta', 'default', 'five', 'six', 'revert', 'noop', 'pruned'));
    `);
    assert.deepEqual(result, {
        unreviewed: null, meta: 'verified', default: 'needs_review', five: 'verified',
        six: 'needs_review', revert: 'needs_review', noop: 'verified', pruned: 'needs_review',
    });
});

test('#38 (#495) a title edit during manual Needs review cannot supply an automatic reason', () => {
    const result = runPageChangeScenario(`
        $verify();
        add_action('deleted_post_meta', static function ($metaIds, $id, $key) use ($edit) {
            if ($id === 11 && $key === '_wp_mem_verified_revision') {
                $edit(['post_title' => 'Updated guide']);
            }
        }, 20, 3);
        $review = WP_Mem_Feature_38_Wiki::set_review_status(11, 'needs_review', 'Check the dates', 1);
        echo json_encode([
            'title' => $__posts[11]->post_title,
            'status' => $review['reviewStatus'],
            'reason' => $review['reviewStatusReason'],
            'note' => $review['reviewNote'],
            'reviewer' => $review['reviewedBy'],
        ]);
    `);
    assert.deepEqual(result, {
        title: 'Updated guide', status: 'needs_review', reason: null, note: 'Check the dates', reviewer: 1,
    });
});

test('#38 (#495) a competing verification cannot split a manual review from its note and cleanup', () => {
    const result = runPageChangeScenario(`
        $__users[2] = new WP_User(2, 'Second reviewer', 'second@example.test');
        $__user_caps[2] = $__user_caps[1];
        $verify();
        $due = gmdate('Y-m-d\\TH:i:s\\Z', $__now + 3600);
        $other = null;
        add_action('updated_post_meta', static function ($metaId, $id, $key, $value) use (&$other, $due) {
            if ($id === 11 && $key === '_wp_mem_wiki_review_status' && $value === 'needs_review') {
                $other = WP_Mem_Feature_38_Wiki::set_review_status(11, 'verified', 'Second opinion', 2, null, $due);
            }
        }, 20, 4);
        $first = WP_Mem_Feature_38_Wiki::set_review_status(11, 'needs_review', 'Check the dates', 1);
        $baseline = get_post_meta(11, '_wp_mem_verified_revision', true);
        $retry = WP_Mem_Feature_38_Wiki::set_review_status(11, 'verified', 'Second opinion', 2, null, $due);
        echo json_encode([
            'conflict' => is_wp_error($other) ? $other->get_error_data()['status'] : 0,
            'first' => [$first['reviewStatus'], $first['reviewNote'], $first['reviewedBy'], (bool) $baseline, $first['reviewExpiresAt']],
            'retry' => [$retry['reviewStatus'], $retry['reviewNote'], $retry['reviewedBy'], (bool) get_post_meta(11, '_wp_mem_verified_revision', true), $retry['reviewExpiresAt'] === $due],
        ]);
    `);
    assert.deepEqual(result, {
        conflict: 409,
        first: ['needs_review', 'Check the dates', 1, false, null],
        retry: ['verified', 'Second opinion', 2, true, true],
    });
});

test('#38 (#495) reviews of other pages stay independent and a throwing hook releases the claim', () => {
    const result = runPageChangeScenario(`
        $__posts[12] = new WP_Post(['ID' => 12, 'post_title' => 'Handbook', 'post_status' => 'draft']);
        $interrupted = false;
        $other = null;
        add_action('wp_mem_wiki_review_status_updated', static function ($id) use (&$interrupted, &$other) {
            if ($id === 11 && !$interrupted) {
                $interrupted = true;
                $other = WP_Mem_Feature_38_Wiki::set_review_status(12, 'verified', 'Independent', 1);
                throw new RuntimeException('Interrupted');
            }
        });
        try {
            $verify();
        } catch (RuntimeException $error) {
            $message = $error->getMessage();
        }
        $retry = WP_Mem_Feature_38_Wiki::set_review_status(11, 'needs_review', 'Retry', 1);
        echo json_encode([$message, $other['reviewNote'], $retry['reviewNote']]);
    `);
    assert.deepEqual(result, ['Interrupted', 'Independent', 'Retry']);
});

test('#38 (#495) an edit during re-verification uses the new baseline and preserves the new deadline', () => {
    const result = runPageChangeScenario(`
        update_option('wp_mem_verification_change_threshold', 5);
        $edit(['post_content' => $base]);
        $verify();
        $edit(['post_content' => $base . '12345']);
        wp_save_post_revision(11);
        // One byte against the renewed baseline, six against the previous one.
        add_action('updated_post_meta', static function ($metaId, $id, $key) use ($edit, $base) {
            if ($id === 11 && $key === WP_MEM_WIKI_META_EXPIRES_AT) {
                $edit(['post_content' => $base . '123456']);
            }
        }, 20, 3);
        $due = gmdate('Y-m-d\\TH:i:s\\Z', $__now + 3600);
        $review = WP_Mem_Feature_38_Wiki::set_review_status(11, 'verified', 'Renewed', 1, null, $due);
        $cycle = get_post_meta(11, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
        $events = array_values($__cron[$__now + 3600][WP_MEM_WIKI_EXPIRY_CRON_HOOK] ?? []);
        echo json_encode([
            'length' => strlen($__posts[11]->post_content),
            'verified' => $review['reviewStatus'] === 'verified',
            'deadline' => $review['reviewExpiresAt'] === $due,
            'scheduled' => $cycle && count($events) === 1 && $events[0]['args'] === [11, $cycle],
            'later' => $edit(['post_content' => $base . '12345678901']),
            'cleared' => !$__cron,
        ]);
    `);
    assert.deepEqual(result, {
        length: 106, verified: true, deadline: true, scheduled: true, later: 'needs_review', cleared: true,
    });
});
