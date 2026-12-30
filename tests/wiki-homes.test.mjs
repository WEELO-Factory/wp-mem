import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';
import {
    shouldRenderWikiHomeIndex,
    shouldShowWikiStatusBar,
    visibleWikiSections,
    wikiHomeOptions,
    wikiHomeToggleSpec,
} from '../src/admin/wiki-home.mjs';

const phpFeature38Path = fileURLToPath(new URL('../includes/features/38.php', import.meta.url));

function runPhpWikiScenario(scenarioBody) {
    const harness = `
define('ABSPATH', dirname($argv[1]) . '/');

class WP_Post {
    public $ID;
    public $post_type = 'page';
    public $post_status = 'publish';
    public $post_title = '';
    public $post_content = '';
    public $post_parent = 0;
    public $post_author = 1;
    public $post_password = '';
    public $menu_order = 0;
    public function __construct(array $props = []) {
        foreach ($props as $k => $v) {
            $this->$k = $v;
        }
    }
}

class WP_User {
    public $ID;
    public $display_name;
    public function __construct($id, $name) {
        $this->ID = $id;
        $this->display_name = $name;
    }
}

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code, $message = '', $data = []) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

$GLOBALS['test_posts'] = [];
$GLOBALS['test_meta'] = [];
$GLOBALS['test_options'] = [];
$GLOBALS['test_users'] = [
    1 => ['name' => 'Admin', 'caps' => ['read' => true, 'edit_pages' => true, 'edit_others_pages' => true, 'read_private_pages' => true]],
    2 => ['name' => 'Editor', 'caps' => ['read' => true, 'edit_pages' => true]],
    3 => ['name' => 'Reader', 'caps' => ['read' => true]],
    4 => ['name' => 'CreatorOnly', 'caps' => ['read' => true, 'create_pages' => true]],
];
$GLOBALS['test_grants'] = [];
$GLOBALS['test_current_user'] = 1;
$GLOBALS['test_actions'] = [];
$GLOBALS['test_meta_regs'] = [];

function add_action() {}
function add_filter() {}
function add_shortcode() {}
function do_action($tag, ...$args) { $GLOBALS['test_actions'][] = [$tag, $args]; }
function apply_filters($tag, $value) { return $value; }
function __($text) { return $text; }
function absint($val) { return abs((int) $val); }
function sanitize_key($val) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $val)); }
function wp_strip_all_tags($val) { return strip_tags((string) $val); }
function sanitize_text_field($val) { return trim(strip_tags((string) $val)); }
function sanitize_textarea_field($val) { return trim(strip_tags((string) $val)); }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function is_user_logged_in() { return $GLOBALS['test_current_user'] > 0; }
function get_current_user_id() { return $GLOBALS['test_current_user']; }
function wp_set_current_user($id) { $GLOBALS['test_current_user'] = (int) $id; }
function get_userdata($id) {
    return isset($GLOBALS['test_users'][$id]) ? new WP_User($id, $GLOBALS['test_users'][$id]['name']) : false;
}
function get_option($key, $default = false) { return array_key_exists($key, $GLOBALS['test_options']) ? $GLOBALS['test_options'][$key] : $default; }
function update_option($key, $val) { $GLOBALS['test_options'][$key] = $val; return true; }
function register_post_meta($type, $key, $args) { $GLOBALS['test_meta_regs'][$key] = $args; }
function get_post($id = null) {
    if ($id instanceof WP_Post) return $id;
    $id = (int) $id;
    return $GLOBALS['test_posts'][$id] ?? null;
}
function get_the_title($post) {
    $p = get_post($post);
    return $p ? $p->post_title : '';
}
function get_permalink($post) {
    $p = get_post($post);
    return $p ? 'https://example.test/?page_id=' . $p->ID : '';
}
function get_edit_post_link($id) { return 'https://example.test/wp-admin/post.php?post=' . (int) $id . '&action=edit'; }
function post_password_required($post) { return !empty($post->post_password); }
function has_shortcode($content, $tag) { return str_contains((string) $content, '[' . $tag); }
function metadata_exists($type, $id, $key) { return array_key_exists($key, $GLOBALS['test_meta'][$id] ?? []); }
function get_post_meta($id, $key = '', $single = false) {
    if ($key === '') return $GLOBALS['test_meta'][$id] ?? [];
    if (!isset($GLOBALS['test_meta'][$id]) || !array_key_exists($key, $GLOBALS['test_meta'][$id])) {
        return $single ? '' : [];
    }
    return $single ? $GLOBALS['test_meta'][$id][$key] : [$GLOBALS['test_meta'][$id][$key]];
}
function update_post_meta($id, $key, $val) {
    $GLOBALS['test_meta'][$id][$key] = $val;
    return true;
}
function delete_post_meta($id, $key) {
    unset($GLOBALS['test_meta'][$id][$key]);
    return true;
}
function wp_mem_tree_is_record($id) {
    return (int) get_post_meta($id, '_wp_mem_db', true) > 0;
}
function wp_mem_sharing_can($post_id, $level, $user_id = 0) {
    $uid = $user_id > 0 ? (int) $user_id : get_current_user_id();
    $post = get_post($post_id);
    if (!$post) return false;
    $grant = $GLOBALS['test_grants'][$post->ID][$uid] ?? null;
    if ($level === 'edit') {
        return user_can($uid, 'edit_post', $post->ID) || $grant === 'edit';
    }
    if ($grant !== null) return true;
    if ($post->post_status === 'publish') return user_can($uid, 'read');
    if ($post->post_status === 'private') return user_can($uid, 'read_private_pages') || (int) $post->post_author === $uid;
    return user_can($uid, 'edit_post', $post->ID);
}
function user_can($uid, $cap, ...$args) {
    $caps = $GLOBALS['test_users'][$uid]['caps'] ?? [];
    if ($cap === 'edit_post') {
        $post = get_post($args[0] ?? 0);
        if (!$post) return false;
        if (!empty($caps['edit_others_pages'])) return true;
        return !empty($caps['edit_pages']) && (int) $post->post_author === (int) $uid;
    }
    if ($cap === 'read_post') {
        $post = get_post($args[0] ?? 0);
        if (!$post) return false;
        if ($post->post_status === 'publish') return !empty($caps['read']);
        return !empty($caps['read_private_pages']) || (int) $post->post_author === (int) $uid;
    }
    return !empty($caps[$cap]);
}
function current_user_can($cap, ...$args) { return user_can(get_current_user_id(), $cap, ...$args); }
function get_posts($args = []) {
    $statuses = (array) ($args['post_status'] ?? ['publish']);
    $meta_key = $args['meta_key'] ?? '';
    $result = [];
    foreach ($GLOBALS['test_posts'] as $post) {
        if (($args['post_type'] ?? 'page') !== $post->post_type) continue;
        if (!in_array($post->post_status, $statuses, true)) continue;
        if ($meta_key !== '' && !metadata_exists('post', $post->ID, $meta_key)) continue;
        $result[] = $post;
    }
    usort($result, static function ($a, $b) {
        if ($a->menu_order !== $b->menu_order) return $a->menu_order <=> $b->menu_order;
        $t = strcasecmp($a->post_title, $b->post_title);
        return $t !== 0 ? $t : ($a->ID <=> $b->ID);
    });
    return $result;
}
function add_page($id, $title, array $extra = []) {
    $p = new WP_Post(array_merge(['ID' => $id, 'post_title' => $title], $extra));
    $GLOBALS['test_posts'][$id] = $p;
    return $p;
}

define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
function wp_mem_sharing_active_grant_level($post_id, $user_id) {
    return $GLOBALS['test_grants'][(int) $post_id][(int) $user_id] ?? '';
}
require dirname($argv[1], 2) . '/permissions.php';
require $argv[1];
WP_Mem_Feature_38_Wiki::register_meta();
${scenarioBody}
`;
    const out = execFileSync('php', ['-r', harness, phpFeature38Path], { encoding: 'utf8' });
    return JSON.parse(out);
}

