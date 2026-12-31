import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { createWorkspace } from '../src/admin/boot.mjs';
import {
    classifySidebarSection,
    databaseNavigation,
    disclosureKeyAction,
    emptyDraftLabel,
    wikiRootOption,
    favoriteRows,
    hasEffectiveSharing,
    pageRowParts,
    personalSectionNote,
    recentPageControls,
    recentPageLabel,
    reconcileRecents,
    recordRecentVisit,
    reconcileTreeRefresh,
    reduceSidebarTree,
    setPinState,
    sharingLabel,
    sidebarRows,
    treeAccessDenied,
    toggleBranchState,
} from '../src/admin/tree.mjs';
import { listRecentPages, recordPageVisit } from '../src/navigation/32.mjs';
import { visibleWikiShortcuts, wikiCommandItems, wikiEmptyNotice, wikiShortcutFocusTarget } from '../src/admin/wiki.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/tree');

test('#32 Home and Recent keep the full title separate from the sharing suffix (#447, #448)', () => {
    const title = 'Workshop · ' + 'September'.repeat(20) + ' · Shared';
    const item = { title, status: 'draft', hasShares: false };
    assert.deepEqual(pageRowParts(item), { title, suffix: '' });
    assert.deepEqual(pageRowParts(item, { recent: true }), { title, suffix: ' · Not shared' });
    assert.equal(recentPageLabel(item), title + ' · Not shared');
    assert.deepEqual(pageRowParts({ title: '', status: 'publish' }, { recent: true }), {
        title: '(Untitled)', suffix: '',
    });
});

test('#32 Home Pages and Recently visited identify empty drafts without dropping sharing status (#453, #456)', () => {
    const title = 'Venue delivery follow-up · ' + 'Monday'.repeat(16);
    const emptyUnshared = { title, status: 'draft', hasShares: false, isEmptyDraft: true };
    const emptyShared = { title, status: 'draft', hasShares: true, isEmptyDraft: true };
    const populatedDraft = { title, status: 'draft', hasShares: false, isEmptyDraft: false };

    assert.equal(emptyDraftLabel(emptyUnshared), 'Empty draft');
    assert.equal(emptyDraftLabel(populatedDraft), '');
    assert.equal(emptyDraftLabel({ title, status: 'publish', isEmptyDraft: true }), '');
    assert.equal(emptyDraftLabel({ title, status: 'private', isEmptyDraft: true }), '');
    assert.equal(emptyDraftLabel({ title, postType: 'wp_mem_record', status: 'draft', isEmptyDraft: true }), '');

    assert.deepEqual(pageRowParts(emptyUnshared), { title, suffix: '' }, 'Sidebar Personal/Shared stays title-only; Sidebar Recent keeps only sharing status for narrow width.');
    assert.deepEqual(pageRowParts(emptyUnshared, { recent: true }), { title, suffix: ' · Not shared' });

    assert.deepEqual(pageRowParts(emptyUnshared, { emptyDraft: true }), { title, suffix: ' · Empty draft' });
    assert.deepEqual(pageRowParts(emptyShared, { emptyDraft: true }), { title, suffix: ' · Empty draft' });
    assert.deepEqual(pageRowParts(populatedDraft, { emptyDraft: true }), { title, suffix: '' });
    assert.deepEqual(pageRowParts({ title, status: 'publish', isEmptyDraft: false }, { emptyDraft: true }), { title, suffix: '' });

    assert.deepEqual(pageRowParts(emptyUnshared, { recent: true, emptyDraft: true }), {
        title, suffix: ' · Empty draft · Not shared',
    }, 'Home Recently visited and recentPageLabel combine Empty draft with sharing status while preserving full title.');
    assert.deepEqual(pageRowParts(emptyShared, { recent: true, emptyDraft: true }), {
        title, suffix: ' · Empty draft · Shared',
    });
    assert.deepEqual(pageRowParts(populatedDraft, { recent: true, emptyDraft: true }), {
        title, suffix: ' · Not shared',
    });
    assert.deepEqual(pageRowParts({ title: '', status: 'draft', hasShares: false, isEmptyDraft: true }, { recent: true, emptyDraft: true }), {
        title: '(Untitled)', suffix: ' · Empty draft · Not shared',
    });
    assert.equal(recentPageLabel(emptyUnshared), title + ' · Empty draft · Not shared');
    assert.equal(recentPageLabel(emptyShared), title + ' · Empty draft · Shared');
    assert.equal(recentPageLabel({ title, status: 'private', visibility: 'internal', hasShares: false, isEmptyDraft: false }), title + ' · Internal');

    const controls = recentPageControls([
        { id: 13, title: 'Handoff', status: 'draft', hasShares: true, isEmptyDraft: true },
        { id: 14, title: 'Handoff', status: 'draft', hasShares: true, isEmptyDraft: false },
    ], () => {});
    assert.deepEqual(controls.map(item => item.title), ['Handoff · Empty draft · Shared', 'Handoff · Shared']);
});

