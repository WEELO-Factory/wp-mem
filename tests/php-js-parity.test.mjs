import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

import {
    normalizeCalendarMonth as bootNormalizeCalendarMonth,
    normalizeRecordOrigin,
    parseRoute,
} from '../src/admin/boot.mjs';
import { buildHelpTopics, filterHelpTopics, platformMods } from '../src/admin/commands.mjs';
import {
    chooseLayout,
    normalizeCalendarMonth as dbNormalizeCalendarMonth,
    normalizeEmbedLayout,
} from '../src/admin/databases.mjs';
import { WORKSPACE_MANIFEST, routePattern } from '../src/admin/shared.mjs';
import { sanitizeContrastReturnHash } from '../src/content/18.mjs';

const sharedPhp = fileURLToPath(new URL('../includes/shared.php', import.meta.url));
const navigationPhp = fileURLToPath(new URL('../includes/abilities/navigation.php', import.meta.url));
const feature18Php = fileURLToPath(new URL('../includes/features/18.php', import.meta.url));
const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));

function runPhp(code, payload, args = []) {
    const out = execFileSync('php', ['-r', code, ...args], {
        input: JSON.stringify(payload),
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

function normalizeTopic(topic) {
    return {
        id: topic.id,
        title: topic.title,
        summary: topic.summary,
        keywords: Array.isArray(topic.keywords) ? topic.keywords : [],
        steps: Array.isArray(topic.steps) ? topic.steps : [],
        shortcuts: Array.isArray(topic.shortcuts) ? topic.shortcuts : [],
    };
}

test('#471 platform modifier keys match between PHP navigation ability and JS commands', () => {
    const platforms = ['mac', 'standard', 'windows', 'linux', '', 'MAC', 'Standard'];
    const phpResults = runPhp(
        `
        define('ABSPATH', dirname($argv[1], 3) . '/');
        function wp_mem_mcp_register() {}
        function wp_mem_mcp_id($d = '') { return []; }
        function wp_mem_mcp_string($d = '', $e = []) { return []; }
        function wp_mem_mcp_list($i = []) { return []; }
        function wp_mem_mcp_object($p = [], $r = []) { return ['type' => 'object', 'properties' => $p]; }
        require $argv[1];
        $platforms = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($platforms as $platform) {
            $out[] = [
                'platform' => $platform,
                'navigation' => wp_mem_mcp_navigation_platform_mods((string) $platform),
                'shared' => wp_mem_shared_platform_mods((string) $platform),
            ];
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        platforms,
        [navigationPhp]
    );

    for (const entry of phpResults) {
        const jsMods = platformMods(entry.platform);
        assert.deepStrictEqual(
            entry.navigation,
            jsMods,
            `Platform modifier mismatch between navigation.php and commands.mjs for platform=${JSON.stringify(entry.platform)}`
        );
        assert.deepStrictEqual(
            entry.shared,
            jsMods,
            `Platform modifier mismatch between shared.php and commands.mjs for platform=${JSON.stringify(entry.platform)}`
        );
    }

    assert.deepStrictEqual(platformMods(true), platformMods('mac'));
    assert.deepStrictEqual(platformMods(false), platformMods('standard'));
});

test('#471 help topics match identically between PHP get-workspace-help and JS buildHelpTopics across roles, contexts, platforms, and modules', () => {
    const cases = [
        {
            label: 'editor without page context (standard)',
            platform: 'standard',
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: true,
            hasAccessibleWiki: true,
            modules: [],
            page: null,
        },
        {
            label: 'editor without accessible wiki (standard)',
            platform: 'standard',
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: true,
            hasAccessibleWiki: false,
            modules: [],
            page: null,
        },
        {
            label: 'reader with accessible wiki (standard)',
            platform: 'standard',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: true,
            hasAccessibleWiki: true,
            modules: [],
            page: null,
        },
        {
            label: 'editor without page context (mac)',
            platform: 'mac',
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: true,
            modules: [],
            page: null,
        },
        {
            label: 'reader without page context (appearance disabled)',
            platform: 'standard',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: false,
            modules: [],
            page: null,
        },
        {
            label: 'post-only creator without page edit rights',
            platform: 'mac',
            canCreate: false,
            canCreatePost: true,
            canEditPages: false,
            canSetAppearance: true,
            modules: [],
            page: null,
        },
        {
            label: 'editor with reduced module set (no databases, sharing, or transfer)',
            platform: 'standard',
            canCreate: true,
            canCreatePost: false,
            canEditPages: true,
            canSetAppearance: true,
            modules: ['frame', 'tree', 'document'],
            page: null,
        },
        {
            label: 'editor with sharing module only (no databases or transfer)',
            platform: 'standard',
            canCreate: true,
            canCreatePost: false,
            canEditPages: true,
            canSetAppearance: false,
            modules: ['sharing'],
            page: null,
        },
        {
            label: 'editable page with discuss and share',
            platform: 'standard',
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 101,
                postType: 'page',
                canEdit: true,
                canDiscuss: true,
                canShare: true,
            },
        },
        {
            label: 'view-only page for reader',
            platform: 'standard',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 102,
                postType: 'page',
                canEdit: false,
                canDiscuss: false,
                canShare: false,
            },
        },
        {
            label: 'comment-only page for reader',
            platform: 'mac',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 103,
                postType: 'page',
                canEdit: false,
                canDiscuss: true,
                canShare: false,
            },
        },
        {
            label: 'share-only page without discuss',
            platform: 'standard',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 104,
                postType: 'page',
                canEdit: false,
                canDiscuss: false,
                canShare: true,
            },
        },
        {
            label: 'editable post',
            platform: 'standard',
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 105,
                postType: 'post',
                canEdit: true,
                canDiscuss: true,
                canShare: true,
            },
        },
        {
            label: 'view-only post for writer',
            platform: 'standard',
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: false,
            modules: [],
            page: {
                id: 106,
                postType: 'post',
                canEdit: false,
                canDiscuss: false,
                canShare: false,
            },
        },
        {
            label: 'editable database record',
            platform: 'mac',
            canCreate: true,
            canCreatePost: false,
            canEditPages: true,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 107,
                postType: 'wp_mem_record',
                canEdit: true,
                canDiscuss: true,
                canShare: true,
            },
        },
        {
            label: 'view-only database record',
            platform: 'standard',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 108,
                postType: 'wp_mem_record',
                canEdit: false,
                canDiscuss: false,
                canShare: false,
            },
        },
        {
            label: 'editable database with createRecord and share',
            platform: 'standard',
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 109,
                postType: 'wp_mem_db',
                canEdit: true,
                canCreateRecord: true,
                canDiscuss: true,
                canShare: true,
            },
        },
        {
            label: 'editable database without createRecord and without share',
            platform: 'standard',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 110,
                postType: 'wp_mem_db',
                canEdit: true,
                canCreateRecord: false,
                canDiscuss: false,
                canShare: false,
            },
        },
        {
            label: 'view-only database for reader',
            platform: 'mac',
            canCreate: false,
            canCreatePost: false,
            canEditPages: false,
            canSetAppearance: true,
            modules: [],
            page: {
                id: 111,
                postType: 'wp_mem_db',
                canEdit: false,
                canCreateRecord: false,
                canDiscuss: false,
                canShare: false,
            },
        },
    ];

    const phpResults = runPhp(
        `
        define('ABSPATH', dirname($argv[1], 3) . '/');
        require ABSPATH . 'wp-mem.php';
        class WP_Post {
            public int $ID;
            public string $post_type;
            public function __construct(int $id, string $post_type) {
                $this->ID = $id;
                $this->post_type = $post_type;
            }
        }
        $GLOBALS['parity_case'] = [];
        function wp_mem_mcp_register() {}
        function wp_mem_mcp_id($d = '') { return []; }
        function wp_mem_mcp_string($d = '', $e = []) { return []; }
        function wp_mem_mcp_list($i = []) { return []; }
        function wp_mem_mcp_object($p = [], $r = []) { return ['type' => 'object', 'properties' => $p]; }
        function wp_has_ability($name) { return true; }
        function get_current_user_id() { return 42; }
        function get_post_type_object($type) {
            return (object) ['cap' => (object) ['create_posts' => 'create_' . $type . 's']];
        }
        function current_user_can($cap, ...$args) {
            $c = $GLOBALS['parity_case'];
            if ($cap === 'create_pages') return !empty($c['canCreate']);
            if ($cap === 'create_posts') return !empty($c['canCreatePost']);
            if ($cap === 'edit_pages') return !empty($c['canEditPages']);
            if ($cap === 'edit_post') return !empty($c['page']['canEdit']);
            return false;
        }
        function get_post($id) {
            $page = $GLOBALS['parity_case']['page'] ?? null;
            if (!$page || (int) $page['id'] !== (int) $id) return null;
            return new WP_Post((int) $page['id'], (string) $page['postType']);
        }
        function wp_mem_entry_module_order() {
            return $GLOBALS['parity_case']['modules'] ?? [];
        }
        function wp_mem_account_check_current_user() {
            return !empty($GLOBALS['parity_case']['canSetAppearance']);
        }
        function wp_mem_tree_resolve_wiki_homes($user_id = 0) {
            if (empty($GLOBALS['parity_case']['hasAccessibleWiki'])) {
                return [];
            }
            return [
                ['id' => 900, 'title' => 'Engineering Handbook', 'kind' => 'home', 'route' => ['view' => 'read', 'id' => 900]],
            ];
        }
        function wp_mem_databases_can_edit_post($post) {
            return !empty($GLOBALS['parity_case']['page']['canEdit']);
        }
        function wp_mem_databases_can_create_record($post) {
            return !empty($GLOBALS['parity_case']['page']['canCreateRecord']);
        }
        function wp_mem_document_can_edit($post) {
            return !empty($GLOBALS['parity_case']['page']['canEdit']);
        }
        function wp_mem_sharing_access_matrix($page_id, $user_id) {
            $page = $GLOBALS['parity_case']['page'] ?? [];
            return [
                'controls' => [
                    'edit' => !empty($page['canEdit']),
                    'discuss' => !empty($page['canDiscuss']),
                    'share' => !empty($page['canShare']),
                ],
            ];
        }
        function wp_mem_commands_stripos($haystack, $needle) {
            return stripos((string) $haystack, (string) $needle);
        }

        require $argv[1];

        $cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($cases as $case) {
            $GLOBALS['parity_case'] = $case;
            $input = ['platform' => $case['platform']];
            if (!empty($case['page'])) {
                $input['pageId'] = (int) $case['page']['id'];
            }
            $res = wp_mem_mcp_navigation_get_workspace_help($input);
            $out[] = [
                'label' => $case['label'],
                'topics' => $res['topics'],
            ];
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        cases,
        [navigationPhp]
    );

    for (let i = 0; i < cases.length; i += 1) {
        const c = cases[i];
        const page = c.page;
        const isDatabase = page?.postType === 'wp_mem_db';
        const isRecord = page?.postType === 'wp_mem_record';
        const jsTopics = buildHelpTopics({
            canCreate: c.canCreate,
            canCreatePost: c.canCreatePost,
            canEditPages: c.canEditPages,
            canSetAppearance: c.canSetAppearance,
            hasAccessibleWiki: Boolean(c.hasAccessibleWiki),
            modules: c.modules,
            isMac: c.platform === 'mac',
            pageContext: page
                ? {
                      objectType: isDatabase ? 'database' : isRecord ? 'record' : page.postType === 'post' ? 'post' : 'page',
                      isDatabase,
                      isRecord,
                      mode: isDatabase ? 'view' : 'read',
                      canEdit: page.canEdit,
                      canCreateRecord: page.canCreateRecord,
                      canDiscuss: page.canDiscuss,
                      canShare: page.canShare,
                  }
                : null,
        }).map(normalizeTopic);

        const phpTopics = phpResults[i].topics.map(normalizeTopic);
        assert.deepStrictEqual(phpTopics, jsTopics, `Help topic parity mismatch for case: ${c.label}`);
    }

    // Also verify create/edit screen modes directly across shared.php and commands.mjs.
    const editorModeCases = [
        {
            label: 'create page mode',
            options: {
                canCreate: true,
                canCreatePost: true,
                canEditPages: true,
                isMac: false,
                pageContext: { objectType: 'page', mode: 'create', canEdit: true },
            },
        },
        {
            label: 'create post mode',
            options: {
                canCreate: true,
                canCreatePost: true,
                canEditPages: true,
                isMac: true,
                pageContext: { objectType: 'post', mode: 'create', canEdit: true },
            },
        },
        {
            label: 'edit page mode',
            options: {
                canCreate: true,
                canEditPages: true,
                isMac: false,
                pageContext: { objectType: 'page', mode: 'edit', canEdit: true, canDiscuss: true, canShare: true },
            },
        },
        {
            label: 'edit record mode',
            options: {
                canCreate: true,
                canEditPages: true,
                isMac: true,
                pageContext: {
                    objectType: 'record',
                    isRecord: true,
                    mode: 'edit',
                    canEdit: true,
                    canDiscuss: true,
                    canShare: false,
                },
            },
        },
    ];

    const phpEditorModeResults = runPhp(
        `
        define('ABSPATH', dirname($argv[1], 2) . '/');
        require $argv[1];
        $cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($cases as $case) {
            $out[] = wp_mem_shared_build_help_topics($case['options']);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        editorModeCases,
        [sharedPhp]
    );

    for (let i = 0; i < editorModeCases.length; i += 1) {
        const jsTopics = buildHelpTopics(editorModeCases[i].options);
        assert.deepStrictEqual(
            phpEditorModeResults[i],
            jsTopics,
            `Shared help builder mismatch for ${editorModeCases[i].label}`
        );
    }
});

test('#39 help filters match across PHP and JS and keep the active plugin version even without matches', () => {
    const queries = ['', 'editing', 'wiki', 'column type mapping', '⌘K', 'Ctrl+Shift+U', 'dark', 'billing'];
    const phpQueryResults = runPhp(
        `
        define('ABSPATH', dirname($argv[1], 3) . '/');
        define('WP_MEM_VERSION', '9.9.9-test');
        require ABSPATH . 'wp-mem.php';
        function wp_mem_mcp_register() {}
        function wp_mem_mcp_id($d = '') { return []; }
        function wp_mem_mcp_string($d = '', $e = []) { return []; }
        function wp_mem_mcp_list($i = []) { return []; }
        function wp_mem_mcp_object($p = [], $r = []) { return ['type' => 'object', 'properties' => $p]; }
        function wp_has_ability($name) { return true; }
        function get_current_user_id() { return 1; }
        function get_post_type_object($type) {
            return (object) ['cap' => (object) ['create_posts' => 'create_' . $type . 's']];
        }
        function current_user_can($cap) { return true; }
        function get_post($id) { return null; }
        function wp_mem_entry_module_order() { return []; }
        function wp_mem_account_check_current_user() { return true; }
        function wp_mem_commands_stripos($haystack, $needle) {
            return function_exists('mb_stripos') ? mb_stripos((string) $haystack, (string) $needle) : stripos((string) $haystack, (string) $needle);
        }
        require $argv[1];
        $queries = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($queries as $q) {
            $platform = str_contains($q, '⌘') ? 'mac' : 'standard';
            $res = wp_mem_mcp_navigation_get_workspace_help(['query' => $q, 'platform' => $platform]);
            $out[] = [
                'query' => $q,
                'platform' => $platform,
                'version' => $res['pluginVersion'] ?? null,
                'ids' => array_column($res['topics'], 'id'),
            ];
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        queries,
        [navigationPhp]
    );

    for (const row of phpQueryResults) {
        assert.equal(row.version, '9.9.9-test');
        const jsTopics = buildHelpTopics({
            canCreate: true,
            canCreatePost: true,
            canEditPages: true,
            canSetAppearance: true,
            isMac: row.platform === 'mac',
        });
        const jsIds = filterHelpTopics(jsTopics, row.query).map((t) => t.id);
        assert.deepStrictEqual(
            row.ids,
            jsIds,
            `Help query filter mismatch for query=${JSON.stringify(row.query)} platform=${row.platform}`
        );
    }
});

test('#471 route regexes, return-hash sanitization, saved view IDs, and calendar months match between PHP and JS', () => {
    const patternNames = Object.keys(WORKSPACE_MANIFEST.routes.patterns);
    const phpPatterns = runPhp(
        `
        define('ABSPATH', dirname($argv[1], 2) . '/');
        require $argv[1];
        $names = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($names as $name) {
            $out[$name] = wp_mem_shared_route_pattern($name);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        patternNames,
        [sharedPhp]
    );
    for (const name of patternNames) {
        assert.equal(phpPatterns[name], routePattern(name), `Route pattern string mismatch for ${name}`);
    }

    const hashMatrix = [
        // Valid workspace routes
        '#/home',
        '#/read/42',
        '#/edit/9',
        '#/new',
        '#/new-post',
        '#/inbox',
        '#/wiki',
        '#/databases',
        '#/trash',
        '#/database/4',
        '#/database/4/view_board',
        '#/database/4/view-Ab3_9',
        '#/database/4/' + 'v'.repeat(64),
        '#/database/4?month=2027-01',
        '#/database/4/view_calendar?month=2026-12',
        '#/database/4/view_calendar?month=0001-01',
        // Valid document anchors
        '#section-1',
        '#block-b-a1b2c3d4e5',
        '#heading_2.1',
        '#section%202',
        '#a:b',
        '#' + 'a'.repeat(128),
        // Invalid workspace routes and unsafe payloads
        '',
        'home',
        '#',
        '#/',
        '#/read/0',
        '#/read/-1',
        '#/read/42/extra',
        '#/Read/42',
        '#/database/0',
        '#/database/4/',
        '#/database/4/bad.view',
        '#/database/4/' + 'v'.repeat(65),
        '#/database/4/..%2Fsecret',
        '#/database/4/a/b',
        '#/database/4?month=0000-01',
        '#/database/4?month=2026-00',
        '#/database/4?month=2026-13',
        '#/database/4?month=2026-6',
        '#/database/4?month=2026-06-01',
        '#/database/4?foo=bar',
        '#/read/42?month=2027-01',
        '#/read/42\n',
        '#/read/42\r\nLocation: https://evil.test',
        '#<script>',
        '#"quote"',
        "#'single'",
        '#\\backslash',
        '#' + 'a'.repeat(129),
        '#bad space',
        '  #/read/42  ',
    ];

    const phpHashes = runPhp(
        `
        define('ABSPATH', dirname($argv[1], 3) . '/');
        require $argv[1];
        $hashes = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($hashes as $hash) {
            $out[] = wp_mem_feature_18_sanitize_return_hash($hash);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        hashMatrix,
        [feature18Php]
    );

    for (let i = 0; i < hashMatrix.length; i += 1) {
        const raw = hashMatrix[i];
        const jsSanitized = sanitizeContrastReturnHash(raw);
        assert.equal(
            phpHashes[i],
            jsSanitized,
            `Return hash sanitization mismatch between features/18.php and src/content/18.mjs for ${JSON.stringify(raw)}`
        );

        // Verify workspace `#/...` hashes accepted by PHP also parse cleanly in src/admin/boot.mjs.
        if (phpHashes[i].startsWith('#/')) {
            const parsed = parseRoute(phpHashes[i]);
            if (phpHashes[i] !== '#/home') {
                assert.notDeepStrictEqual(
                    parsed,
                    { view: 'home', id: 0 },
                    `Hash ${JSON.stringify(phpHashes[i])} was accepted by PHP but rejected by boot.mjs parseRoute()`
                );
            }
            if (phpHashes[i].includes('?month=')) {
                assert.ok(parsed.month, `Expected boot.mjs parseRoute() to extract calendar month from ${phpHashes[i]}`);
            }
        }
    }

    // Verify savedView ID validation parity across includes/databases.php and src/admin/boot.mjs.
    const viewIdMatrix = [
        'view_board',
        'view-Ab3_9',
        'a',
        'v'.repeat(64),
        'v'.repeat(65),
        '',
        'bad.view',
        '../secret',
        'a/b',
        'view\n',
        '<script>',
        'with space',
    ];

    const phpViewIds = runPhp(
        `
        define('ABSPATH', dirname($argv[1]) . '/');
        function add_action() {}
        function wp_mem_entry_workspace_url() { return 'https://example.test/'; }
        require $argv[1];
        $ids = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($ids as $id) {
            $out[] = [
                'safe' => wp_mem_databases_is_safe_view_id($id),
                'link' => wp_mem_databases_view_link(42, $id),
            ];
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        viewIdMatrix,
        [databasesPhp]
    );

    for (let i = 0; i < viewIdMatrix.length; i += 1) {
        const id = viewIdMatrix[i];
        const origin = normalizeRecordOrigin({ dbId: 42, savedView: id });
        const jsSafe = Boolean(origin?.savedView);
        assert.equal(phpViewIds[i].safe, jsSafe, `Saved view ID validation mismatch for ${JSON.stringify(id)}`);
        const expectedLink = jsSafe ? `https://example.test/#/database/42/${id}` : 'https://example.test/#/database/42';
        assert.equal(phpViewIds[i].link, expectedLink, `Saved view link mismatch for ${JSON.stringify(id)}`);
    }

    // Verify calendar month validation parity across PHP shared regex, boot.mjs, and databases.mjs.
    const monthMatrix = [
        '2027-01',
        '2026-12',
        '0001-01',
        '9999-12',
        '  2027-05  ',
        '',
        '0000-01',
        '2026-00',
        '2026-13',
        '2026-6',
        '2026-06-01',
        '2027-01\n',
        '../2026-06',
    ];

    const phpMonths = runPhp(
        `
        define('ABSPATH', dirname($argv[1], 2) . '/');
        require $argv[1];
        $months = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $regex = wp_mem_shared_route_regex('calendarMonth');
        $out = [];
        foreach ($months as $raw) {
            $trimmed = is_string($raw) ? trim($raw) : '';
            $out[] = (is_string($raw) && 1 === preg_match($regex, $trimmed)) ? $trimmed : '';
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        monthMatrix,
        [sharedPhp]
    );

    for (let i = 0; i < monthMatrix.length; i += 1) {
        const raw = monthMatrix[i];
        assert.equal(phpMonths[i], bootNormalizeCalendarMonth(raw), `Calendar month parity mismatch (boot.mjs) for ${JSON.stringify(raw)}`);
        assert.equal(phpMonths[i], dbNormalizeCalendarMonth(raw), `Calendar month parity mismatch (databases.mjs) for ${JSON.stringify(raw)}`);
    }
});

test('#471 database layout selection and embed layout normalization match identically between PHP and JS', () => {
    const layouts = [
        'table',
        'list',
        'grid',
        'gallery',
        'board',
        'calendar',
        'TABLE',
        '  Board  ',
        ' Gallery ',
        'Calendar',
        'kanban',
        'unknown',
        '',
        null,
        123,
        false,
    ];
    const typeSets = [
        [],
        ['text'],
        ['status'],
        ['date'],
        ['status', 'date'],
        ['STATUS', 'text'],
        [' Date '],
        ['number', 'boolean', 'person'],
    ];

    const phpResults = runPhp(
        `
        define('ABSPATH', dirname($argv[1]) . '/');
        function add_action() {}
        require $argv[1];
        $payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $embed = [];
        foreach ($payload['layouts'] as $layout) {
            $embed[] = wp_mem_databases_normalize_embed_layout($layout);
        }
        $resolved = [];
        foreach ($payload['layouts'] as $layout) {
            $row = [];
            foreach ($payload['typeSets'] as $types) {
                $schema = array_map(static fn($t) => ['id' => 'f_' . $t, 'type' => $t], $types);
                $row[] = wp_mem_databases_resolve_layout($layout, $schema);
            }
            $resolved[] = $row;
        }
        echo json_encode(['embed' => $embed, 'resolved' => $resolved], JSON_THROW_ON_ERROR);
        `,
        { layouts, typeSets },
        [databasesPhp]
    );

    for (let i = 0; i < layouts.length; i += 1) {
        const layout = layouts[i];
        assert.equal(
            phpResults.embed[i],
            normalizeEmbedLayout(layout),
            `Embed layout normalization mismatch for layout=${JSON.stringify(layout)}`
        );

        for (let j = 0; j < typeSets.length; j += 1) {
            const types = typeSets[j];
            const jsResolved = chooseLayout({ layout, types });
            assert.equal(
                phpResults.resolved[i][j],
                jsResolved,
                `Layout resolution mismatch for layout=${JSON.stringify(layout)} types=${JSON.stringify(types)}`
            );
        }
    }
});