test('#38 visibleWikiSections preserves legacy curated sections and appends Pages for opted-in homes', () => {
    const legacy = visibleWikiSections({
        includeUncategorized: false,
        sections: { guides: [], policies: [], decisions: [], uncategorized: [] },
    });
    assert.deepEqual(
        legacy.map((s) => s.key),
        ['guides', 'policies', 'decisions']
    );

    const optedIn = visibleWikiSections({
        includeUncategorized: true,
        sections: { guides: [], policies: [], decisions: [], uncategorized: [] },
    });
    assert.deepEqual(
        optedIn.map((s) => s.key),
        ['guides', 'policies', 'decisions', 'uncategorized']
    );
});

test('#38 wikiHomeToggleSpec offers Turn into wiki and Undo wiki only for eligible pages with manage permission', () => {
    assert.deepEqual(
        wikiHomeToggleSpec({ postType: 'page', wiki: { canManageHome: true, isHome: false } }),
        { visible: true, enabled: false, label: 'Turn into wiki', action: 'enable' }
    );
    assert.deepEqual(
        wikiHomeToggleSpec({ postType: 'page', wiki: { canManageHome: true, isHome: true } }),
        { visible: true, enabled: true, label: 'Undo wiki', action: 'disable' }
    );
    assert.equal(wikiHomeToggleSpec({ postType: 'post', wiki: { canManageHome: true, isHome: false } }).visible, false);
    assert.equal(wikiHomeToggleSpec({ postType: 'page', wiki: { canManageHome: false, isHome: false } }).visible, false);
});

test('#38 shouldRenderWikiHomeIndex prevents double rendering when [wp_mem_wiki_index] is embedded', () => {
    assert.equal(shouldRenderWikiHomeIndex({ postType: 'page', wiki: { isHome: true, hasEmbeddedIndex: false } }), true);
    assert.equal(shouldRenderWikiHomeIndex({ postType: 'page', wiki: { isHome: true, hasEmbeddedIndex: true } }), false);
    assert.equal(shouldRenderWikiHomeIndex({ postType: 'page', wiki: { isHome: false, hasEmbeddedIndex: false } }), false);
    assert.equal(shouldRenderWikiHomeIndex({ postType: 'post', wiki: { isHome: true, hasEmbeddedIndex: false } }), false);
});