test('#32 server tree pages and recents reuse #446 emptiness logic across empty, media, non-draft, record and denied cases (#453, #456)', () => {
    const commandsFile = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const result = runPhp('../includes/tree.php', `
        require ${JSON.stringify(commandsFile)};
        class WP_Post {
            public $ID;
            public $post_type;
            public $post_title;
            public $post_status;
            public $post_content = '';
            public $post_author = 1;
            public $post_password = '';
            public $post_parent = 0;
            public $menu_order = 0;
            public function __construct(array $props) {
                foreach ($props as $k => $v) {
                    $this->$k = $v;
                }
            }
        }
        define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        function get_post_meta($id, $key, $single = false) { return ''; }
        function apply_filters($name, $value) { return $value; }
        function wp_mem_permissions_record_db_id($id) {
            return $GLOBALS['input']['recordIds'][$id] ?? 0;
        }
        function wp_mem_permissions_filter_blocks_for_viewer($content, $user_id = 0, $document = null) {
            // Simulate stripping a private media block for reader (user 3) while keeping it for author (user 1).
            if ((int) $user_id === 3 && str_contains($content, 'data-private-att="99"')) {
                return '';
            }
            return $content;
        }
        function user_can() { return false; }

        $readable = [];
        $documents = [];
        $docIds = [];
        foreach ($input['posts'] as $entry) {
            $post = new WP_Post($entry);
            $readable[$post->ID] = $post;
            if ($post->post_type !== 'wp_mem_record') {
                $documents[] = $post;
                if ($post->post_type === 'page') {
                    $docIds[$post->ID] = true;
                }
            }
        }
        $visits = array_map(fn($id, $i) => ['id' => $id, 'visitedAt' => 100 - $i], $input['visitIds'], array_keys($input['visitIds']));

        $authorPages = wp_mem_tree_serialize_pages($documents, $docIds, 1);
        $authorRecents = wp_mem_tree_resolve_recents($visits, $readable, 1);
        $readerPages = wp_mem_tree_serialize_pages($documents, $docIds, 3);
        $readerRecents = wp_mem_tree_resolve_recents($visits, $readable, 3);

        echo json_encode([
            'authorPages' => array_column($authorPages, 'isEmptyDraft', 'id'),
            'authorRecents' => array_column($authorRecents['items'], 'isEmptyDraft', 'id'),
            'authorStoredIds' => array_column($authorRecents['stored'], 'id'),
            'readerPages' => array_column($readerPages, 'isEmptyDraft', 'id'),
            'readerRecents' => array_column($readerRecents['items'], 'isEmptyDraft', 'id'),
        ], JSON_THROW_ON_ERROR);
    `, {
        recordIds: { 10: 500 },
        visitIds: [999, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11],
        posts: [
            { ID: 1, post_type: 'page', post_title: 'Blank draft', post_status: 'draft', post_content: '' },
            { ID: 2, post_type: 'page', post_title: 'Empty paragraph draft', post_status: 'draft', post_content: '<!-- wp:paragraph --><p>&nbsp;<br></p><!-- /wp:paragraph -->' },
            { ID: 3, post_type: 'page', post_title: 'Populated draft', post_status: 'draft', post_content: '<p>Working instructions.</p>' },
            { ID: 4, post_type: 'page', post_title: 'Media draft', post_status: 'draft', post_content: '<img src="/diagram.png" alt="">' },
            { ID: 5, post_type: 'page', post_title: 'Dynamic block draft', post_status: 'draft', post_content: '<!-- wp:wp-mem/database {"id":5} /-->' },
            { ID: 6, post_type: 'page', post_title: 'Restricted media draft', post_status: 'draft', post_content: '<!-- wp:image {"id":99} --><figure data-private-att="99"><img src="/secret.png" alt=""></figure><!-- /wp:image -->' },
            { ID: 7, post_type: 'page', post_title: 'Empty published', post_status: 'publish', post_content: '' },
            { ID: 8, post_type: 'page', post_title: 'Empty private', post_status: 'private', post_content: '' },
            { ID: 9, post_type: 'post', post_title: 'Empty post draft', post_status: 'draft', post_content: '  \n\t ' },
            { ID: 10, post_type: 'wp_mem_record', post_title: 'Draft record', post_status: 'draft', post_content: '' },
            { ID: 11, post_type: 'page', post_title: 'Pending empty', post_status: 'pending', post_content: '' },
        ],
    });

    // Denied ID 999 is dropped before returning any status.
    assert.equal(result.authorStoredIds.includes(999), false);
    assert.deepEqual(result.authorPages, {
        1: true, 2: true, 3: false, 4: false, 5: false, 6: false, 7: false, 8: false, 9: true, 11: false,
    });
    assert.deepEqual(result.authorRecents, {
        1: true, 2: true, 3: false, 4: false, 5: false, 6: false, 7: false, 8: false, 9: true, 10: false, 11: false,
    });
    assert.equal(result.readerPages[6], true, 'Viewer 3 cannot see restricted attachment 99, so draft 6 evaluates as empty without leaking the attachment.');
    assert.equal(result.readerRecents[6], true);
});

test('#32 draft sharing reflects active grants and links independently of the viewer’s sidebar section (#444, #445)', () => {
    const draft = { id: 1, title: 'Plan', status: 'draft', section: 'shared' };
    assert.equal(recentPageLabel({ ...draft, hasShares: false }), 'Plan · Not shared');
    assert.equal(recentPageLabel({ ...draft, hasShares: true }), 'Plan · Shared');
    assert.match(sharingLabel({ ...draft, hasShares: false }, { detail: true }), /owner and workspace editors/);
    assert.match(sharingLabel({ ...draft, hasShares: true }, { detail: true }), /directly or by link/);
    assert.equal(recentPageLabel({ ...draft, status: 'private', hasShares: false }), 'Plan · Not shared');
    assert.equal(recentPageLabel({ ...draft, status: 'private', visibility: 'internal', hasShares: false }), 'Plan · Internal');
    assert.equal(recentPageLabel({ ...draft, status: 'publish', hasShares: false }), 'Plan');
    assert.equal(recentPageLabel(draft), 'Plan');
    assert.equal(sharingLabel({ ...draft, postType: 'wp_mem_record', hasShares: false }), '');
});

test('#32 Recent checks grants against the author and drops inaccessible visits before returning any status (#444)', () => {
    const result = runPhp('../includes/tree.php', `
        function wp_strip_all_tags($text) { return strip_tags($text); }
        function apply_filters($name, $value) { return $value; }
        function wp_mem_sharing_get_grants($id) {
            return $id === 8 ? [['user_id' => 3, 'level' => 'view']] : [];
        }
        class WP_Post {
            public function __construct(object $props) {
                foreach ($props as $key => $value) {
                    $this->$key = $value;
                }
            }
        }
        $readable = [];
        foreach ([7, 8] as $id) {
            $readable[$id] = new WP_Post((object) [
                'ID' => $id, 'post_author' => 1, 'post_status' => 'draft',
                'post_type' => 'page', 'post_title' => 'Plan ' . $id,
            ]);
        }
        echo json_encode(wp_mem_tree_resolve_recents($input, $readable, 3));
    `, [{ id: 9, visitedAt: 3 }, { id: 8, visitedAt: 2 }, { id: 7, visitedAt: 1 }]);
    assert.deepEqual(result.stored, [{ id: 8, visitedAt: 2 }, { id: 7, visitedAt: 1 }]);
    assert.deepEqual(result.items.map(item => [item.id, item.section, item.hasShares]), [
        [8, 'shared', true],
        [7, 'shared', false],
    ]);
});

test('#68 empty Inbox menu opens only the supplied readable visits in server order (#442)', () => {
    const opened = [];
    const open = id => opened.push(id);
    assert.deepEqual(recentPageControls(undefined, open), []);
    assert.deepEqual(recentPageControls([], open), []);
    const controls = recentPageControls([
        { id: 13, title: 'Handoff', status: 'draft', hasShares: true },
        { id: 6, title: 'Guide', status: 'publish' },
    ], open);
    assert.deepEqual(controls.map(item => item.title), ['Handoff · Shared', 'Guide']);
    controls[1].onClick();
    assert.deepEqual(opened, [6]);
});