test('#38 shouldShowWikiStatusBar hides empty review bar on ordinary editable pages', () => {
    assert.equal(shouldShowWikiStatusBar({ canManageHome: true, isRoot: false, inWiki: false, category: null, reviewStatus: null }), false);
    assert.equal(shouldShowWikiStatusBar({ canManageHome: true, isRoot: true, inWiki: false, category: null, reviewStatus: null }), true);
    assert.equal(shouldShowWikiStatusBar({ canManageHome: false, isRoot: false, inWiki: true, category: null, reviewStatus: null }), true);
    assert.equal(shouldShowWikiStatusBar(null), false);
});

test('#38 wikiHomeOptions formats readable homes for selection', () => {
    assert.deepEqual(
        wikiHomeOptions([
            { id: 10, title: 'Engineering Wiki' },
            { id: 20, title: '' },
            { id: 0, title: 'Invalid' },
        ]),
        [
            { label: 'Engineering Wiki', value: '10' },
            { label: '(Untitled)', value: '20' },
        ]
    );
});

test('#38 browsing another home and clearing the site root keep the configured and displayed IDs distinct', () => {
    const result = runPhpWikiScenario(`
        class WP_REST_Request {
            public function get_param($key) { return 0; }
        }
        if (!class_exists('WP_REST_Response')) {
            class WP_REST_Response implements ArrayAccess, JsonSerializable {
                private $data;
                public function __construct($data = null, $status = 200) { $this->data = $data; }
                public function get_data() { return $this->data; }
                public function jsonSerialize(): mixed { return $this->data; }
                public function offsetExists($offset): bool { return is_array($this->data) && array_key_exists($offset, $this->data); }
                public function offsetGet($offset): mixed { return $this->data[$offset]; }
                public function offsetSet($offset, $value): void { $this->data[$offset] = $value; }
                public function offsetUnset($offset): void { unset($this->data[$offset]); }
            }
        }
        function rest_ensure_response($value) {
            if ((class_exists('WP_Error') && $value instanceof WP_Error) || $value instanceof WP_REST_Response) { return $value; }
            return new WP_REST_Response($value);
        }
        add_page(10, 'Company', ['post_status' => 'private']);
        add_page(20, 'Engineering');
        add_page(21, 'Getting started', ['post_parent' => 20]);
        update_option('wp_mem_wiki_root_page_id', 10);
        update_post_meta(20, '_wp_mem_wiki_home', 1);
        $scoped = WP_Mem_Feature_38_Wiki::build_index(20);
        $reader = WP_Mem_Feature_38_Wiki::build_index(0, 3);
        $clear = WP_Mem_Feature_38_Wiki::rest_set_root(new WP_REST_Request());
        echo json_encode([
            'scoped' => [$scoped['rootPageId'], $scoped['configuredRootPageId'] ?? null],
            'reader' => [$reader['rootPageId'], $reader['configuredRootPageId'] ?? null],
            'stored' => WP_Mem_Feature_38_Wiki::get_root_page_id(),
            'cleared' => $clear['index'],
            'fresh' => WP_Mem_Feature_38_Wiki::build_index(),
        ]);
    `);
    assert.deepEqual(result.scoped, [20, 10]);
    assert.deepEqual(result.reader, [20, 0]);
    assert.equal(result.stored, 0);
    assert.equal(result.cleared.configuredRootPageId, 0);
    assert.equal(result.cleared.rootPageId, 20);
    assert.equal(result.cleared.totalPages, 1);
    assert.deepEqual(result.cleared, result.fresh);
});

test('#38 only wp-admin keeps hidden containers ready for dynamically added wiki sections', () => {
    const result = runPhpWikiScenario(`
        function esc_html_e($s) { echo $s; }
        function esc_html($s) { return $s; }
        function esc_attr($s) { return $s; }
        $empty = WP_Mem_Feature_38_Wiki::empty_index();
        echo json_encode([
            'admin' => WP_Mem_Feature_38_Wiki::render_index_markup($empty, true),
            'shortcode' => WP_Mem_Feature_38_Wiki::render_index_markup($empty),
        ]);
    `);
    for (const selector of ['data-wp-mem-wiki-nested-homes', 'data-wp-mem-wiki-section="uncategorized"']) {
        assert.match(result.admin, new RegExp(`<section[^>]*${selector}[^>]* hidden`));
        assert.ok(!result.shortcode.includes(selector));
    }
});

test('#38 classic index renders a separate section form for editors with real choices only (#498)', () => {
    const result = runPhpWikiScenario(`
        function esc_html_e($s) { echo $s; }
        function esc_attr_e($s) { echo $s; }
        function esc_html__($s) { return $s; }
        function esc_attr($s) { return $s; }
        function esc_html($s) { return $s; }
        function esc_url($s) { return $s; }
        function admin_url($s) { return '/wp-admin/' . $s; }
        function wp_nonce_field($action) { echo '<input name="_wpnonce" value="' . $action . '">'; }
        function wp_create_nonce($action) { return $action; }
        function selected($value, $expected) { if ($value === $expected) echo 'selected'; }
        add_page(20, 'Handbook');
        add_page(21, 'Checklist', ['post_parent' => 20]);
        update_post_meta(20, '_wp_mem_wiki_home', 1);
        update_post_meta(20, '_wp_mem_wiki_sections', [['key' => 'triage', 'label' => 'Triage']]);
        update_post_meta(21, '_wp_mem_wiki_category', 'triage');
        $index = WP_Mem_Feature_38_Wiki::build_index(20, 1);
        $reader = WP_Mem_Feature_38_Wiki::build_index(20, 3);
        update_post_meta(20, '_wp_mem_wiki_sections', []);
        $empty = WP_Mem_Feature_38_Wiki::build_index(20, 1);
        echo json_encode([
            'admin' => WP_Mem_Feature_38_Wiki::render_index_markup($index, true),
            'reader' => WP_Mem_Feature_38_Wiki::render_index_markup($reader, true),
            'shortcode' => WP_Mem_Feature_38_Wiki::render_index_markup($index),
            'empty' => WP_Mem_Feature_38_Wiki::render_index_markup($empty, true),
        ]);
    `);
    const forms = result.admin.match(/<form\b[^>]*>[\s\S]*?<\/form>/g);
    assert.equal(forms.length, 2);
    const form = forms.find(html => html.includes('data-wp-mem-wiki-section-select'));
    assert.match(form, /method="post" action="\/wp-admin\/admin-post.php"/);
    assert.match(form, /name="action" value="wp_mem_wiki_set_section"/);
    assert.match(form, /name="_wpnonce" value="wp_mem_wiki_set_section"/);
    assert.match(form, /name="page_id" value="21"/);
    assert.match(form, /name="root_page_id" value="20"/);
    assert.match(form, /name="section"/);
    assert.match(form, /<option value="triage" selected/);
    assert.equal(form.match(/<option /g).length, 2);
    assert.match(form, /<button[^>]*type="submit"/);
    assert.doesNotMatch(form, /name="status"/);
    for (const html of [result.reader, result.shortcode, result.empty]) {
        assert.doesNotMatch(html, /data-wp-mem-wiki-section-select|wp_mem_wiki_set_section/);
    }
});

test('#38 a failed classic section change restores the last saved value and allows retry (#498)', async () => {
    const handlers = {};
    const feedback = {};
    const index = { getAttribute: () => '20', querySelector: () => feedback };
    const document = {
        querySelector: () => null,
        addEventListener: (name, handler) => { handlers[name] = handler; },
    };
    const window = {
        wpMemWikiConfig: { restBase: '/wiki', nonce: 'ok' },
        fetch: async () => ({ ok: false, status: 403, json: async () => ({ message: 'Denied' }) }),
    };
    runInNewContext(readFileSync(new URL('../assets/features/38.js', import.meta.url), 'utf8'), { window, document });
    for (const savedSection of ['triage', '']) {
        const select = {
            disabled: false, isConnected: true, value: 'policies', dataset: { savedSection },
            getAttribute: () => '21', closest: () => index,
        };
        await handlers.change({ target: { closest: () => select } });
        assert.equal(select.value, savedSection);
        assert.equal(select.disabled, false);
        assert.equal(feedback.textContent, 'Denied');
    }
});

test('#38 saving an existing page cannot replay a stale section snapshot (#498)', () => {
    const result = runPhpWikiScenario(`
        class WP_REST_Request {
            public function __construct(public $meta) {}
            public function get_param($key) { return $this->$key; }
            public function set_param($key, $value) { $this->$key = $value; }
        }
        add_page(20, 'Support');
        add_page(21, 'Checklist', ['post_parent' => 20]);
        update_post_meta(20, '_wp_mem_wiki_home', 1);
        update_post_meta(21, '_wp_mem_wiki_category', 'policy');
        $filter = function ($post, $meta) {
            $request = new WP_REST_Request($meta);
            WP_Mem_Feature_38_Wiki::skip_unchanged_section_meta((object) $post, $request);
            return $request->meta;
        };
        $category = ['_wp_mem_wiki_category' => 'guide'];
        $snapshot = $category + ['other' => 'keep'];
        echo json_encode([
            'edit' => $filter(['ID' => 21, 'post_title' => 'Updated'], $category),
            'snapshot' => $filter(['ID' => 21], $snapshot),
            'create' => $filter(['post_title' => 'New'], $snapshot),
            'explicit' => $filter(['ID' => 21, 'post_type' => 'page', 'page_template' => null], $category),
        ]);
    `);
    assert.deepEqual(result.edit, []);
    assert.deepEqual(result.snapshot, { other: 'keep' });
    assert.deepEqual(result.create, { _wp_mem_wiki_category: 'guide', other: 'keep' });
    assert.deepEqual(result.explicit, { _wp_mem_wiki_category: 'guide' });
});