function runPhp(relativePath, code, payload) {
    const file = fileURLToPath(new URL(relativePath, import.meta.url));
    return JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                function absint($v) { return abs((int) $v); }
                function __($t) { return $t; }
                function add_action() {}
                function add_filter() {}
                require dirname($argv[1]) . '/permissions.php';
                require $argv[1];
                $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                ${code}
                `,
                file,
            ],
            { input: JSON.stringify(payload), encoding: 'utf8' }
        )
    );
}

test('#29 disclosureKeyAction coordinates Right/Left keys in LTR and RTL without firing on leaves or modified keys', () => {
    assert.equal(disclosureKeyAction({ key: 'ArrowRight', hasChildren: true, expanded: false }), 'expand');
    assert.equal(disclosureKeyAction({ key: 'ArrowRight', hasChildren: true, expanded: true }), null);
    assert.equal(disclosureKeyAction({ key: 'ArrowLeft', hasChildren: true, expanded: true }), 'collapse');
    assert.equal(disclosureKeyAction({ key: 'ArrowLeft', hasChildren: true, expanded: false }), null);
    assert.equal(disclosureKeyAction({ key: 'ArrowRight', hasChildren: false, expanded: false }), null);
    assert.equal(disclosureKeyAction({ key: 'ArrowRight', hasChildren: true, expanded: false, altKey: true }), null);
    assert.equal(disclosureKeyAction({ key: 'ArrowLeft', hasChildren: true, expanded: true, ctrlKey: true }), null);
    assert.equal(disclosureKeyAction({ key: 'ArrowLeft', hasChildren: true, expanded: false, dir: 'rtl' }), 'expand');
    assert.equal(disclosureKeyAction({ key: 'ArrowRight', hasChildren: true, expanded: true, dir: 'rtl' }), 'collapse');
});

test('#29 collapsing an auto-expanded parent hides its active child without saving the opposite preference', () => {
    const pages = [
        { id: 1, title: 'Engineering', parent: 0 },
        { id: 2, title: 'API Guide', parent: 1 },
    ];

    const autoExpanded = sidebarRows({ pages, current: 2, expanded: [] });
    assert.deepEqual(autoExpanded, [
        { id: 1, depth: 0, active: false, expanded: true },
        { id: 2, depth: 1, active: true, expanded: false },
    ], 'Direct navigation auto-expands parent 1 even when saved expanded is empty.');

    const afterCollapse = toggleBranchState({ expanded: [], collapsed: [], pageId: 1, isOpen: true });
    assert.deepEqual(afterCollapse, { expanded: [], collapsed: [1], open: false }, 'User clicks Collapse on auto-expanded parent 1 -> must NOT save [1] and must collapse immediately.');

    const collapsedRows = sidebarRows({
        pages,
        current: 2,
        expanded: afterCollapse.expanded,
        collapsed: afterCollapse.collapsed,
    });
    assert.deepEqual(collapsedRows, [{ id: 1, depth: 0, active: false, expanded: false }]);

    const afterExpand = toggleBranchState({
        expanded: afterCollapse.expanded,
        collapsed: afterCollapse.collapsed,
        pageId: 1,
        isOpen: false,
    });
    assert.deepEqual(afterExpand, { expanded: [1], collapsed: [], open: true });
    assert.deepEqual(
        sidebarRows({ pages, current: 2, expanded: afterExpand.expanded, collapsed: afterExpand.collapsed }),
        [
            { id: 1, depth: 0, active: false, expanded: true },
            { id: 2, depth: 1, active: true, expanded: false },
        ]
    );
});

test('#29 first save of a new subpage updates shell route to the saved page ID without remounting', async () => {
    let hash = '#/new/10';
    let href = 'https://example.test/workspace/' + hash;
    const historyCalls = [];
    const win = {
        location: {
            origin: 'https://example.test',
            get hash() {
                return hash;
            },
            get href() {
                return href;
            },
        },
        history: {
            pushState(_s, _t, url) {
                historyCalls.push({ method: 'pushState', url });
                const parsed = new URL(url, href);
                href = parsed.href;
                hash = parsed.hash;
            },
            replaceState(_s, _t, url) {
                historyCalls.push({ method: 'replaceState', url });
                const parsed = new URL(url, href);
                href = parsed.href;
                hash = parsed.hash;
            },
        },
        addEventListener() {},
    };
    const root = { ownerDocument: { defaultView: win } };
    const app = createWorkspace(root, {}, async () => ({}));
    let mountCount = 0;
    app.register('new', () => {
        mountCount += 1;
    });
    app.register('edit', () => {
        mountCount += 1;
    });
    await app.start();
    assert.deepEqual(app.route, { view: 'new', id: 10 });
    assert.equal(mountCount, 1);

    const savedEvents = [];
    const routeEvents = [];
    app.on('saved', (next) => savedEvents.push(next));
    app.on('route', (next) => routeEvents.push(next));

    app.saved(11);
    assert.deepEqual(app.route, { view: 'edit', id: 11 });
    assert.equal(win.location.hash, '#/edit/11');
    assert.deepEqual(savedEvents, [{ view: 'edit', id: 11 }]);
    assert.deepEqual(routeEvents, [{ view: 'edit', id: 11 }]);
    assert.equal(mountCount, 1, 'First save must update route without remounting the editor view');
});

test('#30 the Personal tooltip fallback matches the role guidance provided by WordPress', () => {
    const note = runPhp('../includes/tree.php', 'echo json_encode(wp_mem_tree_personal_section_note());', {});
    assert.equal(personalSectionNote, note);
    assert.match(note, /Unshared drafts and private items.*Administrators and Editors.*WordPress role/i);
});

test('#30 effective sharing counts active links, drops expired/revoked links and preserves independent grants', () => {
    const now = 1_700_000_000;
    const draft = { id: 42, status: 'draft', authorId: 1 };

    assert.equal(classifySidebarSection({ page: draft, viewerId: 1, grants: [], links: [], now }), 'personal');

    const activeLink = { id: 'lnk_1', page_id: 42, level: 'view', expires_at: now + 3600, revoked_at: 0 };
    const expiredLink = { id: 'lnk_2', page_id: 42, level: 'view', expires_at: now - 10, revoked_at: 0 };
    const revokedLink = { id: 'lnk_3', page_id: 42, level: 'view', expires_at: 0, revoked_at: now - 5 };
    const redeemedGrant = {
        id: 'grt_1',
        page_id: 42,
        user_id: 3,
        level: 'view',
        link_id: 'lnk_1',
        expires_at: now + 3600,
        revoked_at: 0,
    };
    const independentGrant = {
        id: 'grt_2',
        page_id: 42,
        user_id: 4,
        level: 'view',
        source: 'direct',
        expires_at: 0,
        revoked_at: 0,
    };

    assert.equal(hasEffectiveSharing({ grants: [], links: [activeLink], ownerId: 1, pageId: 42, now }), true, 'Active unredeemed link moves page to Shared immediately.');
    assert.equal(classifySidebarSection({ page: draft, viewerId: 1, grants: [], links: [activeLink], now }), 'shared');

    assert.equal(classifySidebarSection({ page: draft, viewerId: 1, grants: [], links: [expiredLink], now }), 'personal');
    assert.equal(classifySidebarSection({ page: draft, viewerId: 1, grants: [], links: [revokedLink], now }), 'personal');

    assert.equal(
        classifySidebarSection({ page: draft, viewerId: 1, grants: [redeemedGrant], links: [activeLink], now }),
        'shared',
        'Redeemed link (grant + active link) is Shared; revoking recipient grant while link remains live stays Shared.'
    );
    assert.equal(
        classifySidebarSection({
            page: draft,
            viewerId: 1,
            grants: [{ ...redeemedGrant, revoked_at: now }],
            links: [activeLink],
            now,
        }),
        'shared'
    );

    assert.equal(
        classifySidebarSection({
            page: draft,
            viewerId: 1,
            grants: [{ ...redeemedGrant, revoked_at: now }],
            links: [{ ...activeLink, revoked_at: now }],
            now,
        }),
        'personal',
        'Revoking link and its link-sourced grant returns to Personal when no independent grant exists.'
    );

    assert.equal(
        classifySidebarSection({
            page: draft,
            viewerId: 1,
            grants: [{ ...redeemedGrant, revoked_at: now }, independentGrant],
            links: [{ ...activeLink, revoked_at: now }, expiredLink],
            now,
        }),
        'shared',
        'Independent direct grant keeps page Shared even after link revocation/expiry.'
    );

    const phpCases = runPhp(
        '../includes/sharing.php',
        `
        $out = [];
        foreach ($input as $name => $case) {
            $out[$name] = wp_mem_sharing_has_active_distribution(
                $case['grants'],
                $case['links'],
                $case['pageId'],
                $case['ownerId'],
                $case['now']
            );
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        {
            none: { grants: [], links: [], pageId: 42, ownerId: 1, now },
            activeLink: { grants: [], links: [activeLink], pageId: 42, ownerId: 1, now },
            expiredLink: { grants: [], links: [expiredLink], pageId: 42, ownerId: 1, now },
            revokedLink: { grants: [], links: [revokedLink], pageId: 42, ownerId: 1, now },
            redeemedLink: { grants: [redeemedGrant], links: [activeLink], pageId: 42, ownerId: 1, now },
            revokedLinkAndGrant: {
                grants: [{ ...redeemedGrant, revoked_at: now }],
                links: [{ ...activeLink, revoked_at: now }],
                pageId: 42,
                ownerId: 1,
                now,
            },
            revokedLinkWithIndependentGrant: {
                grants: [{ ...redeemedGrant, revoked_at: now }, independentGrant],
                links: [{ ...activeLink, revoked_at: now }],
                pageId: 42,
                ownerId: 1,
                now,
            },
        }
    );
    assert.deepEqual(phpCases, {
        none: false,
        activeLink: true,
        expiredLink: false,
        revokedLink: false,
        redeemedLink: true,
        revokedLinkAndGrant: false,
        revokedLinkWithIndependentGrant: true,
    });
});