test('#38 wiki home updates use the same visible index as the reader without rendering during page saves (#492)', () => {
    const result = runPhpWikiScenario(`
        class WP_HTML_Tag_Processor {
            public function __construct(private $html) {}
            public function next_tag($query) { return str_contains($this->html, 'class="' . $query['class_name'] . '"'); }
        }
        function wp_mem_document_render_content($page) {
            $GLOBALS['renders'][] = $page->ID;
            return $page->ID === 10 ? '<div class="wp-mem-wiki-embedded-index"></div>' : '';
        }
        function wp_is_post_revision($id) { return false; }
        function wp_verify_nonce($nonce, $action) { return true; }
        function wp_unslash($value) { return $value; }
        $synced = add_page(10, 'Synced index', ['post_content' => '<!-- wp:block {"ref":42} /-->']);
        add_page(20, 'Hidden index', ['post_content' => '[wp_mem_wiki_index]']);
        $enable = WP_Mem_Feature_38_Wiki::set_wiki_home(10, true);
        $hidden = WP_Mem_Feature_38_Wiki::set_wiki_home(20, true);
        $reader = WP_Mem_Feature_38_Wiki::get_page_review_context($synced, 1, '<div class="wp-mem-wiki-embedded-index"></div>');
        $_POST = ['wp_mem_wiki_meta_box_nonce' => 'ok', 'wp_mem_wiki_home_present' => '1'];
        WP_Mem_Feature_38_Wiki::save_meta_box(10, $synced);
        wp_set_current_user(3);
        $denied = WP_Mem_Feature_38_Wiki::set_wiki_home(10, true);
        echo json_encode([
            'synced' => $enable['wiki']['hasEmbeddedIndex'],
            'hidden' => $hidden['wiki']['hasEmbeddedIndex'],
            'reader' => $reader['hasEmbeddedIndex'],
            'saved' => !WP_Mem_Feature_38_Wiki::is_explicit_home($synced),
            'denied' => $denied->get_error_code(),
            'renders' => $GLOBALS['renders'] ?? [],
        ]);
    `);
    assert.deepEqual(result, { synced: true, hidden: false, reader: true, saved: true, denied: 'forbidden', renders: [10, 20] });
});

test('#38 PHP multi-home storage, automatic membership, repeated actions, and metadata preservation', () => {
    const result = runPhpWikiScenario(`
        add_page(10, 'Alpha Handbook', ['post_content' => '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->', 'post_author' => 2]);
        add_page(11, 'Uncategorized Note', ['post_parent' => 10]);
        add_page(12, 'Deploy Guide', ['post_parent' => 10]);
        update_post_meta(12, '_wp_mem_wiki_category', 'guide');
        update_post_meta(12, '_wp_mem_wiki_review_status', 'verified');
        add_page(20, 'Beta Playbook', ['post_content' => '<p>Beta intro</p>']);
        add_page(21, 'Beta Checklist', ['post_parent' => 20]);

        $enable1 = WP_Mem_Feature_38_Wiki::set_wiki_home(10, true, 1);
        $enable1_repeat = WP_Mem_Feature_38_Wiki::set_wiki_home(10, true, 1);
        $enable2 = WP_Mem_Feature_38_Wiki::set_wiki_home(20, true, 1);

        $homes = WP_Mem_Feature_38_Wiki::get_readable_homes(1);
        $alpha_idx = WP_Mem_Feature_38_Wiki::build_index(10, 1);
        $beta_idx = WP_Mem_Feature_38_Wiki::build_index(20, 1);

        // Move Beta Checklist under Alpha Handbook -> live membership updates.
        $GLOBALS['test_posts'][21]->post_parent = 10;
        $alpha_after_move = WP_Mem_Feature_38_Wiki::build_index(10, 1);
        $beta_after_move = WP_Mem_Feature_38_Wiki::build_index(20, 1);

        // Trash and restore Uncategorized Note -> live membership updates.
        $GLOBALS['test_posts'][11]->post_status = 'trash';
        $alpha_after_trash = WP_Mem_Feature_38_Wiki::build_index(10, 1);
        $GLOBALS['test_posts'][11]->post_status = 'publish';
        $alpha_after_restore = WP_Mem_Feature_38_Wiki::build_index(10, 1);

        // Undo Alpha -> removes home flag, keeps content, author, children, category, review, and Beta home intact.
        $undo1 = WP_Mem_Feature_38_Wiki::set_wiki_home(10, false, 1);
        $undo1_repeat = WP_Mem_Feature_38_Wiki::set_wiki_home(10, false, 1);
        $homes_after_undo = WP_Mem_Feature_38_Wiki::get_readable_homes(1);

        echo json_encode([
            'metaRegistered' => isset($GLOBALS['test_meta_regs']['_wp_mem_wiki_home']),
            'metaRestContext' => $GLOBALS['test_meta_regs']['_wp_mem_wiki_home']['show_in_rest']['schema']['context'] ?? null,
            'enableChanged' => $enable1['changed'],
            'enableRepeatChanged' => $enable1_repeat['changed'],
            'alphaContent' => $GLOBALS['test_posts'][10]->post_content,
            'alphaAuthor' => $GLOBALS['test_posts'][10]->post_author,
            'homes' => $homes,
            'alphaTotal' => $alpha_idx['totalPages'],
            'alphaUncatIds' => array_column($alpha_idx['sections']['uncategorized'], 'id'),
            'alphaGuideIds' => array_column($alpha_idx['sections']['guides'], 'id'),
            'alphaVerified' => $alpha_idx['countsByStatus']['verified'],
            'betaTotal' => $beta_idx['totalPages'],
            'alphaAfterMoveTotal' => $alpha_after_move['totalPages'],
            'betaAfterMoveTotal' => $beta_after_move['totalPages'],
            'alphaAfterTrashTotal' => $alpha_after_trash['totalPages'],
            'alphaAfterRestoreTotal' => $alpha_after_restore['totalPages'],
            'undoChanged' => $undo1['changed'],
            'undoRepeatChanged' => $undo1_repeat['changed'],
            'homesAfterUndo' => $homes_after_undo,
            'childReviewPreserved' => get_post_meta(12, '_wp_mem_wiki_review_status', true),
            'childCategoryPreserved' => get_post_meta(12, '_wp_mem_wiki_category', true),
            'childParentPreserved' => $GLOBALS['test_posts'][12]->post_parent,
        ]);
    `);

    assert.equal(result.metaRegistered, true);
    assert.deepEqual(result.metaRestContext, ['edit']);
    assert.equal(result.enableChanged, true);
    assert.equal(result.enableRepeatChanged, false);
    assert.equal(result.alphaContent, '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->');
    assert.equal(result.alphaAuthor, 2);
    assert.deepEqual(result.homes, [
        { id: 10, title: 'Alpha Handbook' },
        { id: 20, title: 'Beta Playbook' },
    ]);
    assert.equal(result.alphaTotal, 2);
    assert.deepEqual(result.alphaUncatIds, [11]);
    assert.deepEqual(result.alphaGuideIds, [12]);
    assert.equal(result.alphaVerified, 1);
    assert.equal(result.betaTotal, 1);
    assert.equal(result.alphaAfterMoveTotal, 3);
    assert.equal(result.betaAfterMoveTotal, 0);
    assert.equal(result.alphaAfterTrashTotal, 2);
    assert.equal(result.alphaAfterRestoreTotal, 3);
    assert.equal(result.undoChanged, true);
    assert.equal(result.undoRepeatChanged, false);
    assert.deepEqual(result.homesAfterUndo, [{ id: 20, title: 'Beta Playbook' }]);
    assert.equal(result.childReviewPreserved, 'verified');
    assert.equal(result.childCategoryPreserved, 'guide');
    assert.equal(result.childParentPreserved, 10);
});

test('#38 a nested home is a member of its parent but owns its own descendants (#492, #498)', () => {
    const result = runPhpWikiScenario(`
        add_page(30, 'Support');
        add_page(31, 'Regions', ['post_parent' => 30]);
        add_page(32, 'Europe', ['post_parent' => 31]);
        foreach ([30, 31] as $id) {
            update_post_meta($id, '_wp_mem_wiki_home', 1);
            update_post_meta($id, '_wp_mem_wiki_sections', [['key' => 'teams', 'label' => 'Teams']]);
        }
        $nested = WP_Mem_Feature_38_Wiki::set_page_section(31, 'teams', 1);
        $child = WP_Mem_Feature_38_Wiki::set_page_section(32, 'teams', 1);
        $outer = WP_Mem_Feature_38_Wiki::build_index(30, 1);
        $inner = WP_Mem_Feature_38_Wiki::build_index(31, 1);
        echo json_encode([
            'assigned' => [!is_wp_error($nested), !is_wp_error($child)],
            'outer' => array_column($outer['sections']['teams'], 'id'),
            'inner' => array_column($inner['sections']['teams'], 'id'),
            'origins' => [get_post_meta(31, '_wp_mem_wiki_section_home', true), get_post_meta(32, '_wp_mem_wiki_section_home', true)],
        ]);
    `);
    assert.deepEqual(result, { assigned: [true, true], outer: [31], inner: [32], origins: [30, 31] });
});

test('#38 legacy Home keeps directly shared curated pages without exposing their section (#497)', () => {
    const result = runPhpWikiScenario(`
        add_page(710, 'Handbook');
        update_option('wp_mem_wiki_root_page_id', 710);
        add_page(711, 'Private folder', ['post_parent' => 710, 'post_status' => 'private']);
        foreach ([712 => 'Shared page', 713 => 'Unassigned', 714 => 'Removed section'] as $id => $title) {
            add_page($id, $title, ['post_parent' => 711, 'post_status' => 'private']);
            $GLOBALS['test_grants'][$id][3] = 'read';
        }
        update_post_meta(712, '_wp_mem_wiki_category', 'guide');
        update_post_meta(714, '_wp_mem_wiki_category', 'retired');
        $home = WP_Mem_Feature_38_Wiki::build_index(710, 3);
        $guides = WP_Mem_Feature_38_Wiki::build_index(710, 3, ['section' => 'guides']);
        $inventory = WP_Mem_Feature_38_Wiki::build_index(710, 3, ['view' => 'all_pages']);
        $admin = WP_Mem_Feature_38_Wiki::build_index(710, 1);
        unset($GLOBALS['test_grants'][712][3]);
        $revoked = WP_Mem_Feature_38_Wiki::build_index(710, 3);
        echo json_encode([$home, $guides['totalPages'], $inventory['totalPages'], $admin['sections']['guides'], $revoked['totalPages']]);
    `);
    const [home, guides, inventory, adminGuides, revoked] = result;
    assert.equal(home.includeUncategorized, false);
    assert.equal(home.totalPages, 1);
    assert.deepEqual(home.sections.uncategorized.map(({ id }) => id), [712]);
    const [shared] = home.sections.uncategorized;
    assert.deepEqual(shared.path, ['Handbook', 'Shared page']);
    assert.equal(shared.section, null);
    assert.equal(shared.sectionLabel, null);
    assert.equal(shared.wikiCategory, null);
    assert.equal(shared.canAssignSection, false);
    assert.equal(home.items[0].section, 'uncategorized');
    assert.equal(home.items[0].sectionLabel, 'Uncategorized');
    assert.equal(home.availableSections.find(({ key }) => key === 'guides').count, 0);
    assert.equal(guides, 0);
    assert.equal(inventory, 0);
    assert.deepEqual(adminGuides.map(({ id }) => id), [712]);
    assert.equal(revoked, 0);
});