test('#31 favoriteRows tracks active selection and setPinState handles idempotent unpinning', () => {
    const pinItems = [
        { id: 10, title: 'Index' },
        { id: 11, title: 'Child' },
    ];
    assert.deepEqual(favoriteRows({ pinItems, current: 10 }), [
        { id: 10, title: 'Index', active: true },
        { id: 11, title: 'Child', active: false },
    ]);
    assert.deepEqual(favoriteRows({ pinItems, current: 0 }), [
        { id: 10, title: 'Index', active: false },
        { id: 11, title: 'Child', active: false },
    ]);

    const visible = [10, 11, 12];
    const pinnedOnce = setPinState([10], 11, true, visible);
    assert.deepEqual(pinnedOnce, [10, 11]);
    assert.deepEqual(setPinState(pinnedOnce, 11, true, visible), [10, 11]);
    assert.deepEqual(setPinState(pinnedOnce, 99, true, visible), [10, 11]);

    const unpinnedOnce = setPinState(pinnedOnce, 10, false, visible);
    assert.deepEqual(unpinnedOnce, [11]);
    assert.deepEqual(setPinState(unpinnedOnce, 10, false, visible), [11]);
});

test('#414 (#31) database records resolve in Favorites outside the page tree and drop on deletion, record revocation, or database revocation', () => {
    const phpResult = runPhp(
        '../includes/tree.php',
        `
        class WP_Post {
            public $ID;
            public $post_type;
            public $post_title;
            public $post_status;
            public $post_author;
            public $post_password = '';
            public $post_parent = 0;
            public $menu_order = 0;
            public function __construct(array $props) {
                foreach ($props as $k => $v) {
                    $this->$k = $v;
                }
            }
        }
        define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
        function wp_strip_all_tags($s) { return strip_tags((string) $s); }
        function get_post_meta($id, $key, $single = false) { return ''; }
        function apply_filters($tag, $value) { return $value; }
        function get_current_user_id() { return $GLOBALS['input']['viewerId']; }
        function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
        function wp_mem_permissions_record_db_id($id) {
            $id = $id instanceof WP_Post ? $id->ID : (int) $id;
            return $GLOBALS['recordDbMap'][$id] ?? 0;
        }
        function wp_mem_record_has_parent_access($id, $viewer) {
            return isset($GLOBALS['allowedDbs'][wp_mem_permissions_record_db_id($id)]);
        }
        function is_user_logged_in() { return get_current_user_id() > 0; }
        function user_can($viewer, $cap, $id = 0) {
            if ($cap === 'read') {
                return $viewer === get_current_user_id();
            }
            return $viewer === get_current_user_id() && $cap === 'read_post'
                && (!wp_mem_permissions_record_db_id($id) || isset($GLOBALS['allowedRecords'][$id]));
        }

        $posts = [];
        foreach ($input['posts'] as $entry) {
            $posts[$entry['ID']] = new WP_Post($entry);
        }
        $allowedRecords = array_flip($input['allowedRecordIds']);
        $allowedDbs = array_flip($input['allowedDbIds']);
        $recordDbMap = $input['recordDbMap'];

        $reconciled = wp_mem_tree_resolve_pins_for_user($input['rawPins'], $input['viewerId']);
        $items = $reconciled['pinItems'];
        $visits = array_map(fn($id) => ['id' => $id, 'visitedAt' => 100], [10, 201, 202, 203, 204, 999]);
        $recentPosts = wp_mem_tree_readable_recent_posts($visits, 11, $input['viewerId'], $posts);
        $documents = array_values(array_filter($posts, static fn($p) => $p->post_type !== 'wp_mem_record' && $p->post_status !== 'trash'));
        $docIds = [];
        foreach ($documents as $doc) {
            if ($doc->post_type === 'page') {
                $docIds[$doc->ID] = true;
            }
        }
        $treePages = wp_mem_tree_serialize_pages($documents, $docIds, $input['viewerId']);
        echo json_encode([
            'pins' => $reconciled['pins'],
            'pinItems' => $items,
            'treePageIds' => array_column($treePages, 'id'),
            'recentAndLastIds' => array_keys($recentPosts),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            viewerId: 3,
            rawPins: [10, 201, 201, 202, 203, 204, 11],
            allowedDbIds: [500],
            allowedRecordIds: [201, 203, 204],
            recordDbMap: { 201: 500, 202: 500, 203: 501, 204: 500 },
            posts: [
                { ID: 10, post_type: 'page', post_title: 'Team Handbook', post_status: 'publish', post_author: 1 },
                { ID: 11, post_type: 'page', post_title: 'Q2 Roadmap', post_status: 'publish', post_author: 1 },
                { ID: 201, post_type: 'wp_mem_record', post_title: 'Queue Row <A & B>', post_status: 'publish', post_author: 1 },
                { ID: 202, post_type: 'wp_mem_record', post_title: 'Revoked Record Title', post_status: 'private', post_author: 1 },
                { ID: 203, post_type: 'wp_mem_record', post_title: 'Revoked DB Record Title', post_status: 'private', post_author: 1 },
                { ID: 204, post_type: 'wp_mem_record', post_title: 'Trashed Record Title', post_status: 'trash', post_author: 1 },
            ],
        }
    );

    assert.deepEqual(phpResult.pins, [10, 11]);
    assert.deepEqual(phpResult.recentAndLastIds, [10, 11]);
    assert.deepEqual(phpResult.treePageIds, [10, 11]);
    assert.deepEqual(
        phpResult.pinItems.map((item) => ({ id: item.id, postType: item.postType, title: item.title })),
        [
            { id: 10, postType: 'page', title: 'Team Handbook' },
            { id: 11, postType: 'page', title: 'Q2 Roadmap' },
        ]
    );
    assert.equal(JSON.stringify(phpResult).includes('Queue Row'), false);
    const serialized = JSON.stringify(phpResult);
    assert.equal(serialized.includes('Revoked Record Title'), false);
    assert.equal(serialized.includes('Revoked DB Record Title'), false);
    assert.equal(serialized.includes('Trashed Record Title'), false);

    const rows = favoriteRows({
        pinItems: [
            { id: 10, postType: 'page', title: 'Team Handbook' },
            { id: 201, postType: 'wp_mem_record', title: 'Queue Row <A & B>' },
            { id: 201, postType: 'wp_mem_record', title: 'Queue Row <A & B>' },
        ],
        current: 201,
    });
    assert.deepEqual(rows, [
        { id: 10, postType: 'page', title: 'Team Handbook', active: false },
        { id: 201, postType: 'wp_mem_record', title: 'Queue Row <A & B>', active: true },
    ], 'Client helpers resolve favorite rows directly from pinItems independent of the page tree.');
    assert.deepEqual(setPinState([10], 201, true, [10, 201, 11]), [10, 201]);
    assert.deepEqual(setPinState([10, 201], 201, false, [10, 201, 11]), [10]);
});

test('#32 Recent keeps the full titles of readable pages that start with the same words', () => {
    const prefix = 'Quarterly planning notes for the engineering and customer support teams';
    const first = { id: 1, title: prefix + ' in Europe', visitedAt: 1 };
    const second = { id: 2, title: prefix + ' in Asia', visitedAt: 2 };
    const revoked = { id: 3, title: prefix + ' in Australia', visitedAt: 3 };
    const visits = recordRecentVisit([second, first], revoked);
    assert.deepEqual(reconcileRecents(visits, [1, 2]), [second, first]);
});

test('#32 frozen-time A, B, A visits preserve A, B order across PHP tree helper and JS recent helpers', () => {
    const frozenUnix = 1_700_000_000;
    const frozenIso = '2026-04-10T10:00:00Z';

    // Real PHP wp_mem_tree_record_visit_entries() where B has higher ID (11 > 10).
    const phpResult = runPhp(
        '../includes/tree.php',
        `
        $recents = [];
        $recents = wp_mem_tree_record_visit_entries($recents, $input['a'], $input['now'], 15);
        $recents = wp_mem_tree_record_visit_entries($recents, $input['b'], $input['now'], 15);
        $recents = wp_mem_tree_record_visit_entries($recents, $input['a'], $input['now'], 15);
        $reloaded = wp_mem_tree_normalize_recents($recents, 15);
        echo json_encode([
            'afterVisits' => array_column($recents, 'id'),
            'afterReload' => array_column($reloaded, 'id'),
        ], JSON_THROW_ON_ERROR);
        `,
        { a: 10, b: 11, now: frozenUnix }
    );
    assert.deepEqual(phpResult, {
        afterVisits: [10, 11],
        afterReload: [10, 11],
    });

    let jsRecents = [];
    jsRecents = recordRecentVisit(jsRecents, { id: 10, title: 'Page A', visitedAt: frozenUnix }, 15);
    jsRecents = recordRecentVisit(jsRecents, { id: 11, title: 'Page B', visitedAt: frozenUnix }, 15);
    jsRecents = recordRecentVisit(jsRecents, { id: 10, title: 'Page A', visitedAt: frozenUnix }, 15);
    assert.deepEqual(
        jsRecents.map((item) => item.id),
        [10, 11]
    );
    assert.deepEqual(
        reconcileRecents(jsRecents, [10, 11], 15).map((item) => item.id),
        [10, 11]
    );

    let history = {};
    history = recordPageVisit({ viewerId: 'alice', pageId: 'a', visitedAt: frozenIso, historyByUser: history });
    history = recordPageVisit({ viewerId: 'alice', pageId: 'b', visitedAt: frozenIso, historyByUser: history });
    history = recordPageVisit({ viewerId: 'alice', pageId: 'a', visitedAt: frozenIso, historyByUser: history });
    const listed = listRecentPages({
        viewerId: 'alice',
        pages: [
            { id: 'a', title: 'Page A', readers: ['alice'] },
            { id: 'b', title: 'Page B', readers: ['alice'] },
        ],
        historyByUser: history,
    });
    assert.deepEqual(
        listed.map((item) => item.id),
        ['a', 'b']
    );
});

check(
    81,
    'sidebarRows',
    "Opening Brief expands Project and displays its child one level below it.",
    {
        "pages": [
            {
                "id": 1,
                "title": "Project",
                "parent": 0
            },
            {
                "id": 2,
                "title": "Brief",
                "parent": 1
            }
        ],
        "current": 2,
        "expanded": []
    },
    [
        {
            "id": 1,
            "depth": 0,
            "active": false,
            "expanded": true
        },
        {
            "id": 2,
            "depth": 1,
            "active": true,
            "expanded": false
        }
    ],
);

check(
    81,
    'sidebarRows',
    "A readable page whose parent is absent stays reachable at the top level.",
    {
        "pages": [
            {
                "id": 3,
                "title": "Public",
                "parent": 9
            }
        ],
        "current": 3,
        "expanded": []
    },
    [
        {
            "id": 3,
            "depth": 0,
            "active": true,
            "expanded": false
        }
    ],
);

check(
    81,
    'sidebarRows',
    "A collapsed branch hides descendants when a different root is active.",
    {
        "pages": [
            {
                "id": 1,
                "parent": 0
            },
            {
                "id": 2,
                "parent": 1
            },
            {
                "id": 3,
                "parent": 0
            }
        ],
        "current": 3,
        "expanded": []
    },
    [
        {
            "id": 1,
            "depth": 0,
            "active": false,
            "expanded": false
        },
        {
            "id": 3,
            "depth": 0,
            "active": true,
            "expanded": false
        }
    ],
);

check(
    81,
    'visiblePins',
    "Stale and duplicate favorites disappear without changing pin order.",
    {
        "pins": [
            7,
            2,
            7,
            5
        ],
        "visible": [
            2,
            7
        ]
    },
    [
        7,
        2
    ],
);

test('#29 a delayed wiki refresh applies visibility changes and preserves newer sidebar writes (#496)', () => {
    const snapshot = {
        pages: [{ id: 8 }, { id: 9 }],
        pins: [8], pinItems: [{ id: 8 }], expanded: [8], recents: [{ id: 8 }], wikiHomes: [{ id: 8 }],
    };
    const response = {
        pages: [{ id: 9 }, { id: 12 }],
        pins: [], pinItems: [], expanded: [], recents: [], wikiHomes: [{ id: 9 }],
    };
    assert.deepEqual(reconcileTreeRefresh(snapshot, snapshot, response), response);
    const pin = { pins: [9], pinItems: [{ id: 9 }] };
    assert.deepEqual(reconcileTreeRefresh(snapshot, { ...snapshot, ...pin }, response), { ...response, ...pin }, 'Saving a favorite must not prevent removals from the rest of the response.');
    const saved = { ...pin, expanded: [9], recents: [{ id: 9 }], wikiHomes: [] };
    assert.deepEqual(reconcileTreeRefresh(snapshot, { ...snapshot, ...saved }, response), { ...response, ...saved });
    assert.deepEqual(response.wikiHomes, [{ id: 9 }]);
});

test('#29 temporary tree failures keep navigation available, revoked access clears it (#496)', () => {
    assert.equal(treeAccessDenied(new TypeError('Network unavailable')), false);
    assert.equal(treeAccessDenied({ data: { status: 503 } }), false);
    assert.equal(treeAccessDenied({ data: { status: 403 } }), true);
    assert.equal(treeAccessDenied({ status: 401 }), true);
});

test('#42 only reuse database destinations for transient refreshes within the same workspace revision (#688)', () => {
    const data = { databases: [{ id: 17, title: 'Projects' }] };
    const saved = { revision: 3, data };
    const failed = { error: { data: { status: 503 } } };
    assert.equal(databaseNavigation(failed, null, 3), undefined);
    assert.equal(databaseNavigation(failed, saved, 3), data);
    assert.equal(databaseNavigation({ pending: true }, saved, 3), data);
    assert.equal(databaseNavigation({ error: new TypeError('Offline') }, saved, 3), data);
    assert.equal(databaseNavigation({ error: { status: 401 } }, saved, 3), undefined);
    assert.equal(databaseNavigation({ error: { data: { status: 403 } } }, saved, 3), undefined);
    assert.equal(databaseNavigation(failed, saved, 4), undefined);
    assert.equal(databaseNavigation({ pending: true, data }, saved, 4), undefined);
    const empty = { databases: [] };
    assert.equal(databaseNavigation({ data: empty }, saved, 3), empty);
});

test('#29 sidebar writes survive both completion orders of an ordinary pages-changed read (#496)', () => {
    const snapshot = { pages: [{ id: 8 }], pins: [], pinItems: [], expanded: [], recents: [], wikiHomes: [] };
    const initial = { data: snapshot, revision: 1, epoch: 0, retryId: 0 };
    const data = { ...snapshot, pages: [{ id: 8 }, { id: 9 }] };
    const read = { type: 'loaded', epoch: 0, revision: 2, snapshot, data };
    const fields = {
        pins: [8], pinItems: [{ id: 8 }], expanded: [8], recents: [{ id: 8 }], lastPageId: 8, wikiHomes: [{ id: 8 }],
    };
    const saved = { type: 'patch', epoch: 0, snapshot, fields };
    const during = reduceSidebarTree(initial, saved);
    assert.equal(during.revision, 1, 'A partial write cannot mark the new read as finished');
    assert.deepEqual(during.data, { ...snapshot, ...fields });
    for (const actions of [[saved, read], [read, saved]]) {
        const result = actions.reduce(reduceSidebarTree, initial);
        assert.deepEqual(result.data, { ...data, ...fields });
        assert.equal(result.revision, 2);
    }
    const current = reduceSidebarTree(during, read);
    assert.deepEqual(reduceSidebarTree(current, { ...read, revision: 3, snapshot: current.data }).data, data, 'A subsequent read that started after the writes must still be able to remove them.');
});

test('#29 early visits wait for the full initial tree and expire with the next read (#496)', () => {
    const initial = { epoch: 0, retryId: 0 };
    const fields = { recents: [{ id: 8 }], lastPageId: 8 };
    const pending = reduceSidebarTree(initial, { type: 'patch', epoch: 0, fields });
    assert.equal(pending.data, undefined, 'A partial response cannot stand in for the page list');
    const data = { pages: [{ id: 8 }], recents: [], lastPageId: 0 };
    const read = { type: 'loaded', revision: 1, epoch: 0, data };
    const loaded = reduceSidebarTree(pending, read);
    assert.deepEqual(loaded.data, { ...data, ...fields });
    const temporary = { type: 'failed', revision: 2, epoch: 0, error: { data: { status: 503 } } };
    assert.equal(reduceSidebarTree(loaded, temporary).data, loaded.data);
    assert.deepEqual(reduceSidebarTree(pending, { ...read, snapshot: pending.pendingFields }).data, data, 'A replacement request started after the visit is authoritative.');
});

test('#32 a first-load visit never puts a revoked title back after a full read (#496)', () => {
    const initial = { epoch: 0, retryId: 0 };
    const visible = { id: 8, title: 'Guide' };
    const hidden = { id: 7, title: 'Revoked' };
    const fields = { recents: [visible, hidden], lastPageId: 8 };
    const write = { type: 'patch', epoch: 0, fields };
    const data = { pages: [visible], recents: [visible], lastPageId: 8 };
    const read = { type: 'loaded', revision: 1, epoch: 0, data };
    const first = { ...read, data: { pages: [hidden, visible], ...fields } };
    for (const actions of [[write, read], [read, write], [first, { ...read, snapshot: first.data }, write]]) {
        const result = actions.reduce(reduceSidebarTree, initial);
        assert.deepEqual(result.data, data);
        assert.equal(result.retryId, 1);
        assert.equal(result.pendingFields, undefined);
        const settled = reduceSidebarTree(result, { ...read, snapshot: result.data });
        assert.equal(settled.retryId, 1, 'An authoritative response does not trigger a retry loop');
    }
});

test('#32 a record visited across an unpin is checked again even outside the page tree (#496)', () => {
    const record = { id: 10, title: 'Escalation', postType: 'wp_mem_record' };
    const snapshot = { pages: [], pins: [10], pinItems: [record], recents: [], lastPageId: 0 };
    const initial = { epoch: 0, retryId: 0, revision: 1, data: snapshot };
    const data = { pages: [], pins: [], pinItems: [], recents: [], lastPageId: 0 };
    const read = { type: 'loaded', revision: 2, epoch: 0, snapshot, data };
    const fields = { recents: [record], lastPageId: 10 };
    const write = { type: 'patch', epoch: 0, snapshot, fields };
    for (const actions of [[write, read], [read, write]]) {
        const result = actions.reduce(reduceSidebarTree, initial);
        assert.equal(result.retryId, 1, 'The tree alone cannot distinguish an unpin from revocation');
        assert.deepEqual(result.data, data);
        for (const confirmed of [data, { ...data, ...fields }]) {
            const settled = reduceSidebarTree(result, { ...read, snapshot: result.data, data: confirmed });
            assert.deepEqual(settled.data, confirmed);
            assert.equal(settled.retryId, 1);
        }
    }
});

test('#29 removed pages stay hidden when saved sidebar fields overlap a permission refresh (#496)', () => {
    const hidden = { id: 8, title: 'Private' };
    const visible = { id: 9, title: 'Guide' };
    // Pinned records are resolved separately and are never ordinary pages.
    const record = { id: 10, title: 'Record', postType: 'wp_mem_record' };
    const snapshot = { pages: [hidden, visible], pins: [8], pinItems: [hidden] };
    const initial = { data: snapshot, revision: 1, epoch: 0, retryId: 0 };
    const data = { pages: [visible], pins: [], pinItems: [], recents: [], wikiHomes: [], expanded: [], lastPageId: 0 };
    const read = { type: 'loaded', epoch: 0, revision: 2, snapshot, data };
    const fields = {
        pins: [8, 9, 10], pinItems: [hidden, visible, record], expanded: [8, 9],
        recents: [hidden, visible], lastPageId: 8, wikiHomes: [hidden, visible],
    };
    const write = { type: 'patch', epoch: 0, snapshot, fields };
    for (const actions of [[read, write], [write, read]]) {
        const result = actions.reduce(reduceSidebarTree, initial);
        assert.deepEqual(result.data, data, 'Unconfirmed titles are withheld until WordPress confirms access');
        assert.equal(result.retryId, 1);
        const confirmed = {
            ...data, pins: [9, 10], pinItems: [visible, record],
            expanded: [9], recents: [visible], wikiHomes: [visible],
        };
        assert.deepEqual(reduceSidebarTree(result, { ...read, snapshot: result.data, data: confirmed }).data, confirmed);
    }
});

test('#29 retries and access denials invalidate both older tree reads and writes (#496)', () => {
    const data = { pages: [{ id: 8 }] };
    const initial = { data, revision: 1, epoch: 0, retryId: 0 };
    const read = { type: 'loaded', epoch: 0, revision: 2, snapshot: data, data };
    const write = { type: 'patch', epoch: 0, fields: { pinItems: [{ id: 8 }] } };
    const denied = { type: 'failed', epoch: 0, revision: 2, error: { data: { status: 403 } } };
    for (const action of [{ type: 'retry' }, denied]) {
        const cleared = reduceSidebarTree(initial, action);
        assert.equal(cleared.data, undefined);
        assert.equal(reduceSidebarTree(cleared, read), cleared);
        assert.equal(reduceSidebarTree(cleared, write), cleared);
        const recovered = reduceSidebarTree(cleared, { ...read, epoch: cleared.epoch, snapshot: undefined, data: { pages: [] } });
        assert.deepEqual(recovered.data, { pages: [] });
        assert.equal(reduceSidebarTree(recovered, write), recovered);
    }
});

test('#29 regrouping a focused handbook preserves its identity and respects focus outside the sidebar (#496)', () => {
    const body = {};
    const inbox = {};
    const design = { getAttribute: () => 'read:10' };
    const handbook = { getAttribute: () => 'read:20' };
    const shortcuts = [design, handbook];
    const nav = {
        ownerDocument: { body, activeElement: body },
        querySelectorAll: () => shortcuts,
        querySelector: (selector) => selector === '[data-wm-action="inbox"]' ? inbox : null,
    };
    assert.equal(wikiShortcutFocusTarget(nav, 'read:20'), handbook);
    nav.ownerDocument.activeElement = { isConnected: false };
    assert.equal(wikiShortcutFocusTarget(nav, 'read:20'), handbook);
    assert.equal(wikiShortcutFocusTarget(nav, null), null);
    nav.ownerDocument.activeElement = body;
    shortcuts.pop();
    assert.equal(wikiShortcutFocusTarget(nav, 'read:20'), design);
    shortcuts.pop();
    assert.equal(wikiShortcutFocusTarget(nav, 'read:20'), inbox);
    nav.ownerDocument.activeElement = { id: 'wm-toggle', isConnected: true };
    assert.equal(wikiShortcutFocusTarget(nav, 'read:20'), null);
});

test('#29 #38 visibleWikiShortcuts and wikiCommandItems omit empty wikis, support multiple homes, and avoid Favorites duplicates (#496)', () => {
    assert.deepEqual(visibleWikiShortcuts({ wikiHomes: [], pins: [] }), []);
    assert.deepEqual(wikiCommandItems([]), []);

    const legacy = [{ id: 10, title: 'Engineering Wiki', kind: 'legacy', route: { view: 'wiki', id: 0 } }];
    assert.deepEqual(visibleWikiShortcuts({ wikiHomes: legacy, pins: [], active: 'wiki' }), [
        {
            key: 'wiki',
            id: 10,
            title: 'Engineering Wiki',
            label: 'Team Wiki',
            kind: 'legacy',
            action: 'wiki',
            route: { view: 'wiki', id: 0 },
            active: true,
        },
    ], 'Single legacy root opens Team Wiki (#/wiki).');
    assert.deepEqual(wikiCommandItems(legacy), [
        { name: 'wp-mem/wiki', label: 'wp-mem · Team Wiki', view: 'wiki', id: 0 },
    ]);

    const twoHomes = [
        { id: 10, title: 'Engineering Handbook', kind: 'home', route: { view: 'read', id: 10 } },
        { id: 20, title: 'Design Handbook', kind: 'home', route: { view: 'read', id: 20 } },
        { id: 10, title: 'Duplicate Engineering Handbook', kind: 'home', route: { view: 'read', id: 10 } },
    ];
    assert.deepEqual(
        visibleWikiShortcuts({ wikiHomes: twoHomes, pins: [], current: 20 }).map((item) => ({
            key: item.key,
            label: item.label,
            action: item.action,
            active: item.active,
            route: item.route,
        })),
        [
            {
                key: 'read:10',
                label: 'Engineering Handbook',
                action: 'wiki-home',
                active: false,
                route: { view: 'read', id: 10 },
            },
            {
                key: 'read:20',
                label: 'Design Handbook',
                action: 'wiki-home',
                active: true,
                route: { view: 'read', id: 20 },
            },
        ],
        'Multiple explicit homes open their actual pages and deduplicate against Favorites pins.'
    );

    assert.deepEqual(
        visibleWikiShortcuts({ wikiHomes: twoHomes, pins: [10], current: 10 }).map((item) => item.id),
        [20]
    );
    assert.deepEqual(visibleWikiShortcuts({ wikiHomes: twoHomes, pins: [10, 20] }), [], 'Pinning both homes leaves Favorites as the sole shortcut without duplicating either home.');

    assert.deepEqual(wikiCommandItems(twoHomes), [
        { name: 'wp-mem/wiki-home-10', label: 'wp-mem · Engineering Handbook', view: 'read', id: 10 },
        { name: 'wp-mem/wiki-home-20', label: 'wp-mem · Design Handbook', view: 'read', id: 20 },
    ], 'Command palette keeps both unique readable homes even when pinned in Favorites.');

    const opened = [];
    const navigated = [];
    const withExplicitHomes = wikiEmptyNotice(
        { rootPageId: 0, totalPages: 0, wikiHomes: twoHomes },
        (dialog) => opened.push(dialog),
        { go: (view, id) => navigated.push([view, id]) }
    );
    assert.deepEqual(
        withExplicitHomes.actions.map((a) => a.label),
        ['Open Engineering Handbook', 'Open Design Handbook', 'Search workspace'],
        'Empty Team Wiki route guides old bookmarks directly to readable explicit homes or safe workspace actions.'
    );
    withExplicitHomes.actions[0].onClick();
    assert.deepEqual(navigated, [['read', 10]]);

    const unconfiguredReader = wikiEmptyNotice(
        { rootPageId: 0, totalPages: 0, wikiHomes: [] },
        (dialog) => opened.push(dialog),
        { go: (view, id) => navigated.push([view, id]), canConfigure: false }
    );
    assert.equal(unconfiguredReader.message, 'No accessible wiki is available yet.');
    assert.deepEqual(
        unconfiguredReader.actions.map((a) => a.label),
        ['Search workspace', 'Browse Home']
    );
});

test('#29 #38 shortcuts follow live wiki discovery, visibility, section rules and undo (#496)', () => {
    const treePhp = fileURLToPath(new URL('../includes/tree.php', import.meta.url));
    const commandsPhp = fileURLToPath(new URL('../includes/commands.php', import.meta.url));

    const viaSharedInterface = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
                class WP_Post {
                    public int $ID;
                    public string $post_type = 'page';
                    public string $post_status = 'publish';
                    public string $post_title = '';
                    public string $post_content = '';
                    public string $post_password = '';
                    public int $post_parent = 0;
                    public int $post_author = 1;
                    public int $menu_order = 0;
                    public function __construct(array $props) {
                        foreach ($props as $k => $v) { $this->$k = $v; }
                    }
                }
                $GLOBALS['test_user_id'] = 2;
                $GLOBALS['test_posts'] = [
                    10 => new WP_Post(['ID' => 10, 'post_title' => 'Engineering Handbook', 'post_content' => '<p>Intro.</p>']),
                    20 => new WP_Post(['ID' => 20, 'post_title' => 'Product Handbook', 'post_content' => '']),
                    21 => new WP_Post(['ID' => 21, 'post_title' => 'Roadmap Child', 'post_parent' => 20, 'post_content' => '<p>Child.</p>']),
                    30 => new WP_Post(['ID' => 30, 'post_title' => 'Blank Unfinished Wiki', 'post_content' => '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->']),
                    40 => new WP_Post(['ID' => 40, 'post_title' => 'Private Exec Wiki', 'post_status' => 'private', 'post_content' => '<p>Secret.</p>']),
                    50 => new WP_Post(['ID' => 50, 'post_title' => 'Legacy Root', 'post_content' => '<p>Legacy body.</p>']),
                    51 => new WP_Post(['ID' => 51, 'post_title' => 'Curated page', 'post_parent' => 50]),
                    52 => new WP_Post(['ID' => 52, 'post_title' => 'Restricted folder', 'post_parent' => 30, 'post_status' => 'private']),
                    53 => new WP_Post(['ID' => 53, 'post_title' => 'Secret page', 'post_parent' => 52, 'post_status' => 'private']),
                ];
                $GLOBALS['test_meta'] = [
                    10 => ['_wp_mem_wiki_home' => true],
                    20 => ['_wp_mem_wiki_home' => '1'],
                    30 => ['_wp_mem_wiki_home' => true],
                    40 => ['_wp_mem_wiki_home' => true],
                ];
                $GLOBALS['test_legacy_root'] = 50;
                function get_current_user_id() { return $GLOBALS['test_user_id']; }
                function user_can($uid, $cap, $id = 0) {
                    if ($uid <= 0) return false;
                    if ($cap === 'read') return true;
                    if ($cap === 'read_post') {
                        $post = $GLOBALS['test_posts'][(int) $id] ?? null;
                        return $post && $post->post_status === 'publish';
                    }
                    return false;
                }
                function get_post($id) { return $GLOBALS['test_posts'][(int) $id] ?? null; }
                function get_post_meta($id, $key, $single = false) { return $GLOBALS['test_meta'][(int) $id][$key] ?? ''; }
                function wp_strip_all_tags($s) { return strip_tags((string) $s); }
                function __($s) { return $s; }
                function add_action() {}
                function add_filter() {}
                function apply_filters($k, $v) { return $v; }
                function absint($value) { return abs((int) $value); }
                function sanitize_key($value) { return strtolower($value); }
                function metadata_exists($type, $id, $key) { return isset($GLOBALS['test_meta'][$id][$key]); }
                function get_option($key, $default = false) { return $key === 'wp_mem_wiki_root_page_id' ? $GLOBALS['test_legacy_root'] : $default; }
                function get_the_title($post) { return $post->post_title; }
                function get_posts($args) {
                    return array_filter($GLOBALS['test_posts'], static fn($post) =>
                        in_array($post->post_status, $args['post_status'], true)
                        && isset($GLOBALS['test_meta'][$post->ID][$args['meta_key']])
                    );
                }
                require dirname($argv[1]) . '/permissions.php';
                require $argv[2];
                require $argv[1];
                require dirname($argv[1]) . '/features/38.php';
                $shortcuts = static function() {
                    $docs = array_filter($GLOBALS['test_posts'], static fn($post) => wp_mem_permissions_can_read_document( $post, 2, WP_Mem_Document_Read_Policy::Document ));
                    return wp_mem_tree_resolve_wiki_homes(2, $docs);
                };
                $without_legacy_entries = $shortcuts();
                $GLOBALS['test_meta'][51]['_wp_mem_wiki_category'] = 'guide';
                $with_legacy_entries = $shortcuts();
                $GLOBALS['test_posts'][10]->post_title = 'Engineering v2';
                $renamed = array_column($shortcuts(), 'title');
                unset($GLOBALS['test_meta'][10]['_wp_mem_wiki_home']);
                $undone = array_column($shortcuts(), 'id');
                $GLOBALS['test_posts'][21]->post_status = 'private';
                $revoked = array_column($shortcuts(), 'id');
                unset($GLOBALS['test_meta'][51]['_wp_mem_wiki_category']);
                $cleared = array_column($shortcuts(), 'id');
                $GLOBALS['test_meta'][51]['_wp_mem_wiki_category'] = 'guide';
                $GLOBALS['test_posts'][50]->post_status = 'trash';
                echo json_encode([
                    'withoutLegacyEntries' => $without_legacy_entries,
                    'withLegacyEntries' => $with_legacy_entries,
                    'renamed' => $renamed,
                    'undone' => $undone,
                    'revoked' => $revoked,
                    'cleared' => $cleared,
                    'trashed' => array_column($shortcuts(), 'id'),
                ], JSON_THROW_ON_ERROR);
                `,
                treePhp,
                commandsPhp,
            ],
            { encoding: 'utf8' }
        )
    );

    assert.deepEqual(
        viaSharedInterface.withoutLegacyEntries.map((h) => ({ id: h.id, title: h.title, kind: h.kind, route: h.route })),
        [
            { id: 10, title: 'Engineering Handbook', kind: 'home', route: { view: 'read', id: 10 } },
            { id: 20, title: 'Product Handbook', kind: 'home', route: { view: 'read', id: 20 } },
        ],
        'Blank home (30), restricted private home (40), and legacy root with 0 categorized pages (50) are excluded; authored home (10) and blank home with readable descendant (20) are included without duplicates.'
    );
    assert.deepEqual(
        viaSharedInterface.withLegacyEntries.map((h) => ({ id: h.id, kind: h.kind, route: h.route })),
        [
            { id: 50, kind: 'legacy', route: { view: 'wiki', id: 0 } },
            { id: 10, kind: 'home', route: { view: 'read', id: 10 } },
            { id: 20, kind: 'home', route: { view: 'read', id: 20 } },
        ],
        'Once legacy root has readable categorized entries, it appears alongside explicit homes as a legacy destination.'
    );

    assert.deepEqual(viaSharedInterface.renamed, ['Legacy Root', 'Engineering v2', 'Product Handbook']);
    assert.deepEqual(viaSharedInterface.undone, [50, 20]);
    assert.deepEqual(viaSharedInterface.revoked, [50]);
    assert.deepEqual(viaSharedInterface.cleared, []);
    assert.deepEqual(viaSharedInterface.trashed, []);
});

test('#38 wiki root choices reuse the empty draft label and original page ID (#493)', () => {
    assert.deepEqual(wikiRootOption({ id: 2, title: 'Brief', isEmptyDraft: true, status: 'draft' }),
        { label: 'Brief — Empty draft', value: '2' });
    assert.deepEqual(wikiRootOption({ id: 3, title: '', status: 'publish' }),
        { label: '(Untitled)', value: '3' });
});