test('#38 PHP nested wiki homes, restricted homes/ancestors, and legacy curated compatibility', () => {
    const result = runPhpWikiScenario(`
        // Legacy curated root (not opted into _wp_mem_wiki_home).
        add_page(100, 'Legacy Curated Wiki');
        add_page(101, 'Curated Guide', ['post_parent' => 100]);
        update_post_meta(101, '_wp_mem_wiki_category', 'guide');
        add_page(102, 'Uncategorized Legacy Child', ['post_parent' => 100]);
        update_option('wp_mem_wiki_root_page_id', 100);

        // Opted-in outer wiki home with readable nested wiki home and restricted nested wiki home.
        add_page(200, 'Company Handbook');
        update_post_meta(200, '_wp_mem_wiki_home', 1);
        add_page(201, 'Welcome Page', ['post_parent' => 200]);
        add_page(202, 'Engineering Sub-Wiki', ['post_parent' => 200]);
        update_post_meta(202, '_wp_mem_wiki_home', 1);
        add_page(203, 'Runbook Inside Sub-Wiki', ['post_parent' => 202]);

        // Restricted intermediate folder under Company Handbook with granted leaf.
        add_page(204, 'Secret Folder', ['post_parent' => 200, 'post_status' => 'private']);
        add_page(205, 'Granted Leaf', ['post_parent' => 204, 'post_status' => 'private']);
        $GLOBALS['test_grants'][205][3] = 'read';

        // Restricted nested wiki home under Company Handbook with direct grant on child.
        add_page(206, 'Secret Sub-Wiki', ['post_parent' => 200, 'post_status' => 'private']);
        update_post_meta(206, '_wp_mem_wiki_home', 1);
        add_page(207, 'Granted Inside Secret Sub-Wiki', ['post_parent' => 206, 'post_status' => 'private']);
        $GLOBALS['test_grants'][207][3] = 'read';

        // Restricted top-level password-locked wiki home with direct grant on child.
        add_page(300, 'Locked Exec Wiki', ['post_password' => 'secret']);
        update_post_meta(300, '_wp_mem_wiki_home', 1);
        add_page(301, 'Granted Exec Child', ['post_parent' => 300, 'post_status' => 'private']);
        $GLOBALS['test_grants'][301][3] = 'read';

        // Shortcode embedded detection.
        add_page(400, 'Embedded Shortcode Home', ['post_content' => '<p>Top</p>[wp_mem_wiki_index]']);
        update_post_meta(400, '_wp_mem_wiki_home', 1);

        $legacy_idx = WP_Mem_Feature_38_Wiki::build_index(100, 3);
        $filtered = WP_Mem_Feature_38_Wiki::build_index(100, 3, ['view' => 'all_pages', 'query' => 'Uncategorized Legacy']);
        $reader_homes = WP_Mem_Feature_38_Wiki::get_readable_homes(3);
        $company_for_reader = WP_Mem_Feature_38_Wiki::build_index(200, 3);
        $sub_for_reader = WP_Mem_Feature_38_Wiki::build_index(202, 3);
        $locked_for_reader = WP_Mem_Feature_38_Wiki::build_index(300, 3);
        $secret_sub_for_reader = WP_Mem_Feature_38_Wiki::build_index(206, 3);
        $ctx_granted_exec_child = WP_Mem_Feature_38_Wiki::get_page_review_context($GLOBALS['test_posts'][301], 3);
        $ctx_granted_secret_sub_child = WP_Mem_Feature_38_Wiki::get_page_review_context($GLOBALS['test_posts'][207], 3);
        $ctx_embedded = WP_Mem_Feature_38_Wiki::get_page_review_context($GLOBALS['test_posts'][400], 1);

        // Permissions: edit_pages + edit_post enforcement.
        add_page(500, 'Admin Page', ['post_author' => 1]);
        add_page(501, 'Editor Own Page', ['post_author' => 2]);
        add_page(502, 'Database Record', ['post_author' => 1]);
        update_post_meta(502, '_wp_mem_db', 99);

        $GLOBALS['test_grants'][500][3] = 'edit'; // Reader with sharing edit grant still lacks edit_pages!

        echo json_encode([
            'legacyIncludeUncat' => $legacy_idx['includeUncategorized'],
            'legacyTotal' => $legacy_idx['totalPages'],
            'filteredGuides' => $filtered['sectionDefinitions'][0]['count'],
            'availableGuides' => $filtered['availableSections'][0]['count'],
            'legacyMember' => WP_Mem_Feature_38_Wiki::get_page_review_context($GLOBALS['test_posts'][102], 3),
            'legacyGuideIds' => array_column($legacy_idx['sections']['guides'], 'id'),
            'readerHomeIds' => array_column($reader_homes, 'id'),
            'companyReaderEntryIds' => array_column($company_for_reader['sections']['uncategorized'], 'id'),
            'companyReaderNestedIds' => array_column($company_for_reader['nestedHomes'], 'id'),
            'companyReaderJson' => json_encode($company_for_reader),
            'subReaderEntryIds' => array_column($sub_for_reader['sections']['uncategorized'], 'id'),
            'lockedReader' => [
                'rootPageId' => $locked_for_reader['rootPageId'],
                'rootTitle' => $locked_for_reader['rootTitle'],
                'totalPages' => $locked_for_reader['totalPages'],
            ],
            'secretSubReader' => [
                'rootPageId' => $secret_sub_for_reader['rootPageId'],
                'rootTitle' => $secret_sub_for_reader['rootTitle'],
                'totalPages' => $secret_sub_for_reader['totalPages'],
            ],
            'ctxGrantedExecChild' => $ctx_granted_exec_child,
            'ctxGrantedSecretSubChild' => $ctx_granted_secret_sub_child,
            'embeddedHasIndex' => $ctx_embedded['hasEmbeddedIndex'],
            'perms' => [
                'adminOnAdminPage' => WP_Mem_Feature_38_Wiki::can_manage_wiki_home(500, 1),
                'editorOnAdminPage' => WP_Mem_Feature_38_Wiki::can_manage_wiki_home(500, 2),
                'editorOnOwnPage' => WP_Mem_Feature_38_Wiki::can_manage_wiki_home(501, 2),
                'readerWithEditGrant' => WP_Mem_Feature_38_Wiki::can_manage_wiki_home(500, 3),
                'creatorOnlyNoEditPages' => WP_Mem_Feature_38_Wiki::can_manage_wiki_home(500, 4),
                'adminOnRecord' => WP_Mem_Feature_38_Wiki::can_manage_wiki_home(502, 1),
            ],
        ]);
    `);

    assert.equal(result.legacyIncludeUncat, false);
    assert.equal(result.legacyTotal, 1);
    assert.equal(result.filteredGuides, 0);
    assert.equal(result.availableGuides, 1);
    assert.equal(result.legacyMember.rootPageId, 100);
    assert.equal(result.legacyMember.canReview, false);
    assert.equal(shouldShowWikiStatusBar(result.legacyMember), false);
    assert.equal(shouldShowWikiStatusBar(result.legacyMember, { rootPageId: 100, tab: 'all_pages' }), true);
    assert.equal(shouldShowWikiStatusBar(result.legacyMember, { rootPageId: 100, tab: 'owned' }), true);
    assert.equal(shouldShowWikiStatusBar(result.legacyMember, { rootPageId: 300, tab: 'owned' }), false);
    assert.deepEqual(result.legacyGuideIds, [101]);

    assert.deepEqual(result.readerHomeIds, [100, 200, 400, 202], 'Reader discovers readable legacy + readable explicit homes (sorted by menu_order, title, ID), never locked/private homes.');

    assert.deepEqual(result.companyReaderEntryIds.sort((a, b) => a - b), [201, 202, 205], 'Company Handbook lists Welcome, nested Engineering Sub-Wiki, and Granted Leaf (without Secret Folder), does NOT duplicate Runbook Inside Sub-Wiki, and does NOT leak Secret Folder / Secret Sub-Wiki / Granted Inside Secret Sub-Wiki.');
    assert.deepEqual(result.companyReaderNestedIds, [202]);
    assert.equal(result.companyReaderJson.includes('Secret Folder'), false);
    assert.equal(result.companyReaderJson.includes('Secret Sub-Wiki'), false);
    assert.equal(result.companyReaderJson.includes('Granted Inside Secret Sub-Wiki'), false);
    assert.equal(result.companyReaderJson.includes('Runbook Inside Sub-Wiki'), false);

    assert.deepEqual(result.subReaderEntryIds, [203]);

    assert.deepEqual(result.lockedReader, { rootPageId: 0, rootTitle: null, totalPages: 0 }, 'Restricted homes expose zero ID, title, entries, or count even with a direct grant on a child.');
    assert.deepEqual(result.secretSubReader, { rootPageId: 0, rootTitle: null, totalPages: 0 });
    assert.equal(result.ctxGrantedExecChild, null);
    assert.equal(result.ctxGrantedSecretSubChild, null);

    assert.equal(result.embeddedHasIndex, true);

    assert.deepEqual(result.perms, {
        adminOnAdminPage: true,
        editorOnAdminPage: false,
        editorOnOwnPage: true,
        readerWithEditGrant: false,
        creatorOnlyNoEditPages: false,
        adminOnRecord: false,
    });
});
