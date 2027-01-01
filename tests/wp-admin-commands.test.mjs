import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { createWorkspace, normalizeDiscussionTarget, parseDiscussionLinkParams, parseRoute } from '../src/admin/boot.mjs';
import { pageRowParts } from '../src/admin/tree.mjs';
import { resolveContrastReturnUrl } from '../src/content/18.mjs';
import {
    activeSearchFilters,
    applyPendingTaskDraft,
    buildCaptureDraftPayload,
    buildHelpPageContext,
    buildHelpTopics,
    canCreateCaptureDatabase,
    canRequestCaptureAccess,
    buildSearchRecovery,
    buildSearchRequestPath,
    canSaveCapture,
    captureMatchMeta,
    captureMatchQuery,
    captureSubmitLabel,
    commandPaletteResultLabel,
    createWorkspaceSearchState,
    filterCommands,
    hasTaskDraftContent,
    inboxNavigation,
    filterHelpTopics,
    followUpPaginationState,
    formatFollowUpMeta,
    inboxFollowUpTarget,
    inboxTarget,
    mapSearchRecoverySuggestion,
    normalizeSearchFilters,
    searchLabels,
    workspaceSearchTypes,
    reduceWorkspaceSearch,
    SEARCH_DEBOUNCE_MS,
    searchDateRangeError,
    searchResultNavigation,
    searchResultRowParts,
    searchResultSharingLabel,
    searchStatusMessage,
    shouldRouteSidebarToggle,
} from '../src/admin/commands.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/commands');

test('#35 marks empty drafts without mistaking media, embeds or dynamic blocks for blank content (#446)', () => {
    const cases = [
        ['draft', '', true],
        ['draft', '  \n\t', true],
        ['draft', '<!-- wp:paragraph --><p>&nbsp;<br></p><!-- /wp:paragraph -->', true],
        ['draft', '<p>0</p>', false],
        ['draft', '<img src="/photo.jpg" alt="">', false],
        ['draft', '<!-- wp:wp-mem/database {"id":5} /-->', false],
        ['draft', '[gallery ids="7,8"]', false],
        ['private', '', false],
        ['publish', '<p></p>', false],
    ];
    const result = execFileSync('php', ['-r', `
        define('ABSPATH', __DIR__ . '/');
        require $argv[1];
        $cases = json_decode(stream_get_contents(STDIN), true);
        echo json_encode(array_map(fn($case) => wp_mem_commands_is_empty_draft($case[0], $case[1]), $cases));
    `, fileURLToPath(new URL('../includes/commands.php', import.meta.url))], { input: JSON.stringify(cases), encoding: 'utf8' });
    assert.deepEqual(JSON.parse(result), cases.map(([, , empty]) => empty));
});

test('#614 search buttons grow with their excerpts and align wrapped text to the title', () => {
    const css = readFileSync(new URL('../assets/admin/frame.css', import.meta.url), 'utf8');
    const result = css.match(/^\.components-button\.wm-search-item:has\(\.components-menu-item__info\)\s*\{([^{}]+)/m)?.[1];
    assert.ok(result, 'Only resize search results with an excerpt');
    assert.match(result, /height:\s*auto/);
    const excerpt = css.match(/^\.wm-search-item \.components-menu-item__info\s*\{([^{}]+)/m)?.[1];
    assert.ok(excerpt);
    assert.match(excerpt, /text-align:\s*start/);
    assert.match(excerpt, /overflow-wrap:\s*anywhere/);
});

test('#35 search results format sharing status consistently with Recently visited while preserving empty-draft markers (#454)', () => {
    const longTitle = 'Workshop handoff · ' + 'ParticipantGuide'.repeat(12);
    const sharedDraft = {
        type: 'page',
        title: longTitle,
        status: 'draft',
        visibility: 'private',
        hasShares: true,
        isEmptyDraft: false,
        snippet: 'Review final copy with operations.',
    };
    const unsharedEmptyDraft = {
        type: 'page',
        title: 'Migration proposal A',
        status: 'draft',
        visibility: 'private',
        hasShares: false,
        isEmptyDraft: true,
        snippet: '',
    };
    const sharedEmptyDraft = {
        type: 'page',
        title: 'Handoff shell',
        status: 'draft',
        visibility: 'private',
        hasShares: true,
        isEmptyDraft: true,
        snippet: '',
    };
    const mediaDraft = {
        type: 'page',
        title: 'Migration diagram',
        status: 'draft',
        visibility: 'private',
        hasShares: false,
        isEmptyDraft: false,
        snippet: '',
    };
    const internalPage = {
        type: 'page',
        title: 'Participant guide',
        status: 'private',
        visibility: 'internal',
        hasShares: false,
        isEmptyDraft: false,
        snippet: 'Internal copy for team members.',
    };
    const draftInternalAudience = {
        type: 'page',
        title: 'Pending internal draft',
        status: 'draft',
        visibility: 'internal',
        hasShares: false,
        isEmptyDraft: false,
        snippet: 'Not published yet.',
    };
    const privateUnshared = {
        type: 'page',
        title: 'Executive plan',
        status: 'private',
        visibility: 'private',
        hasShares: false,
        isEmptyDraft: false,
        snippet: 'Confidential.',
    };
    const privateShared = { ...privateUnshared, hasShares: true };
    const publicPage = {
        type: 'page',
        title: 'Storage Migration Guide',
        status: 'publish',
        visibility: 'public',
        hasShares: false,
        isEmptyDraft: false,
        snippet: 'Public steps.',
    };
    const sharedDraftPost = {
        type: 'post',
        title: 'Release note draft',
        status: 'draft',
        visibility: 'private',
        hasShares: true,
        isEmptyDraft: false,
        snippet: 'Draft post copy.',
    };
    const recordItem = {
        type: 'record',
        title: 'Cutover Runbook',
        status: 'private',
        hasShares: true,
        visibility: 'internal',
        snippet: 'Database row.',
    };
    const commentItem = {
        type: 'comment',
        title: 'Architecture Notes',
        hasShares: true,
        snippet: 'Rollback plan.',
    };
    const missingModule = {
        type: 'page',
        title: 'Partial payload',
        status: 'draft',
        isEmptyDraft: false,
        snippet: 'Body.',
    };

    for (const sample of [
        sharedDraft,
        unsharedEmptyDraft,
        sharedEmptyDraft,
        mediaDraft,
        internalPage,
        draftInternalAudience,
        privateUnshared,
        privateShared,
        publicPage,
        sharedDraftPost,
        missingModule,
    ]) {
        const recent = pageRowParts({ ...sample, postType: sample.type }, { recent: true });
        const search = searchResultRowParts(sample);
        assert.equal(search.title, recent.title, 'Exact parity with Recently visited (pageRowParts) on every page and post state.');
        assert.equal(search.suffix, recent.suffix);
    }

    assert.deepEqual(searchResultRowParts(sharedDraft), {
        title: longTitle,
        suffix: ' · Shared',
        info: 'Review final copy with operations.',
    });
    assert.deepEqual(searchResultRowParts(unsharedEmptyDraft), {
        title: 'Migration proposal A',
        suffix: ' · Not shared',
        info: 'Empty draft',
    });
    assert.deepEqual(searchResultRowParts(sharedEmptyDraft), {
        title: 'Handoff shell',
        suffix: ' · Shared',
        info: 'Empty draft',
    });
    assert.deepEqual(searchResultRowParts(mediaDraft), {
        title: 'Migration diagram',
        suffix: ' · Not shared',
        info: '',
    });
    assert.deepEqual(searchResultRowParts(internalPage), {
        title: 'Participant guide',
        suffix: ' · Internal',
        info: 'Internal copy for team members.',
    });
    assert.deepEqual(searchResultRowParts(draftInternalAudience), {
        title: 'Pending internal draft',
        suffix: ' · Not shared',
        info: 'Not published yet.',
    });
    assert.deepEqual(searchResultRowParts(privateUnshared), {
        title: 'Executive plan',
        suffix: ' · Not shared',
        info: 'Confidential.',
    });
    assert.deepEqual(searchResultRowParts(privateShared), {
        title: 'Executive plan',
        suffix: ' · Shared',
        info: 'Confidential.',
    });
    assert.deepEqual(searchResultRowParts(publicPage), {
        title: 'Storage Migration Guide',
        suffix: '',
        info: 'Public steps.',
    });
    assert.deepEqual(searchResultRowParts(sharedDraftPost), {
        title: 'Release note draft',
        suffix: ' · Shared',
        info: 'Draft post copy.',
    });
    assert.deepEqual(searchResultRowParts(recordItem), {
        title: 'Cutover Runbook',
        suffix: '',
        info: 'Database row.',
    });
    assert.deepEqual(searchResultRowParts(commentItem), {
        title: 'Architecture Notes',
        suffix: '',
        info: 'Rollback plan.',
    });
    assert.deepEqual(searchResultRowParts(missingModule), {
        title: 'Partial payload',
        suffix: '',
        info: 'Body.',
    });
    assert.equal(searchResultSharingLabel(null), '');

    assert.equal(commandPaletteResultLabel(unsharedEmptyDraft), 'Migration proposal A · Empty draft · Not shared');
    assert.equal(commandPaletteResultLabel(sharedEmptyDraft), 'Handoff shell · Empty draft · Shared');
    assert.equal(commandPaletteResultLabel(sharedDraft), longTitle + ' · page · Shared');
    assert.equal(commandPaletteResultLabel(internalPage), 'Participant guide · page · Internal');
    assert.equal(commandPaletteResultLabel(publicPage), 'Storage Migration Guide · page');
    assert.equal(commandPaletteResultLabel(recordItem), 'Cutover Runbook · record');
    assert.equal(commandPaletteResultLabel(commentItem), 'Architecture Notes · comment');

    const commandsFile = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const treeFile = fileURLToPath(new URL('../includes/tree.php', import.meta.url));
    const phpWithModules = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                function absint($v) { return abs((int) $v); }
                function __($t) { return $t; }
                class WP_Post {
                    public function __construct(object $props) {
                        foreach ($props as $key => $value) { $this->$key = $value; }
                    }
                }
                function apply_filters($name, $value) { return $value; }
                function wp_mem_permissions_record_db_id($post) { return (int) ($post->db_id ?? 0); }
                function wp_mem_document_visibility($post) { return $post->audience ?? ($post->post_status === 'publish' ? 'public' : 'private'); }
                function wp_mem_sharing_get_grants($id) {
                    $now = time();
                    return match ((int) $id) {
                        10 => [['user_id' => 3, 'level' => 'view']],
                        11 => [['user_id' => 1, 'level' => 'edit']], // self-grant to author only
                        12 => [['user_id' => 3, 'level' => 'view', 'revoked_at' => $now - 60]],
                        13 => [['user_id' => 3, 'level' => 'view', 'expires_at' => $now - 60]],
                        default => [],
                    };
                }
                function wp_mem_sharing_get_links($id) {
                    $now = time();
                    return match ((int) $id) {
                        14 => [['level' => 'view', 'expires_at' => $now + 3600]],
                        15 => [['level' => 'view', 'revoked_at' => $now - 30]],
                        default => [],
                    };
                }
                require $argv[2];
                require $argv[1];
                $posts = [
                    'sharedGrant'  => new WP_Post((object) ['ID' => 10, 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => 1]),
                    'selfOnly'     => new WP_Post((object) ['ID' => 11, 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => 1]),
                    'revokedGrant' => new WP_Post((object) ['ID' => 12, 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => 1]),
                    'expiredGrant' => new WP_Post((object) ['ID' => 13, 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => 1]),
                    'activeLink'   => new WP_Post((object) ['ID' => 14, 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1]),
                    'revokedLink'  => new WP_Post((object) ['ID' => 15, 'post_type' => 'page', 'post_status' => 'private', 'post_author' => 1]),
                    'internal'     => new WP_Post((object) ['ID' => 16, 'post_type' => 'page', 'post_status' => 'private', 'post_author' => 1, 'audience' => 'internal']),
                    'record'       => new WP_Post((object) ['ID' => 17, 'post_type' => 'wp_mem_record', 'post_status' => 'private', 'post_author' => 1]),
                    'pageRecord'   => new WP_Post((object) ['ID' => 18, 'post_type' => 'page', 'post_status' => 'private', 'post_author' => 1, 'db_id' => 99]),
                ];
                $out = [];
                foreach ($posts as $key => $post) {
                    $out[$key] = wp_mem_commands_result_sharing_meta($post);
                }
                echo json_encode($out, JSON_THROW_ON_ERROR);
                `,
                commandsFile,
                treeFile,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.deepEqual(phpWithModules, {
        sharedGrant: { visibility: 'private', hasShares: true },
        selfOnly: { visibility: 'private', hasShares: false },
        revokedGrant: { visibility: 'private', hasShares: false },
        expiredGrant: { visibility: 'private', hasShares: false },
        activeLink: { visibility: 'private', hasShares: true },
        revokedLink: { visibility: 'private', hasShares: false },
        internal: { visibility: 'internal', hasShares: false },
        record: [],
        pageRecord: [],
    }, 'Verify PHP search result sharing helper reuses active grant/link and visibility checks against post_author.');

    const phpWithoutModules = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                class WP_Post {
                    public function __construct(object $props) {
                        foreach ($props as $key => $value) { $this->$key = $value; }
                    }
                }
                require $argv[1];
                $draft = new WP_Post((object) ['ID' => 20, 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => 1]);
                echo json_encode(wp_mem_commands_result_sharing_meta($draft), JSON_THROW_ON_ERROR);
                `,
                commandsFile,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.deepEqual(phpWithoutModules, [], 'When optional sharing/tree modules are absent, never fabricate hasShares: false.');
});

function createMockWindow(initialHash = '', initialSearch = '') {
    let hash = initialHash;
    let search = initialSearch;
    let href = 'https://example.test/workspace/' + initialSearch + initialHash;
    const listeners = new Map();
    const historyCalls = [];
    const win = {
        location: {
            origin: 'https://example.test',
            pathname: '/workspace/',
            get search() {
                return search;
            },
            get hash() {
                return hash;
            },
            get href() {
                return href;
            },
        },
        history: {
            pushState(_state, _title, url) {
                historyCalls.push({ method: 'pushState', url });
                const parsed = new URL(url, href);
                href = parsed.href;
                search = parsed.search;
                hash = parsed.hash;
            },
            replaceState(_state, _title, url) {
                historyCalls.push({ method: 'replaceState', url });
                const parsed = new URL(url, href);
                href = parsed.href;
                search = parsed.search;
                hash = parsed.hash;
            },
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        dispatch(type) {
            for (const fn of listeners.get(type) || []) fn();
        },
    };
    const root = { ownerDocument: { defaultView: win } };
    return {
        root,
        win,
        historyCalls,
        setHash(nextHash) {
            hash = nextHash;
            href = 'https://example.test/workspace/' + search + nextHash;
        },
    };
}

test('#35 searchResultNavigation targets Discuss for comments and replies while keeping pages and records plain', () => {
    assert.deepEqual(
        searchResultNavigation({
            id: 'comment:22',
            objectId: 22,
            commentId: 22,
            pageId: 10,
            type: 'comment',
            route: { view: 'read', id: 10, discussion: { scope: 'comment', threadId: '22' } },
        }),
        { view: 'read', id: 10, options: { scope: 'comment', threadId: '22' } },
    );

    assert.deepEqual(
        searchResultNavigation({
            id: 'comment:45',
            objectId: 45,
            commentId: 45,
            pageId: 10,
            type: 'comment',
        }),
        { view: 'read', id: 10, options: { scope: 'comment', threadId: '45' } },
    );

    assert.deepEqual(
        searchResultNavigation({
            id: 'page:10',
            objectId: 10,
            pageId: 10,
            type: 'page',
            route: { view: 'read', id: 10 },
        }),
        { view: 'read', id: 10 },
    );

    assert.deepEqual(
        searchResultNavigation({
            id: 'record:35',
            objectId: 35,
            pageId: 35,
            databaseId: 7,
            type: 'record',
            route: { view: 'read', id: 35 },
        }),
        { view: 'read', id: 35 },
    );

    assert.equal(searchResultNavigation({ id: 'comment:99', type: 'comment' }), null);
    assert.equal(searchResultNavigation(null), null);
});

test('#35 workspace search loading lifecycle handles immediate open, debounce, clear, stale responses, pagination, and failures (#455)', () => {
    const initial = createWorkspaceSearchState();
    assert.equal(initial.status, 'loading');
    assert.equal(initial.path, '/search');
    assert.equal(initial.delay, 0);
    assert.equal(initial.requestId, 1);
    assert.equal(initial.loadingMore, false);
    assert.deepEqual(initial.items, []);
    assert.equal(searchStatusMessage(initial), 'Loading accessible results…');

    const oneResult = reduceWorkspaceSearch(initial, {
        type: 'succeed',
        requestId: 1,
        data: {
            results: [{ id: 'page:10', type: 'page', title: 'Handbook' }],
            total: 1,
            hasMore: false,
            authors: [{ id: 1, name: 'admin' }],
        },
    });
    assert.equal(oneResult.status, 'ready');
    assert.equal(oneResult.items.length, 1);
    assert.equal(oneResult.authors.length, 1);
    assert.equal(searchStatusMessage(oneResult), 'Showing 1 of 1 result');

    const typingA = reduceWorkspaceSearch(oneResult, { type: 'set-query', value: 'mig' });
    assert.equal(typingA.status, 'loading');
    assert.equal(typingA.delay, SEARCH_DEBOUNCE_MS);
    assert.equal(typingA.path, '/search?q=mig');
    assert.equal(typingA.requestId, 2);
    assert.deepEqual(typingA.items, []);
    assert.equal(searchStatusMessage(typingA), 'Searching accessible results…');

    const typingSpace = reduceWorkspaceSearch(typingA, { type: 'set-query', value: 'mig ' });
    assert.equal(typingSpace.requestId, 2, 'Trailing whitespace does not cancel or restart the active query.');
    assert.equal(typingSpace.q, 'mig ');
    assert.equal(typingSpace.status, 'loading');

    const typingB = reduceWorkspaceSearch(typingSpace, { type: 'set-query', value: 'migration' });
    assert.equal(typingB.requestId, 3);
    assert.equal(typingB.delay, SEARCH_DEBOUNCE_MS);
    assert.equal(typingB.path, '/search?q=migration');

    assert.equal(
        reduceWorkspaceSearch(typingB, {
            type: 'succeed',
            requestId: 2,
            data: { results: [{ id: 'page:99', type: 'page', title: 'Stale' }], total: 1 },
        }),
        typingB,
        'Stale success or failure from earlier requests is completely ignored.'
    );
    assert.equal(
        reduceWorkspaceSearch(typingB, {
            type: 'fail',
            requestId: 1,
            error: new Error('Stale outage'),
        }),
        typingB
    );

    const cleared = reduceWorkspaceSearch(typingB, { type: 'set-query', value: '' });
    assert.equal(cleared.requestId, 4, 'Clearing the query while pending fires immediately (delay 0) with a new requestId.');
    assert.equal(cleared.path, '/search');
    assert.equal(cleared.delay, 0);
    assert.equal(cleared.status, 'loading');
    assert.equal(searchStatusMessage(cleared), 'Loading accessible results…');
    assert.equal(cleared.authors.length, 1, 'Discovered authors persist across queries');

    const empty = reduceWorkspaceSearch(cleared, {
        type: 'succeed',
        requestId: 4,
        data: { results: [], total: 0, hasMore: false, recovery: { reason: 'workspace_empty', suggestions: [] } },
    });
    assert.equal(empty.status, 'empty');
    assert.equal(searchStatusMessage(empty), '');
    assert.deepEqual(empty.recovery, { reason: 'workspace_empty', suggestions: [] });

    const filterLoading = reduceWorkspaceSearch(empty, { type: 'set-filter', key: 'type', value: 'page' });
    assert.equal(filterLoading.delay, 0, 'Failure clears loading, records readable message, and Retry re-enters immediate loading.');
    assert.equal(filterLoading.status, 'loading');
    assert.equal(filterLoading.path, '/search?type=page');
    assert.equal(searchStatusMessage(filterLoading), 'Searching accessible results…');

    const failed = reduceWorkspaceSearch(filterLoading, {
        type: 'fail',
        requestId: filterLoading.requestId,
        error: { message: 'Temporary search outage.' },
    });
    assert.equal(failed.status, 'error');
    assert.equal(failed.error, 'Temporary search outage.');
    assert.equal(searchStatusMessage(failed), '');

    const fallbackFailed = reduceWorkspaceSearch(filterLoading, {
        type: 'fail',
        requestId: filterLoading.requestId,
        error: null,
    });
    assert.equal(fallbackFailed.error, 'Could not load search results.');

    const retrying = reduceWorkspaceSearch(failed, { type: 'retry' });
    assert.equal(retrying.requestId, failed.requestId + 1);
    assert.equal(retrying.delay, 0);
    assert.equal(retrying.status, 'loading');
    assert.equal(retrying.error, '');
    assert.equal(searchStatusMessage(retrying), 'Searching accessible results…');

    const withFrom = reduceWorkspaceSearch(retrying, { type: 'set-filter', key: 'from', value: '2026-04-20' });
    const invalidDates = reduceWorkspaceSearch(withFrom, { type: 'set-filter', key: 'to', value: '2026-04-05' });
    assert.equal(invalidDates.status, 'invalid');
    assert.equal(invalidDates.path, null);
    assert.equal(buildSearchRequestPath(invalidDates.params), null);
    assert.match(invalidDates.dateError, /From date.*To date/i);
    assert.equal(searchStatusMessage(invalidDates), '');
    assert.equal(invalidDates.requestId, withFrom.requestId + 1);
    assert.equal(
        reduceWorkspaceSearch(invalidDates, {
            type: 'succeed',
            requestId: withFrom.requestId,
            data: { results: [{ id: 'page:10', type: 'page', title: 'Stale' }], total: 1 },
        }),
        invalidDates
    );

    const recoveredFromDates = reduceWorkspaceSearch(invalidDates, { type: 'clear-filters' });
    assert.equal(recoveredFromDates.status, 'loading');
    assert.equal(recoveredFromDates.path, '/search');
    assert.equal(recoveredFromDates.delay, 0);
    assert.equal(recoveredFromDates.dateError, '');

    const page1 = reduceWorkspaceSearch(recoveredFromDates, {
        type: 'succeed',
        requestId: recoveredFromDates.requestId,
        data: {
            results: [
                { id: 'page:1', type: 'page', title: 'Alpha' },
                { id: 'page:2', type: 'page', title: 'Beta' },
            ],
            total: 3,
            offset: 0,
            hasMore: true,
        },
    });
    assert.equal(searchStatusMessage(page1), 'Showing 2 of 3 results');

    const loadingMore = reduceWorkspaceSearch(page1, { type: 'load-more' });
    assert.equal(loadingMore.status, 'ready');
    assert.equal(loadingMore.loadingMore, true);
    assert.equal(loadingMore.offset, 2);
    assert.equal(loadingMore.delay, 0);
    assert.equal(loadingMore.path, '/search?offset=2');
    assert.equal(loadingMore.items.length, 2);
    assert.equal(searchStatusMessage(loadingMore), 'Showing 2 of 3 results · Loading more results…');
    assert.equal(reduceWorkspaceSearch(loadingMore, { type: 'load-more' }), loadingMore);

    const loadMoreFailed = reduceWorkspaceSearch(loadingMore, {
        type: 'fail',
        requestId: loadingMore.requestId,
        error: new Error('Page 2 failed'),
    });
    assert.equal(loadMoreFailed.status, 'ready');
    assert.equal(loadMoreFailed.loadingMore, false);
    assert.equal(loadMoreFailed.items.length, 2, 'Already-loaded items stay visible on load-more failure');
    assert.equal(loadMoreFailed.error, 'Page 2 failed');

    const retryingMore = reduceWorkspaceSearch(loadMoreFailed, { type: 'retry' });
    assert.equal(retryingMore.status, 'ready');
    assert.equal(retryingMore.loadingMore, true);
    assert.equal(retryingMore.offset, 2);
    assert.equal(retryingMore.error, '');
    assert.equal(retryingMore.items.length, 2);

    const page2 = reduceWorkspaceSearch(retryingMore, {
        type: 'succeed',
        requestId: retryingMore.requestId,
        data: {
            results: [
                { id: 'page:2', type: 'page', title: 'Beta' },
                { id: 'page:3', type: 'page', title: 'Gamma' },
            ],
            total: 3,
            offset: 2,
            hasMore: false,
        },
    });
    assert.equal(page2.status, 'ready');
    assert.equal(page2.loadingMore, false);
    assert.equal(page2.hasMore, false);
    assert.deepEqual(
        page2.items.map((item) => item.id),
        ['page:1', 'page:2', 'page:3']
    );
    assert.equal(searchStatusMessage(page2), 'Showing 3 of 3 results');
});

test('#35 read route carries ephemeral route.discussion while preserving #/read/<id>, savedView, and cancelled navigation', async () => {
    assert.deepEqual(normalizeDiscussionTarget({ scope: 'comment', threadId: '22' }), {
        scope: 'comment',
        threadId: '22',
    });
    assert.deepEqual(normalizeDiscussionTarget({ scope: 'note', threadId: 'note_7' }), {
        scope: 'note',
        threadId: 'note_7',
    });
    assert.equal(normalizeDiscussionTarget({ scope: 'other', threadId: '22' }), null);
    assert.equal(normalizeDiscussionTarget('board'), null);

    const { root, win, setHash } = createMockWindow('#/home');
    const app = createWorkspace(root, {}, async () => ({}));
    const rendered = [];
    for (const view of ['home', 'read', 'edit', 'database']) {
        app.register(view, (next) => {
            rendered.push(next);
        });
    }
    await app.start();

    const ok = await app.go('read', 42, { scope: 'comment', threadId: '15' });
    assert.equal(ok, true, 'Comment navigation attaches ephemeral discussion metadata and keeps #/read/<id>.');
    assert.equal(win.location.hash, '#/read/42');
    assert.deepEqual(app.route, {
        view: 'read',
        id: 42,
        discussion: { scope: 'comment', threadId: '15' },
    });

    assert.deepEqual(parseRoute(win.location.hash), { view: 'read', id: 42 }, 'Parsing the URL hash (reload / history navigation) never carries route.discussion.');

    await app.go('database', 17, 'kanban');
    assert.equal(win.location.hash, '#/database/17/kanban');
    assert.deepEqual(app.route, { view: 'database', id: 17, savedView: 'kanban' });

    setHash('#/read/42');
    win.dispatch('popstate');
    await Promise.resolve();
    assert.deepEqual(app.route, { view: 'read', id: 42 });

    await app.go('edit', 9);
    const unguard = app.guard(async () => false);
    const countBefore = rendered.length;
    const cancelled = await app.go('read', 42, { scope: 'comment', threadId: '15' });
    assert.equal(cancelled, false, 'Cancelled navigation (e.g. dirty editor guard) never activates route.discussion.');
    assert.equal(rendered.length, countBefore);
    assert.deepEqual(app.route, { view: 'edit', id: 9 });
    assert.equal(win.location.hash, '#/edit/9');
    unguard();

    let releaseFirst;
    const unguardSlow = app.guard(async (next) => {
        if (next.id === 42) {
            return new Promise((resolve) => {
                releaseFirst = resolve;
            });
        }
        return true;
    });
    const slowNav = app.go('read', 42, { scope: 'comment', threadId: '15' });
    const fastNav = app.go('read', 77);
    assert.equal(await fastNav, true, 'Superseded async navigation discards the earlier discussion route.');
    releaseFirst(true);
    assert.equal(await slowNav, false);
    assert.deepEqual(app.route, { view: 'read', id: 77 });
    assert.equal(win.location.hash, '#/read/77');
    unguardSlow();
});

test('#67 inboxTarget builds read-route discussion targets only for valid scope and threadId', () => {
    assert.equal(typeof inboxTarget, 'function', 'Expected inboxTarget export in src/admin/commands.mjs');
    assert.deepEqual(inboxTarget({ pageId: 10, scope: 'comment', threadId: '42' }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(inboxTarget({ pageId: 10, scope: 'comment', threadId: 42 }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(inboxTarget({ pageId: 10, scope: 'note', threadId: 'note_abc123' }), {
        scope: 'note',
        threadId: 'note_abc123',
    });
    assert.equal(inboxTarget({ pageId: 10 }), null);
    assert.equal(inboxTarget({ pageId: 10, scope: 'comment', threadId: '' }), null);
    assert.equal(inboxTarget({ pageId: 10, scope: 'invite', threadId: 'inv_1' }), null);
    assert.equal(inboxTarget(null), null);
});

test('#69 discussion email links resolve ephemeral thread target and clean transient query params on boot', async () => {
    assert.deepEqual(
        parseDiscussionLinkParams('?wp_mem_page=42&wp_mem_scope=note&wp_mem_thread=note_abc&wp_mem_message=rep_2'),
        {
            pageId: 42,
            discussion: { scope: 'note', threadId: 'note_abc', messageId: 'rep_2' },
        },
    );
    assert.equal(parseDiscussionLinkParams('?wp_mem_page=42&wp_mem_scope=evil&wp_mem_thread=1'), null);

    const direct = createMockWindow('#/read/42', '?wp_mem_page=42&wp_mem_scope=comment&wp_mem_thread=15');
    const directApp = createWorkspace(direct.root, {}, async () => ({}));
    for (const view of ['home', 'read']) directApp.register(view, () => {});
    await directApp.start();
    assert.deepEqual(directApp.route, {
        view: 'read',
        id: 42,
        discussion: { scope: 'comment', threadId: '15' },
    }, 'Direct email link with hash and query params cleans URL to #/read/42 while preserving route.discussion once.');
    assert.equal(direct.win.location.search, '');
    assert.equal(direct.win.location.hash, '#/read/42');

    const postLogin = createMockWindow('', '?wp_mem_page=42&wp_mem_scope=note&wp_mem_thread=note_9&wp_mem_message=rep_7');
    const postLoginApp = createWorkspace(postLogin.root, {}, async () => ({}));
    for (const view of ['home', 'read']) postLoginApp.register(view, () => {});
    await postLoginApp.start();
    assert.deepEqual(postLoginApp.route, {
        view: 'read',
        id: 42,
        discussion: { scope: 'note', threadId: 'note_9', messageId: 'rep_7' },
    }, 'Post-login redirect where browser dropped the hash still lands on page 42 focused on the note reply.');
    assert.equal(postLogin.win.location.search, '');
    assert.equal(postLogin.win.location.hash, '#/read/42');
});

test('#68 empty inbox follow-up targets and metadata format tasks, notes, and checklists (#397)', () => {
    assert.deepEqual(
        inboxFollowUpTarget({ kind: 'task', pageId: 44, databaseId: 9 }),
        { view: 'read', id: 44 },
    );
    assert.deepEqual(
        inboxFollowUpTarget({ kind: 'note', pageId: 55, scope: 'note', threadId: 'note_77' }),
        { view: 'read', id: 55, options: { scope: 'note', threadId: 'note_77' } },
    );
    assert.equal(inboxFollowUpTarget({ kind: 'task', pageId: 0 }), null);

    assert.equal(
        formatFollowUpMeta({
            kind: 'task',
            overdue: true,
            dueDate: '2026-12-01',
            status: 'In progress',
            databaseName: 'Support tasks',
            assignedToMe: true,
        }),
        'Overdue · Due 2026-12-01 · In progress · Support tasks · Assigned to you',
    );
    assert.equal(
        formatFollowUpMeta({ kind: 'note', openCount: 2 }),
        '2 open notes',
    );
    assert.equal(
        formatFollowUpMeta({ kind: 'checklist', openCount: 1 }),
        '1 open checklist item',
    );

    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const phpCheck = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                function wp_strip_all_tags($s) { return strip_tags((string) $s); }
                require $argv[1];
                echo json_encode([
                    'done' => wp_mem_commands_is_completed_status('Done'),
                    'resolved' => wp_mem_commands_is_completed_status(' resolved '),
                    'open' => wp_mem_commands_is_completed_status('In progress'),
                    'checks' => wp_mem_commands_count_open_checklist_blocks([
                        [
                            'blockName' => 'wp-mem/checklist',
                            'attrs' => [
                                'checklistItems' => [
                                    ['text' => 'Already sent', 'checked' => true],
                                    ['text' => 'Follow up with participant', 'checked' => false],
                                    ['text' => 'Confirm room booking', 'checked' => false],
                                ],
                            ],
                            'innerBlocks' => [],
                        ],
                    ]),
                ], JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.deepEqual(phpCheck, { done: true, resolved: true, open: false, checks: 2 });
});

test('#68 inbox follow-up pagination, stable tie-breakers, and standalone tasks (#421)', () => {
    assert.deepEqual(followUpPaginationState({ followUps: [], followUpCount: 0 }), {
        page: 1,
        perPage: 12,
        total: 0,
        totalPages: 1,
        hasMore: false,
        hasPrevious: false,
        start: 0,
        end: 0,
    }, 'JS pagination normalization: empty, exact 12, 13 across 2 pages, clamping, and legacy fallback.');

    const twelve = Array.from({ length: 12 }, (_, idx) => ({ id: `note-${idx + 1}`, pageId: idx + 1 }));
    assert.deepEqual(
        followUpPaginationState({
            followUps: twelve,
            followUpCount: 12,
            followUpPagination: { page: 1, perPage: 12, total: 12, totalPages: 1, hasMore: false },
        }),
        {
            page: 1,
            perPage: 12,
            total: 12,
            totalPages: 1,
            hasMore: false,
            hasPrevious: false,
            start: 1,
            end: 12,
        },
    );

    assert.deepEqual(
        followUpPaginationState({
            followUps: twelve,
            followUpCount: 13,
            followUpPagination: { page: 1, perPage: 12, total: 13, totalPages: 2, hasMore: true },
        }),
        {
            page: 1,
            perPage: 12,
            total: 13,
            totalPages: 2,
            hasMore: true,
            hasPrevious: false,
            start: 1,
            end: 12,
        },
    );

    assert.deepEqual(
        followUpPaginationState({
            followUps: [{ id: 'note-13', pageId: 13 }],
            followUpCount: 13,
            followUpPagination: { page: 2, perPage: 12, total: 13, totalPages: 2, hasMore: false },
        }),
        {
            page: 2,
            perPage: 12,
            total: 13,
            totalPages: 2,
            hasMore: false,
            hasPrevious: true,
            start: 13,
            end: 13,
        },
    );

    assert.deepEqual(
        followUpPaginationState({
            followUps: twelve,
            followUpCount: 12,
            followUpPagination: { page: 3, perPage: 12, total: 12, totalPages: 1, hasMore: false },
        }),
        {
            page: 1,
            perPage: 12,
            total: 12,
            totalPages: 1,
            hasMore: false,
            hasPrevious: false,
            start: 1,
            end: 12,
        },
        'Out-of-range page clamps when access shrinks; standalone task metadata omits database name.'
    );
    assert.equal(
        formatFollowUpMeta({
            kind: 'task',
            overdue: true,
            dueDate: '2025-01-01',
            status: 'To do',
            databaseId: 0,
            databaseName: '',
            assignedToMe: false,
        }),
        'Overdue · Due 2025-01-01 · To do',
    );
    assert.equal(
        formatFollowUpMeta({
            kind: 'task',
            overdue: true,
            dueDate: '2025-01-01',
            status: 'To do',
            databaseId: 0,
            databaseName: '',
            assignedToMe: true,
        }),
        'Overdue · Due 2025-01-01 · To do · Assigned to you',
    );
    assert.deepEqual(
        inboxFollowUpTarget({ kind: 'task', pageId: 91, databaseId: 0 }),
        { view: 'read', id: 91 },
    );

    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const phpPaging = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                require $argv[1];

                $makeNote = static fn(int $id, int $ts = 1700000000): array => [
                    'id' => 'note-' . $id . '-n1',
                    'kind' => 'note',
                    'pageId' => $id,
                    'title' => 'Handoff ' . $id,
                    'status' => 'Open note',
                    'dueDate' => '',
                    'overdue' => false,
                    'assignedToMe' => false,
                    'openCount' => 1,
                    'scope' => 'note',
                    'threadId' => 'n1',
                    'updated' => gmdate('c', $ts),
                    '_priority' => 3,
                    '_ts' => $ts,
                ];

                $empty = wp_mem_commands_sort_and_paginate_follow_ups([], 1, 12);
                $twelve = array_map(static fn($i) => $makeNote($i), range(1, 12));
                $page1Of12 = wp_mem_commands_sort_and_paginate_follow_ups($twelve, 1, 12);
                $clampedOf12 = wp_mem_commands_sort_and_paginate_follow_ups($twelve, 2, 12);

                $thirteen = array_map(static fn($i) => $makeNote($i), range(1, 13));
                $page1Of13 = wp_mem_commands_sort_and_paginate_follow_ups($thirteen, 1, 12);
                $page2Of13 = wp_mem_commands_sort_and_paginate_follow_ups($thirteen, 2, 12);

                // Tied sort keys including identical priority, dueDate, timestamp, and pageId in two input orders.
                $tiedA = [
                    ['id' => 'b-item', 'kind' => 'note', 'pageId' => 50, 'dueDate' => '', '_priority' => 3, '_ts' => 1700000000],
                    ['id' => 'a-item', 'kind' => 'note', 'pageId' => 50, 'dueDate' => '', '_priority' => 3, '_ts' => 1700000000],
                    ['id' => 'c-item', 'kind' => 'note', 'pageId' => 51, 'dueDate' => '', '_priority' => 3, '_ts' => 1700000000],
                ];
                $tiedB = array_reverse($tiedA);
                $sortedA = array_column(wp_mem_commands_sort_and_paginate_follow_ups($tiedA, 1, 12)['items'], 'id');
                $sortedB = array_column(wp_mem_commands_sort_and_paginate_follow_ups($tiedB, 1, 12)['items'], 'id');

                echo json_encode([
                    'empty' => $empty,
                    'page1Of12' => [
                        'count' => $page1Of12['count'],
                        'len' => count($page1Of12['items']),
                        'pagination' => $page1Of12['pagination'],
                    ],
                    'clampedOf12' => [
                        'count' => $clampedOf12['count'],
                        'len' => count($clampedOf12['items']),
                        'pagination' => $clampedOf12['pagination'],
                    ],
                    'page1Of13' => [
                        'count' => $page1Of13['count'],
                        'ids' => array_column($page1Of13['items'], 'pageId'),
                        'pagination' => $page1Of13['pagination'],
                    ],
                    'page2Of13' => [
                        'count' => $page2Of13['count'],
                        'ids' => array_column($page2Of13['items'], 'pageId'),
                        'pagination' => $page2Of13['pagination'],
                    ],
                    'sortedA' => $sortedA,
                    'sortedB' => $sortedB,
                ], JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );

    assert.deepEqual(phpPaging.empty, {
        items: [],
        count: 0,
        pagination: { page: 1, perPage: 12, total: 0, totalPages: 1, hasMore: false },
    });
    assert.deepEqual(phpPaging.page1Of12, {
        count: 12,
        len: 12,
        pagination: { page: 1, perPage: 12, total: 12, totalPages: 1, hasMore: false },
    });
    assert.deepEqual(phpPaging.clampedOf12, {
        count: 12,
        len: 12,
        pagination: { page: 1, perPage: 12, total: 12, totalPages: 1, hasMore: false },
    });
    assert.deepEqual(phpPaging.page1Of13, {
        count: 13,
        ids: [13, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2],
        pagination: { page: 1, perPage: 12, total: 13, totalPages: 2, hasMore: true },
    });
    assert.deepEqual(phpPaging.page2Of13, {
        count: 13,
        ids: [1],
        pagination: { page: 2, perPage: 12, total: 13, totalPages: 2, hasMore: false },
    });
    const combined = [...phpPaging.page1Of13.ids, ...phpPaging.page2Of13.ids];
    assert.equal(combined.length, 13);
    assert.equal(new Set(combined).size, 13, 'All 13 follow-ups reachable without omissions or duplicates');
    assert.deepEqual(phpPaging.sortedA, ['c-item', 'a-item', 'b-item']);
    assert.deepEqual(phpPaging.sortedB, ['c-item', 'a-item', 'b-item']);
});

test('#421 standalone task follow-ups apply due-date, ownership, completion, and mid-pagination access rules', () => {
    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const result = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                require $argv[1];

                $today = '2026-12-22';
                $viewer = 2;

                $candidates = [
                    // Overdue unassigned standalone task (existing quick-capture storage).
                    [
                        'pageId' => 101,
                        'title' => 'Collect invoices',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => 'To do', 'due_date' => '2025-01-01'],
                        'updated' => '2026-12-21T10:00:00+00:00',
                        'ts' => 1797847200,
                    ],
                    // Overdue assigned standalone task for viewer.
                    [
                        'pageId' => 102,
                        'title' => 'Confirm speaker badges',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => 'In progress', 'due_date' => '2025-01-05', 'owner' => 2],
                        'updated' => '2026-12-21T09:00:00+00:00',
                        'ts' => 1797843600,
                    ],
                    // Overdue standalone task assigned to another user (still open if readable, lower priority than mine).
                    [
                        'pageId' => 103,
                        'title' => 'Review catering quote',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => 'To do', 'due_date' => '2025-01-03', 'owner' => 1],
                        'updated' => '2026-12-21T08:00:00+00:00',
                        'ts' => 1797840000,
                    ],
                    // Upcoming standalone task assigned to viewer via array owner.
                    [
                        'pageId' => 104,
                        'title' => 'Prepare welcome slides',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => 'To do', 'due_date' => '2027-02-01', 'owner' => [1, 2]],
                        'updated' => '2026-12-21T07:00:00+00:00',
                        'ts' => 1797836400,
                    ],
                    // Due today (not overdue) unassigned standalone task.
                    [
                        'pageId' => 105,
                        'title' => 'Send day-of reminder',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => 'To do', 'due_date' => '2026-12-22'],
                        'updated' => '2026-12-21T06:00:00+00:00',
                        'ts' => 1797832800,
                    ],
                    // Completed overdue assigned standalone task (must be excluded).
                    [
                        'pageId' => 106,
                        'title' => 'Completed overdue task',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => 'Done', 'due_date' => '2025-01-01', 'owner' => 2],
                        'updated' => '2026-12-21T11:00:00+00:00',
                        'ts' => 1797850800,
                    ],
                    // Archived standalone task (must be excluded).
                    [
                        'pageId' => 107,
                        'title' => 'Archived standalone task',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => 'Archived', 'due_date' => '2025-01-01'],
                        'updated' => '2026-12-21T11:00:00+00:00',
                        'ts' => 1797850800,
                    ],
                    // Ordinary draft note without task storage (must be excluded).
                    [
                        'pageId' => 108,
                        'title' => 'Scratch note',
                        'capturedKind' => 'note',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => [],
                        'updated' => '2026-12-21T11:00:00+00:00',
                        'ts' => 1797850800,
                    ],
                    // Standalone task with empty fields and another owner only (irrelevant to viewer).
                    [
                        'pageId' => 109,
                        'title' => 'Blank task for other owner',
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'databaseName' => '',
                        'fields' => ['status' => '', 'due_date' => '', 'owner' => 99],
                        'updated' => '2026-12-21T11:00:00+00:00',
                        'ts' => 1797850800,
                    ],
                    // Database task alongside standalone tasks (overdue, assigned to viewer, earlier due date).
                    [
                        'pageId' => 110,
                        'title' => 'DB overdue task',
                        'capturedKind' => '',
                        'databaseId' => 50,
                        'databaseName' => 'Tracker',
                        'fields' => ['status' => 'To do', 'due_date' => '2025-01-02', 'owner' => 2],
                        'updated' => '2026-12-21T05:00:00+00:00',
                        'ts' => 1797829200,
                    ],
                ];

                $built = [];
                foreach ($candidates as $cand) {
                    $item = wp_mem_commands_build_task_followup($cand, $viewer, $today);
                    if (null !== $item) {
                        $built[] = $item;
                    }
                }
                $ordered = wp_mem_commands_sort_and_paginate_follow_ups($built, 1, 12);

                // Access revocation between pages: 13 accessible -> 12 after revoking 1 item -> page 2 clamps to page 1.
                $beforeRevoke = [];
                for ($i = 1; $i <= 13; $i++) {
                    $beforeRevoke[] = wp_mem_commands_build_task_followup([
                        'pageId' => 200 + $i,
                        'title' => 'Task ' . $i,
                        'capturedKind' => 'task',
                        'databaseId' => 0,
                        'fields' => ['status' => 'To do', 'due_date' => '2025-01-01'],
                        'updated' => '2026-12-21T10:00:00+00:00',
                        'ts' => 1797847200,
                    ], $viewer, $today);
                }
                $p1 = wp_mem_commands_sort_and_paginate_follow_ups($beforeRevoke, 1, 12);
                $afterRevoke = array_values(array_filter($beforeRevoke, static fn($row) => 213 !== $row['pageId']));
                $p2AfterRevoke = wp_mem_commands_sort_and_paginate_follow_ups($afterRevoke, 2, 12);

                echo json_encode([
                    'isStandaloneTask' => [
                        'capturedTask' => wp_mem_commands_is_standalone_task('task', []),
                        'noteWithDue' => wp_mem_commands_is_standalone_task('note', ['due_date' => '2025-01-01']),
                        'plainNote' => wp_mem_commands_is_standalone_task('note', []),
                        'plainDraft' => wp_mem_commands_is_standalone_task('', []),
                    ],
                    'ordered' => $ordered,
                    'beforeRevoke' => [
                        'count' => $p1['count'],
                        'pagination' => $p1['pagination'],
                    ],
                    'afterRevoke' => [
                        'count' => $p2AfterRevoke['count'],
                        'ids' => array_column($p2AfterRevoke['items'], 'pageId'),
                        'pagination' => $p2AfterRevoke['pagination'],
                    ],
                ], JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );

    assert.deepEqual(result.isStandaloneTask, {
        capturedTask: true,
        noteWithDue: true,
        plainNote: false,
        plainDraft: false,
    });

    assert.deepEqual(
        result.ordered.items.map((item) => ({
            pageId: item.pageId,
            overdue: item.overdue,
            assignedToMe: item.assignedToMe,
            databaseId: item.databaseId,
            databaseName: item.databaseName,
        })),
        [
            { pageId: 110, overdue: true, assignedToMe: true, databaseId: 50, databaseName: 'Tracker' },
            { pageId: 102, overdue: true, assignedToMe: true, databaseId: 0, databaseName: '' },
            { pageId: 101, overdue: true, assignedToMe: false, databaseId: 0, databaseName: '' },
            { pageId: 103, overdue: true, assignedToMe: false, databaseId: 0, databaseName: '' },
            { pageId: 104, overdue: false, assignedToMe: true, databaseId: 0, databaseName: '' },
            { pageId: 105, overdue: false, assignedToMe: false, databaseId: 0, databaseName: '' },
        ],
        'Order: overdue+mine (DB 110 due 01-02 before standalone 102 due 01-05), then overdue+not-mine (101 due 01-01 before 103 due 01-03), then upcoming+mine (104), then upcoming+not-mine (105 due today). Excluded: 106 (Done), 107 (Archived), 108 (note), 109 (empty/other).'
    );
    assert.equal(result.ordered.count, 6);

    assert.deepEqual(result.beforeRevoke, {
        count: 13,
        pagination: { page: 1, perPage: 12, total: 13, totalPages: 2, hasMore: true },
    });
    assert.equal(result.afterRevoke.count, 12);
    assert.deepEqual(result.afterRevoke.pagination, {
        page: 1,
        perPage: 12,
        total: 12,
        totalPages: 1,
        hasMore: false,
    });
    assert.equal(result.afterRevoke.ids.includes(213), false, 'Revoked item stays hidden after access change');
    assert.equal(result.afterRevoke.ids.includes(201), true, 'Former 13th item remains reachable after revocation');
});

test('#67 inbox target parsing normalizes comment, private note and legacy inbox entries', () => {
    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const parse = (entry) =>
        JSON.parse(
            execFileSync(
                'php',
                [
                    '-r',
                    `
                    define('ABSPATH', dirname($argv[1]) . '/');
                    require $argv[1];
                    if (!function_exists('wp_mem_commands_parse_inbox_target')) {
                        fwrite(STDERR, 'Missing wp_mem_commands_parse_inbox_target');
                        exit(2);
                    }
                    $entry = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                    echo json_encode(wp_mem_commands_parse_inbox_target($entry), JSON_THROW_ON_ERROR);
                    `,
                    file,
                ],
                { input: JSON.stringify(entry), encoding: 'utf8' }
            )
        );

    assert.deepEqual(parse({ scope: 'comment', threadId: 'comment-42' }), {
        isNote: false,
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(parse({ scope: 'comment', threadId: '42' }), {
        isNote: false,
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(parse({ scope: 'comment', eventKey: 'comment:10:c-55:3' }), {
        isNote: false,
        scope: 'comment',
        threadId: '55',
    });
    assert.deepEqual(parse({ scope: 'note', threadId: 'note_abc123' }), {
        isNote: true,
        scope: 'note',
        threadId: 'note_abc123',
    });
    assert.deepEqual(parse({ threadId: 'note_legacy01' }), {
        isNote: true,
        scope: 'note',
        threadId: 'note_legacy01',
    });
    assert.deepEqual(parse({ eventKey: 'note:10:n-note_legacy02:2' }), {
        isNote: true,
        scope: 'note',
        threadId: 'note_legacy02',
    });
    assert.deepEqual(parse({ scope: 'note', threadId: '' }), {
        isNote: true,
        scope: '',
        threadId: '',
    });
    assert.deepEqual(parse({ scope: 'note', threadId: '../bad' }), {
        isNote: true,
        scope: '',
        threadId: '',
    });
    assert.deepEqual(parse({ scope: 'comment', threadId: 'comment-0' }), {
        isNote: false,
        scope: '',
        threadId: '',
    });
    assert.deepEqual(parse({ pageId: 10, message: 'Legacy alert without metadata' }), {
        isNote: false,
        scope: '',
        threadId: '',
    });
});

test('#36 searchDateRangeError, activeSearchFilters, and PHP inclusive date bounds reject reversed ranges instead of swapping', () => {
    assert.equal(searchDateRangeError({ from: '2026-04-05', to: '2026-04-12' }), '');
    assert.equal(searchDateRangeError({ from: '2026-04-10', to: '2026-04-10' }), '');
    assert.match(searchDateRangeError({ from: '2026-04-20', to: '2026-04-05' }), /From date.*To date/i);

    const params = normalizeSearchFilters({
        q: 'release',
        type: 'post',
        author: '2',
        from: '2026-04-05',
        to: '2026-04-12',
    });
    assert.deepEqual(
        activeSearchFilters(params, [
            { id: 1, name: 'admin' },
            { id: 2, name: 'editor' },
            { id: 3, name: 'commenter' },
        ]),
        [
            { key: 'type', label: 'Content: Post' },
            { key: 'author', label: 'Author: editor' },
            { key: 'from', label: 'From: 2026-04-05' },
            { key: 'to', label: 'To: 2026-04-12' },
        ]
    );
    assert.deepEqual(activeSearchFilters(normalizeSearchFilters({ q: 'release' }), []), []);

    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const phpDates = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                function absint($v) { return abs((int) $v); }
                require $argv[1];
                echo json_encode([
                    'reversed' => wp_mem_commands_validate_date_range('2026-04-20', '2026-04-05'),
                    'malformed' => wp_mem_commands_validate_date_range('2026-02-30', '2026-04-05'),
                    'valid' => wp_mem_commands_validate_date_range('2026-04-05', '2026-04-12'),
                    'onStart' => wp_mem_commands_date_in_range('2026-04-05', '2026-04-05', '2026-04-12'),
                    'onEnd' => wp_mem_commands_date_in_range('2026-04-12', '2026-04-05', '2026-04-12'),
                    'beforeStart' => wp_mem_commands_date_in_range('2026-04-04', '2026-04-05', '2026-04-12'),
                    'afterEnd' => wp_mem_commands_date_in_range('2026-04-13', '2026-04-05', '2026-04-12'),
                ], JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.equal(phpDates.reversed.code, 'wp_mem_invalid_date_range');
    assert.match(phpDates.reversed.error, /From date.*To date/i);
    assert.equal(phpDates.malformed.code, 'wp_mem_invalid_date');
    assert.deepEqual(phpDates.valid, { from: '2026-04-05', to: '2026-04-12', code: '', error: '' });
    assert.equal(phpDates.onStart, true);
    assert.equal(phpDates.onEnd, true);
    assert.equal(phpDates.beforeStart, false);
    assert.equal(phpDates.afterEnd, false);
});

test('#753 search controls identify workspace content and database records separately', () => {
    assert.equal(searchLabels.workspace, 'Search workspace');
    assert.equal(searchLabels.records, 'Search records');
    assert.ok(!workspaceSearchTypes.includes('record'));
});

test('#35 workspace filters offer only searchable content and preserve older record requests (#691)', () => {
    assert.deepEqual(workspaceSearchTypes, ['all', 'page', 'post', 'comment']);
    for (const type of [...workspaceSearchTypes, 'record']) {
        assert.equal(normalizeSearchFilters({ type }).type, type);
    }
});

test('#35 empty-search recovery offers broadening, accessible browsing, and permission-checked actions (#385)', () => {
    const editorWithFilters = buildSearchRecovery({
        query: 'transfer policy',
        filters: { type: 'record', author: 0, from: '', to: '' },
        accessiblePages: [
            { id: 10, title: 'Workshop Guide' },
            { id: 11, title: 'Booking Notes' },
        ],
        accessibleDatabases: [{ id: 20, title: 'Workshops' }],
        canCreate: true,
        workspaceEmpty: false,
    });
    assert.equal(editorWithFilters.reason, 'filters_active');
    assert.deepEqual(
        editorWithFilters.actions.map((a) => a.id),
        ['clear-filters', 'clear-query', 'home', 'databases', 'new', 'help']
    );
    assert.deepEqual(
        editorWithFilters.suggestedPages.map((p) => p.id),
        [10, 11]
    );
    assert.equal(
        editorWithFilters.actions.some((a) => ['capture', 'notification-settings'].includes(a.id)),
        false,
        'Recovery must leave unrelated Quick capture and notification actions alone'
    );

    const readerEmpty = buildSearchRecovery({
        query: 'transfer policy',
        filters: { type: 'all' },
        accessiblePages: [],
        accessibleDatabases: [],
        canCreate: false,
        workspaceEmpty: true,
    });
    assert.equal(readerEmpty.reason, 'workspace_empty');
    assert.match(readerEmpty.message, /Team Wiki is unavailable/i);
    assert.match(readerEmpty.message, /Ask the page owner.*site administrator/);
    assert.deepEqual(
        readerEmpty.actions.map((a) => a.id),
        ['clear-query', 'home', 'help']
    );
    assert.deepEqual(readerEmpty.suggestedPages, []);

    // An open sidebar can predate a revoked grant. Only suggest documents confirmed by this response.
    const afterRevoke = {
        query: 'missing',
        accessiblePages: [{ id: 8, title: 'Revoked' }],
        serverRecovery: { reason: 'query_no_match', suggestions: [{ id: 'browse-pages' }] },
    };
    assert.deepEqual(buildSearchRecovery(afterRevoke).suggestedPages, []);
    const fresh = [{ id: 12, title: 'Still readable' }];
    afterRevoke.serverRecovery.suggestedPages = fresh;
    assert.deepEqual(buildSearchRecovery(afterRevoke).suggestedPages, fresh);
    // The first grant can arrive after the sidebar reported an empty workspace.
    const firstGrant = buildSearchRecovery({ ...afterRevoke, workspaceEmpty: true });
    assert.equal(firstGrant.reason, 'query_no_match');
    assert.deepEqual(firstGrant.suggestedPages, fresh);

    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const phpRecovery = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                function absint($v) { return abs((int) $v); }
                require $argv[1];
                echo json_encode([
                    'reader' => wp_mem_commands_build_search_recovery([
                        'query' => 'transfer policy',
                        'type' => 'all',
                        'accessibleDocs' => 1,
                        'accessibleDbs' => 0,
                        'canCreatePage' => false,
                    ]),
                    'editor' => wp_mem_commands_build_search_recovery([
                        'query' => 'transfer policy',
                        'type' => 'record',
                        'accessibleDocs' => 2,
                        'accessibleDbs' => 1,
                        'canCreatePage' => true,
                    ]),
                ], JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.equal(phpRecovery.reader.reason, 'query_no_match');
    assert.equal(phpRecovery.reader.accessibleCount, 1);
    assert.equal(
        phpRecovery.reader.suggestions.some((s) => s.id === 'create-page'),
        false
    );
    assert.equal(
        phpRecovery.reader.suggestions.some((s) => s.id === 'browse-wiki'),
        false
    );
    assert.match(phpRecovery.reader.message, /Team Wiki is unavailable/i);
    assert.equal(phpRecovery.editor.reason, 'filters_active');
    assert.match(phpRecovery.editor.message, /Team Wiki is unavailable/);
    assert.equal(
        phpRecovery.editor.suggestions.some((s) => s.id === 'clear-filters'),
        true
    );
    assert.equal(
        phpRecovery.editor.suggestions.some((s) => s.id === 'create-page'),
        true
    );
});

test('#418 allowed server suggestions map only to available workspace actions (#35)', () => {
    assert.deepEqual(mapSearchRecoverySuggestion({ id: 'browse-wiki' }, { canBrowseWiki: true }), {
        id: 'wiki',
        label: 'Browse Team Wiki',
    });
    assert.equal(mapSearchRecoverySuggestion({ id: 'browse-wiki' }, { canBrowseWiki: false }), null);
    assert.equal(mapSearchRecoverySuggestion({ id: 'create-page' }, { canCreate: false }), null);
    assert.deepEqual(mapSearchRecoverySuggestion({ id: 'create-page' }, { canCreate: true }), {
        id: 'new',
        label: 'Start a new page',
    });
    assert.equal(mapSearchRecoverySuggestion({ id: 'browse-databases' }, { canBrowseDatabases: false }), null);
    assert.equal(mapSearchRecoverySuggestion({ id: 'clear-filters' }, { hasFilters: false }), null);
    assert.equal(mapSearchRecoverySuggestion({ id: 'clear-query' }, { hasQuery: false }), null);
    assert.equal(mapSearchRecoverySuggestion({ id: 'unknown-action' }, {}), null);
    assert.equal(mapSearchRecoverySuggestion(null, {}), null);
});

test('#35 local recovery distinguishes a refreshing directory from an empty workspace (#688)', () => {
    const local = {
        query: 'missing',
        workspaceEmpty: false,
        wikiHomes: [{ id: 8, kind: 'legacy', title: 'Team Wiki' }],
    };
    const pending = buildSearchRecovery(local);
    assert.equal(pending.reason, 'query_no_match');
    assert.equal(pending.actions.some(({ id }) => id === 'wiki'), true);
    assert.equal(pending.actions.some(({ id }) => id === 'databases'), false);

    const accessibleDatabases = [{ id: 12, title: 'Previous title' }];
    const refreshing = buildSearchRecovery({ ...local, accessibleDatabases });
    assert.equal(refreshing.actions.some(({ id }) => id === 'databases'), true);
    assert.doesNotMatch(JSON.stringify(refreshing), /Previous title/);

    const empty = buildSearchRecovery({
        ...local,
        accessibleDatabases,
        serverRecovery: { reason: 'workspace_empty', suggestions: [] },
    });
    assert.equal(empty.reason, 'workspace_empty');
    assert.deepEqual(empty.actions, []);
});

test('#35 empty-search recovery avoids duplicate actions and falls back when unavailable (#418)', () => {
    const serverSuggestions = [
        { id: 'clear-query', label: 'Show all accessible items', ability: 'wp-mem/search-workspace' },
        { id: 'browse-pages', label: 'Browse accessible pages', ability: 'wp-mem/get-tree' },
        { id: 'browse-databases', label: 'Browse accessible databases', ability: 'wp-mem/list-databases' },
        { id: 'browse-wiki', label: 'Check the team wiki', ability: 'wp-mem/get-wiki-index' },
        { id: 'create-page', label: 'Start a new page', ability: 'wp-mem/create-document' },
        { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
    ];

    const wikiRecovery = buildSearchRecovery({
        query: 'wiki',
        filters: { type: 'all' },
        accessiblePages: [{ id: 10, title: 'Public Guide' }],
        accessibleDatabases: [{ id: 20, title: 'Ops Tracker' }],
        canCreate: true,
        canBrowseDatabases: true,
        canBrowseWiki: true,
        workspaceEmpty: false,
        serverRecovery: {
            reason: 'query_no_match',
            accessibleCount: 2,
            message: 'No matching results.',
            suggestions: serverSuggestions,
        },
    });
    assert.equal(wikiRecovery.reason, 'query_no_match');
    assert.deepEqual(
        wikiRecovery.actions.map((a) => a.id),
        ['clear-query', 'home', 'databases', 'wiki', 'new', 'help']
    );
    assert.equal(wikiRecovery.actions.filter((a) => a.id === 'wiki').length, 1);
    assert.match(wikiRecovery.actions.find((a) => a.id === 'wiki').label, /Team Wiki/);
    assert.doesNotMatch(wikiRecovery.message, /unavailable/i);

    const genericRecovery = buildSearchRecovery({
        query: 'workshop385transfer',
        filters: { type: 'record' },
        accessiblePages: [{ id: 10, title: 'Public Guide' }],
        accessibleDatabases: [{ id: 20, title: 'Ops Tracker' }],
        canCreate: true,
        canBrowseDatabases: true,
        canBrowseWiki: true,
        workspaceEmpty: false,
        serverRecovery: {
            reason: 'filters_active',
            accessibleCount: 2,
            message: 'No matching results with current filters.',
            suggestions: [
                { id: 'clear-filters', label: 'Search without filters', ability: 'wp-mem/search-workspace' },
                ...serverSuggestions,
            ],
        },
    });
    assert.equal(genericRecovery.reason, 'filters_active');
    assert.doesNotMatch(genericRecovery.message, /Team Wiki is unavailable/);
    assert.deepEqual(
        genericRecovery.actions.map((a) => a.id),
        ['clear-filters', 'clear-query', 'home', 'databases', 'wiki', 'new', 'help']
    );

    const deduped = buildSearchRecovery({
        query: 'wiki',
        filters: { type: 'all' },
        accessiblePages: [{ id: 10, title: 'Public Guide' }],
        accessibleDatabases: [{ id: 20, title: 'Ops Tracker' }],
        canCreate: true,
        canBrowseDatabases: true,
        canBrowseWiki: true,
        serverRecovery: {
            reason: 'query_no_match',
            accessibleCount: 2,
            suggestions: [
                { id: 'browse-wiki', label: 'Check the team wiki', ability: 'wp-mem/get-wiki-index' },
                { id: 'browse-wiki', label: 'Duplicate wiki', ability: 'wp-mem/get-wiki-index' },
                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
                { id: 'help', label: 'Duplicate help', ability: 'wp-mem/get-workspace-help' },
            ],
        },
        existingActionIds: ['help'],
    });
    assert.deepEqual(
        deduped.actions.map((a) => a.id),
        ['wiki'],
        'Duplicate server suggestions and overlap with already-rendered commands never produce duplicates.'
    );

    const wikiAlreadyInCommands = buildSearchRecovery({
        query: 'wiki',
        filters: { type: 'all' },
        canCreate: false,
        canBrowseWiki: true,
        serverRecovery: {
            reason: 'query_no_match',
            accessibleCount: 1,
            suggestions: [
                { id: 'clear-query', label: 'Show all accessible items', ability: 'wp-mem/search-workspace' },
                { id: 'browse-wiki', label: 'Check the team wiki', ability: 'wp-mem/get-wiki-index' },
                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
            ],
        },
        existingActionIds: new Set(['wiki']),
    });
    assert.deepEqual(
        wikiAlreadyInCommands.actions.map((a) => a.id),
        ['clear-query', 'help']
    );
    assert.doesNotMatch(wikiAlreadyInCommands.message, /unavailable/i);

    const restrictedReader = buildSearchRecovery({
        query: 'payroll',
        filters: { type: 'all' },
        accessiblePages: [{ id: 10, title: 'Public Guide' }],
        accessibleDatabases: [],
        canCreate: false,
        canBrowseDatabases: true,
        canBrowseWiki: true,
        serverRecovery: {
            reason: 'query_no_match',
            accessibleCount: 1,
            suggestions: [
                { id: 'clear-query', label: 'Show all accessible items', ability: 'wp-mem/search-workspace' },
                { id: 'browse-pages', label: 'Browse accessible pages', ability: 'wp-mem/get-tree' },
                { id: 'browse-wiki', label: 'Check the team wiki', ability: 'wp-mem/get-wiki-index' },
                { id: 'create-page', label: 'Start a new page', ability: 'wp-mem/create-document' },
                { id: 'unknown-destination', label: 'Secret admin tool', ability: 'wp-mem/unknown' },
                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
            ],
        },
    });
    assert.deepEqual(
        restrictedReader.actions.map((a) => a.id),
        ['clear-query', 'home', 'wiki', 'help'],
        'Restricted reader and users without valid destinations see no unavailable, unauthorized, or unknown actions.'
    );

    const noWikiDestination = buildSearchRecovery({
        query: 'wiki',
        filters: { type: 'all' },
        accessiblePages: [],
        accessibleDatabases: [],
        canCreate: false,
        canBrowseDatabases: false,
        canBrowseWiki: false,
        workspaceEmpty: true,
        serverRecovery: {
            reason: 'workspace_empty',
            accessibleCount: 0,
            suggestions: [
                { id: 'clear-query', label: 'Show all accessible items', ability: 'wp-mem/search-workspace' },
                { id: 'browse-databases', label: 'Browse accessible databases', ability: 'wp-mem/list-databases' },
                { id: 'browse-wiki', label: 'Check the team wiki', ability: 'wp-mem/get-wiki-index' },
                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
            ],
        },
    });
    assert.equal(noWikiDestination.reason, 'workspace_empty');
    assert.match(noWikiDestination.message, /Team Wiki is unavailable/i);
    assert.match(noWikiDestination.message, /Ask the page owner.*site administrator/);
    assert.deepEqual(
        noWikiDestination.actions.map((a) => a.id),
        ['clear-query', 'help']
    );

    const serverOmittedWiki = buildSearchRecovery({
        query: 'wiki',
        filters: { type: 'all' },
        accessiblePages: [{ id: 10, title: 'Public Guide' }],
        canCreate: false,
        canBrowseWiki: true,
        serverRecovery: {
            reason: 'query_no_match',
            accessibleCount: 1,
            suggestions: [
                { id: 'clear-query', label: 'Show all accessible items', ability: 'wp-mem/search-workspace' },
                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
            ],
        },
    });
    assert.deepEqual(
        serverOmittedWiki.actions.map((a) => a.id),
        ['clear-query', 'help']
    );
    assert.match(serverOmittedWiki.message, /Team Wiki is unavailable/i);
    assert.match(serverOmittedWiki.message, /browse accessible pages/i);
    const filtered = buildSearchRecovery({
        filters: { type: 'record' },
        serverRecovery: { reason: 'filters_active', suggestions: [{ id: 'clear-filters' }] },
    });
    assert.match(filtered.message, /Active filters.*Team Wiki is unavailable/);

    const unavailableFallback = buildSearchRecovery({
        query: 'wiki',
        filters: { type: 'all' },
        accessiblePages: [{ id: 10, title: 'Public Guide' }],
        accessibleDatabases: [{ id: 20, title: 'Ops Tracker' }],
        canCreate: false,
        canBrowseDatabases: true,
        canBrowseWiki: true,
        serverRecovery: null,
        existingActionIds: ['home'],
    });
    assert.deepEqual(
        unavailableFallback.actions.map((a) => a.id),
        ['clear-query', 'databases', 'help'],
        'Unavailable response (missing/malformed server recovery) preserves permission-checked local recovery.'
    );

    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const phpWikiRecovery = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                function absint($v) { return abs((int) $v); }
                require $argv[1];
                echo json_encode([
                    'allowed' => wp_mem_commands_build_search_recovery([
                        'query' => 'wiki',
                        'type' => 'all',
                        'accessibleDocs' => 1,
                        'accessibleDbs' => 0,
                        'canCreatePage' => false,
                        'canBrowseWiki' => true,
                    ]),
                    'disallowed' => wp_mem_commands_build_search_recovery([
                        'query' => 'wiki',
                        'type' => 'all',
                        'accessibleDocs' => 1,
                        'accessibleDbs' => 0,
                        'canCreatePage' => false,
                        'canBrowseWiki' => false,
                    ]),
                ], JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.equal(
        phpWikiRecovery.allowed.suggestions.filter((s) => s.id === 'browse-wiki').length,
        1
    );
    assert.doesNotMatch(phpWikiRecovery.allowed.message, /unavailable/i);
    assert.equal(
        phpWikiRecovery.disallowed.suggestions.some((s) => s.id === 'browse-wiki'),
        false
    );
    assert.doesNotMatch(phpWikiRecovery.disallowed.message, /browse [^.]*team wiki/i);
    assert.match(phpWikiRecovery.disallowed.message, /Team Wiki is unavailable/i);
});

test('#35 omits Team Wiki browsing from empty search when no wiki pages are accessible (#457)', () => {
    const emptyWorkspace = buildSearchRecovery({
        query: '',
        filters: { type: 'all' },
        accessiblePages: [],
        accessibleDatabases: [],
        canCreate: false,
        canBrowseDatabases: true,
        canBrowseWiki: true,
        workspaceEmpty: true,
        serverRecovery: {
            reason: 'workspace_empty',
            accessibleCount: 0,
            suggestions: [
                { id: 'browse-wiki', label: 'Check the team wiki', ability: 'wp-mem/get-wiki-index' },
                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
            ],
        },
    });
    assert.equal(emptyWorkspace.reason, 'workspace_empty');
    assert.equal(emptyWorkspace.actions.some((a) => a.id === 'wiki'), false);
    assert.deepEqual(
        emptyWorkspace.actions.map((a) => a.id),
        ['help']
    );
    assert.match(emptyWorkspace.message, /Team Wiki is unavailable/);
    assert.match(emptyWorkspace.message, /under Shared in the sidebar/);
    assert.match(emptyWorkspace.message, /Ask the page owner/);
    assert.match(emptyWorkspace.message, /site administrator/);

    const noAccessibleWiki = buildSearchRecovery({
        query: 'handbook',
        filters: { type: 'all' },
        accessiblePages: [{ id: 10, title: 'Shared Brief' }],
        accessibleDatabases: [],
        canCreate: false,
        canBrowseWiki: true,
        workspaceEmpty: false,
        serverRecovery: {
            reason: 'query_no_match',
            accessibleCount: 1,
            suggestions: [
                { id: 'clear-query', label: 'Show all accessible items', ability: 'wp-mem/search-workspace' },
                { id: 'browse-pages', label: 'Browse accessible pages', ability: 'wp-mem/get-tree' },
                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
            ],
        },
    });
    assert.equal(noAccessibleWiki.reason, 'query_no_match');
    assert.equal(noAccessibleWiki.actions.some((a) => a.id === 'wiki'), false);
    assert.deepEqual(
        noAccessibleWiki.actions.map((a) => a.id),
        ['clear-query', 'home', 'help']
    );
    assert.match(noAccessibleWiki.message, /Team Wiki is unavailable/);
    assert.match(noAccessibleWiki.message, /browse accessible pages/);

    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const phpResult = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                function absint($v) { return abs((int) $v); }
                $GLOBALS['test_can_read'] = true;
                $GLOBALS['test_wiki_total'] = 0;
                function current_user_can($cap) { return 'read' === $cap && ! empty($GLOBALS['test_can_read']); }
                class WP_Mem_Feature_38_Wiki {
                    public static function build_index() {
                        return [
                            'rootPageId' => $GLOBALS['test_wiki_total'] > 0 ? 42 : 0,
                            'totalPages' => $GLOBALS['test_wiki_total'],
                        ];
                    }
                }
                require $argv[1];
                $empty_wiki = wp_mem_commands_has_accessible_wiki();
                $GLOBALS['test_wiki_total'] = 2;
                $accessible_wiki = wp_mem_commands_has_accessible_wiki();
                $GLOBALS['test_can_read'] = false;
                $denied_wiki = wp_mem_commands_has_accessible_wiki();
                echo json_encode([
                    'emptyWiki' => $empty_wiki,
                    'accessibleWiki' => $accessible_wiki,
                    'deniedWiki' => $denied_wiki,
                    'workspaceEmpty' => wp_mem_commands_build_search_recovery([
                        'query' => '',
                        'type' => 'all',
                        'accessibleDocs' => 0,
                        'accessibleDbs' => 0,
                        'canCreatePage' => false,
                        'canBrowseWiki' => true,
                    ]),
                    'dbOnlyNoDocs' => wp_mem_commands_build_search_recovery([
                        'query' => 'wiki',
                        'type' => 'all',
                        'accessibleDocs' => 0,
                        'accessibleDbs' => 1,
                        'canCreatePage' => false,
                        'canBrowseWiki' => true,
                    ]),
                ], JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.equal(phpResult.emptyWiki, false);
    assert.equal(phpResult.accessibleWiki, true);
    assert.equal(phpResult.deniedWiki, false);
    assert.equal(phpResult.workspaceEmpty.reason, 'workspace_empty');
    assert.equal(phpResult.workspaceEmpty.suggestions.some((s) => s.id === 'browse-wiki'), false);
    assert.match(phpResult.workspaceEmpty.message, /Team Wiki is unavailable/i);
    assert.match(phpResult.workspaceEmpty.message, /Shared in the sidebar.*page owner.*site administrator/i);
    assert.equal(phpResult.dbOnlyNoDocs.suggestions.some((s) => s.id === 'browse-wiki'), false);
    assert.equal(phpResult.dbOnlyNoDocs.suggestions.some((s) => s.id === 'browse-databases'), true);
    assert.match(phpResult.dbOnlyNoDocs.message, /Team Wiki is unavailable/i);
});

test('#38 recovery discards stale suggestions when another handbook remains readable (#496)', () => {
    const recovery = buildSearchRecovery({
        query: 'notes',
        serverRecovery: {
            reason: 'query_no_match',
            wikiHomes: [{ id: 11, kind: 'home', title: 'Public notes' }],
            suggestions: [
                { id: 'browse-wiki', label: 'Check the team wiki' },
                { id: 'browse-wiki-home:10', pageId: 10, label: 'Open Restricted' },
                { id: 'browse-wiki-home:11', pageId: 11, label: 'Open Old title' },
                { id: 'help', label: 'Open Workspace help' },
            ],
        },
    });
    assert.deepEqual(recovery.actions.map(({ id }) => id), ['read:11', 'help']);
    assert.equal(recovery.actions[0].label, 'Open Public notes');
    assert.doesNotMatch(JSON.stringify(recovery), /Old title|Restricted/);
});

test('#38 empty-search recovery surfaces explicit readable handbook homes without duplicates and suppresses stale wiki actions (#496)', () => {
    assert.deepEqual(
        mapSearchRecoverySuggestion(
            { id: 'browse-wiki-home:42', pageId: 42, label: 'Open Engineering Handbook' },
            { canBrowseWiki: true }
        ),
        { id: 'read:42', view: 'read', pageId: 42, label: 'Open Engineering Handbook' }
    );
    assert.equal(
        mapSearchRecoverySuggestion(
            { id: 'browse-wiki-home:42', pageId: 42, label: 'Open Engineering Handbook' },
            { canBrowseWiki: false }
        ),
        null
    );

    const multiHomeRecovery = buildSearchRecovery({
        query: 'handbook',
        canBrowseWiki: true,
        serverRecovery: {
            reason: 'query_no_match',
            suggestions: [
                { id: 'clear-query', label: 'Show all accessible items' },
                { id: 'browse-pages', label: 'Browse accessible pages' },
                { id: 'browse-wiki-home:10', pageId: 10, label: 'Open Engineering Handbook' },
                { id: 'browse-wiki-home:20', pageId: 20, label: 'Open Product Handbook' },
                { id: 'browse-wiki-home:10', pageId: 10, label: 'Duplicate Engineering Handbook' },
                { id: 'help', label: 'Open Workspace help' },
            ],
            suggestedPages: [
                { id: 10, title: 'Engineering Handbook' },
                { id: 30, title: 'Standalone Notes' },
            ],
        },
    });
    assert.deepEqual(
        multiHomeRecovery.actions.map((a) => a.id),
        ['clear-query', 'home', 'read:10', 'read:20', 'help']
    );
    assert.deepEqual(
        multiHomeRecovery.suggestedPages.map((p) => p.id),
        [30],
        'Avoid duplicating Engineering Handbook (10) in suggestedPages when already offered as a wiki home action.'
    );
    assert.doesNotMatch(multiHomeRecovery.message, /unavailable/i);

    const staleDenied = buildSearchRecovery({
        query: 'handbook',
        canBrowseWiki: false,
        serverRecovery: {
            reason: 'query_no_match',
            suggestions: [
                { id: 'clear-query', label: 'Show all accessible items' },
                { id: 'browse-wiki-home:10', pageId: 10, label: 'Open Engineering Handbook' },
                { id: 'help', label: 'Open Workspace help' },
            ],
            suggestedPages: [],
        },
    });
    assert.deepEqual(
        staleDenied.actions.map((a) => a.id),
        ['clear-query', 'help'],
        'Stale explicit wiki home suggestions are suppressed when the workspace is empty or wiki browsing is disallowed.'
    );
    assert.match(staleDenied.message, /Team Wiki is unavailable/i);

    const phpHomesRecovery = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', __DIR__ . '/');
                function absint($n) { return abs((int) $n); }
                require $argv[1];
                $with_two_homes = wp_mem_commands_build_search_recovery([
                    'query' => 'onboarding',
                    'accessibleDocs' => 3,
                    'accessibleDbs' => 0,
                    'canCreatePage' => false,
                    'wikiHomes' => [
                        ['id' => 10, 'title' => 'Engineering Handbook', 'kind' => 'home'],
                        ['id' => 20, 'title' => 'Product Handbook', 'kind' => 'home'],
                        ['id' => 10, 'title' => 'Duplicate', 'kind' => 'home'],
                    ],
                ]);
                $with_no_homes = wp_mem_commands_build_search_recovery([
                    'query' => 'onboarding',
                    'accessibleDocs' => 3,
                    'accessibleDbs' => 0,
                    'canCreatePage' => false,
                    'wikiHomes' => [],
                ]);
                echo json_encode(['two' => $with_two_homes, 'none' => $with_no_homes], JSON_THROW_ON_ERROR);
                `,
                fileURLToPath(new URL('../includes/commands.php', import.meta.url)),
            ],
            { encoding: 'utf8' }
        )
    );
    assert.deepEqual(
        phpHomesRecovery.two.suggestions.filter((s) => s.id.startsWith('browse-wiki')).map((s) => ({
            id: s.id,
            pageId: s.pageId,
            label: s.label,
            ability: s.ability,
        })),
        [
            { id: 'browse-wiki-home:10', pageId: 10, label: 'Open Engineering Handbook', ability: 'wp-mem/get-document' },
            { id: 'browse-wiki-home:20', pageId: 20, label: 'Open Product Handbook', ability: 'wp-mem/get-document' },
        ]
    );
    assert.equal(phpHomesRecovery.two.wikiHomes.length, 2);
    assert.equal(phpHomesRecovery.none.suggestions.some((s) => s.id.startsWith('browse-wiki')), false);
    assert.deepEqual(phpHomesRecovery.none.wikiHomes, []);
});

test('#39 help role and topic matrix aligns visible controls, includes wiki guidance, and searches step text', () => {
    const editorTopics = buildHelpTopics({
        canCreate: true,
        canCreatePost: true,
        canEditPages: true,
        isMac: false,
    });
    assert.deepEqual(
        editorTopics.map((t) => t.id),
        ['editing', 'search', 'capture', 'sharing', 'wiki', 'imports', 'shortcuts']
    );
    const importSteps = editorTopics.find((t) => t.id === 'imports').steps.join(' ');
    assert.match(importSteps, /profile icon and choose Import.*CSV.*Notion ZIP/);
    assert.match(importSteps, /Trash next to Help at the bottom of the sidebar/);
    assert.match(importSteps, /WordPress logo next to the profile icon.*wp-admin/);
    assert.match(
        editorTopics.find((t) => t.id === 'wiki').steps.join(' '),
        /wiki shortcuts stay hidden.*Wiki setup in Export and history.*Verified.*Needs review/
    );
    const editorWithWikiTopics = buildHelpTopics({
        canCreate: true,
        canCreatePost: true,
        canEditPages: true,
        hasAccessibleWiki: true,
        isMac: false,
    });
    assert.match(
        editorWithWikiTopics.find((t) => t.id === 'wiki').steps.join(' '),
        /Open a readable handbook from the sidebar below Search.*Favorites.*Verified.*Needs review.*Mark editable wiki pages/
    );
    const readerWithWikiTopics = buildHelpTopics({
        canCreate: false,
        canCreatePost: false,
        canEditPages: false,
        hasAccessibleWiki: true,
        isMac: false,
    });
    assert.match(
        readerWithWikiTopics.find((t) => t.id === 'wiki').steps.join(' '),
        /Open a readable handbook from the sidebar below Search.*Favorites.*Verified.*Needs review/
    );
    assert.doesNotMatch(readerWithWikiTopics.find((t) => t.id === 'wiki').steps.join(' '), /Mark editable wiki pages|Wiki setup/);
    assert.equal(
        editorTopics.find((t) => t.id === 'shortcuts').shortcuts.some((s) => s.label.includes('Quick capture')),
        true
    );

    const viewOnlyReader = buildHelpTopics({
        canCreate: false,
        canCreatePost: false,
        canEditPages: false,
        hasAccessibleWiki: false,
        pageContext: { isDatabase: false, canEdit: false, canDiscuss: false, canShare: false },
    });
    assert.equal(viewOnlyReader.find((t) => t.id === 'imports').title, 'Exports and recovery');
    assert.doesNotMatch(viewOnlyReader.find((t) => t.id === 'imports').steps.join(' '), /\bImport\b/);
    assert.match(viewOnlyReader.find((t) => t.id === 'imports').steps.join(' '), /Trash next to Help.*WordPress logo next to the profile icon.*wp-admin/);
    assert.doesNotMatch(viewOnlyReader.find((t) => t.id === 'sharing').steps.join(' '), /\b(Share|Discuss)\b/);
    assert.doesNotMatch(viewOnlyReader.find((t) => t.id === 'editing').steps.join(' '), /\bNew page\b/);
    assert.match(viewOnlyReader.find((t) => t.id === 'wiki').steps.join(' '), /wiki shortcuts are hidden from the sidebar/);
    assert.doesNotMatch(viewOnlyReader.find((t) => t.id === 'wiki').steps.join(' '), /Mark editable wiki pages|Wiki setup|Open a readable handbook/);
    assert.equal(
        viewOnlyReader.find((t) => t.id === 'shortcuts').shortcuts.some((s) => s.label.includes('Quick capture')),
        false
    );

    const commenter = buildHelpTopics({
        canCreate: false,
        canCreatePost: false,
        canEditPages: false,
        pageContext: { isDatabase: false, canEdit: false, canDiscuss: true, canShare: false },
    });
    assert.match(commenter.find((t) => t.id === 'sharing').steps.join(' '), /\bDiscuss\b/, 'Reader with comment access on the open page sees Discuss guidance, still no Share or Import.');
    assert.doesNotMatch(commenter.find((t) => t.id === 'sharing').steps.join(' '), /\bShare\b/);

    assert.deepEqual(
        filterHelpTopics(viewOnlyReader, 'wiki').map((t) => t.id),
        ['wiki'],
        'Searching by \'wiki\' and by a phrase inside a step finds matching topics; unmatched returns empty.'
    );
    assert.deepEqual(
        filterHelpTopics(editorTopics, 'column type mapping').map((t) => t.id),
        ['imports']
    );
    assert.deepEqual(
        filterHelpTopics(viewOnlyReader, 'verification status').map((t) => t.id),
        ['wiki']
    );
    assert.deepEqual(filterHelpTopics(editorTopics, 'billing'), []);
});

test('#39 editing help matches active page, post, database, record, editor, and read-only contexts (#416)', () => {
    const editingOf = (options) => buildHelpTopics(options).find((t) => t.id === 'editing');
    const sharingOf = (options) => buildHelpTopics(options).find((t) => t.id === 'sharing');

    /** @type {{ canCreate: boolean, canCreatePost: boolean, canEditPages: boolean, pageContext: { objectType: 'database', isDatabase: boolean, canEdit: boolean, canCreateRecord: boolean, canDiscuss: boolean, canShare: boolean } }} */
    const editableDbOptions = {
        canCreate: true,
        canCreatePost: true,
        canEditPages: true,
        pageContext: {
            objectType: 'database',
            isDatabase: true,
            canEdit: true,
            canCreateRecord: true,
            canDiscuss: true,
            canShare: true,
        },
    };
    const editableDbSteps = editingOf(editableDbOptions).steps.join(' ');
    assert.equal(editableDbSteps.includes('Choose Edit in the page header'), false, 'Forced off for databases even if passed truthy.');
    assert.match(editableDbSteps, /Open a page or post/);
    assert.match(editableDbSteps, /open an editable record first/i);
    assert.match(editableDbSteps, /Edit properties/);
    assert.match(editableDbSteps, /New record/);
    assert.match(editableDbSteps, /Database options/);
    assert.equal(sharingOf(editableDbOptions).summary, 'Manage database access and guest links.');
    assert.match(sharingOf(editableDbOptions).steps.join(' '), /Use Share in the header/);
    assert.doesNotMatch(sharingOf(editableDbOptions).steps.join(' '), /\bDiscuss\b/);

    const scopedDbSteps = editingOf({
        canCreate: false,
        canCreatePost: false,
        canEditPages: false,
        pageContext: {
            objectType: 'database',
            isDatabase: true,
            canEdit: true,
            canCreateRecord: true,
            canDiscuss: false,
            canShare: false,
        },
    }).steps.join(' ');
    assert.equal(scopedDbSteps.includes('Choose Edit in the page header'), false, 'Scoped database collaborator without site-wide page creation rights.');
    assert.match(scopedDbSteps, /open an editable record first/i);
    assert.match(scopedDbSteps, /New record/);
    assert.doesNotMatch(scopedDbSteps, /New page/);

    const readOnlyDbSteps = editingOf({
        canCreate: false,
        canCreatePost: false,
        canEditPages: false,
        pageContext: {
            objectType: 'database',
            isDatabase: true,
            canEdit: false,
            canCreateRecord: false,
            canDiscuss: false,
            canShare: false,
        },
    }).steps.join(' ');
    assert.equal(readOnlyDbSteps.includes('Choose Edit in the page header'), false, 'Read-only database for a reader: no Edit, New record, Database options, or Edit properties.');
    assert.match(readOnlyDbSteps, /This database is view-only for your account\./);
    assert.match(readOnlyDbSteps, /Open a record to read it/);
    assert.doesNotMatch(readOnlyDbSteps, /New record|Database options|Edit properties|New page/);

    const editableRecordSteps = editingOf({
        canCreate: true,
        canEditPages: true,
        pageContext: { objectType: 'record', isRecord: true, canEdit: true, canDiscuss: true, canShare: true },
    }).steps.join(' ');
    assert.match(
        editableRecordSteps,
        /Choose Edit in the page header to update this record in the block editor, or Edit properties to change its database fields\./,
        'Editable vs read-only record.'
    );

    const readOnlyRecordSteps = editingOf({
        canCreate: false,
        canEditPages: false,
        pageContext: { objectType: 'record', isRecord: true, canEdit: false, canDiscuss: false, canShare: false },
    }).steps.join(' ');
    assert.equal(readOnlyRecordSteps.includes('Choose Edit in the page header'), false);
    assert.match(readOnlyRecordSteps, /This record is view-only for your account\./);
    assert.doesNotMatch(readOnlyRecordSteps, /Edit properties/);

    const editablePageSteps = editingOf({
        canCreate: true,
        canEditPages: true,
        pageContext: { objectType: 'page', canEdit: true, canDiscuss: true, canShare: true },
    }).steps.join(' ');
    assert.match(editablePageSteps, /Choose Edit in the page header to update this page in the block editor\./, 'Editable vs read-only page and post (including an editor/writer viewing another user\'s view-only page).');

    const viewOnlyPageForWriterSteps = editingOf({
        canCreate: true,
        canEditPages: true,
        pageContext: { objectType: 'page', canEdit: false, canDiscuss: false, canShare: false },
    }).steps.join(' ');
    assert.equal(viewOnlyPageForWriterSteps.includes('Choose Edit in the page header'), false);
    assert.match(viewOnlyPageForWriterSteps, /This page is view-only for your account\./);

    const editablePostSteps = editingOf({
        canCreate: true,
        canCreatePost: true,
        canEditPages: true,
        pageContext: { objectType: 'post', canEdit: true, canDiscuss: true, canShare: true },
    }).steps.join(' ');
    assert.match(editablePostSteps, /Choose Edit in the page header to update this post in the block editor\./);

    const readOnlyPostSteps = editingOf({
        canCreate: false,
        canCreatePost: false,
        canEditPages: false,
        pageContext: { objectType: 'post', canEdit: false, canDiscuss: false, canShare: false },
    }).steps.join(' ');
    assert.equal(readOnlyPostSteps.includes('Choose Edit in the page header'), false);
    assert.match(readOnlyPostSteps, /This post is view-only for your account\./);

    const activeEditRecord = editingOf({
        canCreate: true,
        canEditPages: true,
        pageContext: { objectType: 'record', isRecord: true, mode: 'edit', canEdit: true, canDiscuss: true, canShare: true },
    }).steps.join(' ');
    assert.equal(activeEditRecord.includes('Choose Edit in the page header'), false, 'Active block editor routes (edit, new, new-post) never suggest an absent Edit button.');
    assert.match(activeEditRecord, /You are editing this record in the block editor\. Choose Save in the page header/);

    const activeCreatePost = editingOf({
        canCreate: true,
        canCreatePost: true,
        canEditPages: true,
        pageContext: { objectType: 'post', mode: 'create', canEdit: true, canDiscuss: false, canShare: false },
    }).steps.join(' ');
    assert.equal(activeCreatePost.includes('Choose Edit in the page header'), false);
    assert.match(activeCreatePost, /You are creating a new post in the block editor\. Choose Save in the page header/);

    const dbTopics = buildHelpTopics(editableDbOptions);
    assert.deepEqual(
        filterHelpTopics(dbTopics, 'open an editable record').map((t) => t.id),
        ['editing']
    );
    assert.deepEqual(
        filterHelpTopics(dbTopics, 'Database options').map((t) => t.id),
        ['editing']
    );
    assert.deepEqual(filterHelpTopics(dbTopics, 'nonexistent-help-term'), []);
});

test('#416 buildHelpPageContext derives accurate screen type, mode, and fail-closed permissions across workspace routes', () => {
    assert.deepEqual(
        buildHelpPageContext({
            route: { view: 'database', id: 12 },
            header: { database: { id: 12, canEdit: true, canCreateRecord: true } },
            pageAccess: {
                hasPage: true,
                isDatabase: true,
                loaded: true,
                controls: { edit: true, discuss: false, share: true },
            },
        }),
        {
            objectType: 'database',
            isDatabase: true,
            isRecord: false,
            mode: 'view',
            canEdit: true,
            canCreateRecord: true,
            canDiscuss: false,
            canShare: true,
        },
        'Database route: editable, read-only, loading fallback, and fail-closed revocation.'
    );
    assert.deepEqual(
        buildHelpPageContext({
            route: { view: 'database', id: 12 },
            header: { database: { id: 12, canEdit: true, canCreateRecord: true } },
            pageAccess: {
                hasPage: true,
                isDatabase: true,
                loaded: true,
                controls: { edit: false, discuss: false, share: false },
            },
        }),
        {
            objectType: 'database',
            isDatabase: true,
            isRecord: false,
            mode: 'view',
            canEdit: false,
            canCreateRecord: false,
            canDiscuss: false,
            canShare: false,
        }
    );
    assert.deepEqual(
        buildHelpPageContext({
            route: { view: 'database', id: 12 },
            header: { title: 'Database' },
            pageAccess: { hasPage: false, isDatabase: false, loaded: false, controls: null },
        }),
        {
            objectType: 'database',
            isDatabase: true,
            isRecord: false,
            mode: 'view',
            canEdit: false,
            canCreateRecord: false,
            canDiscuss: false,
            canShare: false,
        }
    );

    assert.deepEqual(
        buildHelpPageContext({
            route: { view: 'read', id: 44 },
            header: { page: { id: 44, postType: 'wp_mem_record', canEdit: true } },
            pageAccess: {
                hasPage: true,
                isDatabase: false,
                isRecord: true,
                loaded: true,
                controls: { edit: true, discuss: true, share: false },
            },
        }),
        {
            objectType: 'record',
            isDatabase: false,
            isRecord: true,
            mode: 'read',
            canEdit: true,
            canCreateRecord: false,
            canDiscuss: true,
            canShare: false,
        },
        'Record, page, and post reading routes + fail-closed access checks.'
    );
    assert.deepEqual(
        buildHelpPageContext({
            route: { view: 'read', id: 45 },
            header: { page: { id: 45, postType: 'post', canEdit: false } },
            pageAccess: {
                hasPage: true,
                isDatabase: false,
                isRecord: false,
                loaded: true,
                controls: { edit: false, discuss: false, share: false },
            },
        }),
        {
            objectType: 'post',
            isDatabase: false,
            isRecord: false,
            mode: 'read',
            canEdit: false,
            canCreateRecord: false,
            canDiscuss: false,
            canShare: false,
        }
    );

    assert.deepEqual(
        buildHelpPageContext({
            route: { view: 'edit', id: 44 },
            header: { page: { id: 44, postType: 'page', canEdit: true } },
            pageAccess: {
                hasPage: true,
                isDatabase: false,
                isRecord: false,
                loaded: true,
                controls: { edit: true, discuss: true, share: true },
            },
        }),
        {
            objectType: 'page',
            isDatabase: false,
            isRecord: false,
            mode: 'edit',
            canEdit: true,
            canCreateRecord: false,
            canDiscuss: true,
            canShare: true,
        }
    );
    assert.deepEqual(
        buildHelpPageContext({ route: { view: 'new-post' }, header: { title: 'New post' } }),
        {
            objectType: 'post',
            isDatabase: false,
            isRecord: false,
            mode: 'create',
            canEdit: true,
            canCreateRecord: false,
            canDiscuss: false,
            canShare: false,
        }
    );

    assert.equal(buildHelpPageContext({ route: { view: 'home' }, header: { title: 'Home' } }), null);
    assert.equal(buildHelpPageContext({ route: { view: 'databases' }, header: { title: 'Databases' } }), null);
});

test('#39 readers can find page and database access instructions by searching help for shared material', () => {
    const [topic] = filterCommands(buildHelpTopics({ canCreate: false }), 'shared');
    assert.equal(topic?.id, 'sharing');
    assert.match(topic.steps.join(' '), /under Shared in the sidebar.*Ask the page owner.*site administrator/);
});

test('#17 shouldRouteSidebarToggle routes Ctrl/Cmd+\\ from canvas while ignoring inputs, composition, open menus, and editor shortcuts', () => {
    assert.equal(shouldRouteSidebarToggle({ key: '\\', ctrlKey: true }), true);
    assert.equal(shouldRouteSidebarToggle({ key: '\\', metaKey: true }), true);
    assert.equal(
        shouldRouteSidebarToggle({
            key: '\\',
            ctrlKey: true,
            target: { tagName: 'P', isContentEditable: true, getAttribute: () => null, closest: () => null },
        }),
        true,
    );
    assert.equal(shouldRouteSidebarToggle({ key: '\\' }), false, 'Ordinary text input & form controls must not be hijacked.');
    assert.equal(shouldRouteSidebarToggle({ key: '|', ctrlKey: true, shiftKey: true }), false);
    assert.equal(shouldRouteSidebarToggle({ key: '\\', ctrlKey: true, altKey: true }), false);
    assert.equal(shouldRouteSidebarToggle({ key: 'k', ctrlKey: true }), false);
    assert.equal(shouldRouteSidebarToggle({ key: 'z', ctrlKey: true }), false);
    assert.equal(shouldRouteSidebarToggle({ key: 's', ctrlKey: true }), false);
    assert.equal(shouldRouteSidebarToggle({ key: 'Escape' }), false);
    assert.equal(
        shouldRouteSidebarToggle({ key: '\\', ctrlKey: true, target: { tagName: 'INPUT' } }),
        false,
    );
    assert.equal(
        shouldRouteSidebarToggle({ key: '\\', ctrlKey: true, target: { tagName: 'TEXTAREA' } }),
        false,
    );
    assert.equal(
        shouldRouteSidebarToggle({
            key: '\\',
            ctrlKey: true,
            target: { tagName: 'DIV', getAttribute: () => 'combobox' },
        }),
        false,
    );
    assert.equal(shouldRouteSidebarToggle({ key: '\\', ctrlKey: true, isComposing: true }), false, 'IME composition and open menus/dialogs block routing.');
    assert.equal(shouldRouteSidebarToggle({ key: 'Process', ctrlKey: true, keyCode: 229 }), false);
    assert.equal(shouldRouteSidebarToggle({ key: '\\', ctrlKey: true, hasOpenOverlay: true }), false);
    assert.equal(shouldRouteSidebarToggle({ key: '\\', ctrlKey: true, defaultPrevented: true }), false);

    const shortcuts = buildHelpTopics({ canCreate: true, isMac: false }).find(({ id }) => id === 'shortcuts');
    assert.ok(shortcuts.shortcuts.some((s) => s.keys === 'Ctrl+\\' && /embedded editor/i.test(s.label)));
    assert.ok(shortcuts.shortcuts.some((s) => s.keys === 'Tab / Shift+Tab' && /leave the table/i.test(s.label)));
});

test('#18 PHP high-contrast redirect helper preserves active workspace routes and rejects unsafe targets', () => {
    const file = fileURLToPath(new URL('../includes/features/18.php', import.meta.url));
    const run = (payload) =>
        JSON.parse(
            execFileSync(
                'php',
                [
                    '-r',
                    `
                    define('ABSPATH', dirname($argv[1], 3) . '/');
                    require $argv[1];
                    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                    echo json_encode([
                        'hash' => wp_mem_feature_18_sanitize_return_hash($input['hash'] ?? ''),
                        'redirect' => wp_mem_feature_18_resolve_redirect($input['referer'] ?? '', $input['hash'] ?? '', $input['fallback'] ?? 'https://example.test/'),
                    ], JSON_THROW_ON_ERROR);
                    `,
                    file,
                ],
                { input: JSON.stringify(payload), encoding: 'utf8' }
            )
        );

    assert.deepEqual(run({ referer: 'https://example.test/', hash: '#/read/42' }), {
        hash: '#/read/42',
        redirect: 'https://example.test/#/read/42',
    });
    assert.deepEqual(run({ referer: 'https://example.test/page/#old', hash: '#/edit/42' }), {
        hash: '#/edit/42',
        redirect: 'https://example.test/page/#/edit/42',
    });
    assert.deepEqual(run({ referer: 'https://example.test/', hash: '#/database/17/board' }), {
        hash: '#/database/17/board',
        redirect: 'https://example.test/#/database/17/board',
    });
    assert.deepEqual(run({ referer: 'https://example.test/', hash: '#section-2' }), {
        hash: '#section-2',
        redirect: 'https://example.test/#section-2',
    });
    assert.deepEqual(run({ referer: 'https://example.test/', hash: '#/read/42\r\nLocation: https://evil.test' }), {
        hash: '',
        redirect: 'https://example.test/',
    });
    assert.deepEqual(run({ referer: 'https://example.test/', hash: '#<script>' }), {
        hash: '',
        redirect: 'https://example.test/',
    });
});

function runPhpContrastRedirectCases(cases, useHostCheck = false) {
    const file = fileURLToPath(new URL('../includes/features/18.php', import.meta.url));
    return JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1], 3) . '/');
                require $argv[1];
                // A host allowlist alone permits a different port or scheme.
                if ($argv[2] === 'host') {
                    function wp_validate_redirect($url, $fallback) {
                        return parse_url($url, PHP_URL_HOST) === 'example.test' ? $url : $fallback;
                    }
                }
                $cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                $results = [];
                foreach ($cases as $item) {
                    $results[] = [
                        'hash' => wp_mem_feature_18_sanitize_return_hash($item['hash'] ?? ''),
                        'redirect' => wp_mem_feature_18_resolve_redirect(
                            $item['referer'] ?? '',
                            $item['hash'] ?? '',
                            $item['fallback'] ?? 'https://example.test/'
                        ),
                    ];
                }
                echo json_encode($results, JSON_THROW_ON_ERROR);
                `,
                file,
                useHostCheck ? 'host' : 'standalone',
            ],
            { input: JSON.stringify(cases), encoding: 'utf8' }
        )
    );
}

const contrastReturnParityCases = [
    {
        label: 'saved calendar view with noncurrent month',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-01',
        expectedHash: '#/database/4/view_calendar?month=2027-01',
        expectedRedirect: 'https://example.test/#/database/4/view_calendar?month=2027-01',
        parsed: { view: 'database', id: 4, savedView: 'view_calendar', month: '2027-01' },
    },
    {
        label: 'custom saved calendar view on wp-admin workspace URL',
        referer: 'https://example.test/wp-admin/admin.php?page=wp-mem',
        hash: '#/database/12/q1_release-cal?month=2026-12',
        expectedHash: '#/database/12/q1_release-cal?month=2026-12',
        expectedRedirect: 'https://example.test/wp-admin/admin.php?page=wp-mem#/database/12/q1_release-cal?month=2026-12',
        parsed: { view: 'database', id: 12, savedView: 'q1_release-cal', month: '2026-12' },
    },
    {
        label: 'default database view with calendar month',
        referer: 'https://example.test/',
        hash: '#/database/4?month=2027-01',
        expectedHash: '#/database/4?month=2027-01',
        expectedRedirect: 'https://example.test/#/database/4?month=2027-01',
        parsed: { view: 'database', id: 4, month: '2027-01' },
    },
    {
        label: 'referer stale fragment is replaced by validated calendar hash',
        referer: 'https://example.test/wp-admin/admin.php?page=wp-mem#/home',
        hash: '#/database/4/view_calendar?month=2027-01',
        expectedHash: '#/database/4/view_calendar?month=2027-01',
        expectedRedirect: 'https://example.test/wp-admin/admin.php?page=wp-mem#/database/4/view_calendar?month=2027-01',
        parsed: { view: 'database', id: 4, savedView: 'view_calendar', month: '2027-01' },
    },
    {
        label: 'saved database view without month',
        referer: 'https://example.test/',
        hash: '#/database/17/view_board',
        expectedHash: '#/database/17/view_board',
        expectedRedirect: 'https://example.test/#/database/17/view_board',
        parsed: { view: 'database', id: 17, savedView: 'view_board' },
    },
    {
        label: 'reader document route',
        referer: 'https://example.test/',
        hash: '#/read/42',
        expectedHash: '#/read/42',
        expectedRedirect: 'https://example.test/#/read/42',
        parsed: { view: 'read', id: 42 },
    },
    {
        label: 'editor document route',
        referer: 'https://example.test/',
        hash: '#/edit/42',
        expectedHash: '#/edit/42',
        expectedRedirect: 'https://example.test/#/edit/42',
        parsed: { view: 'edit', id: 42 },
    },
    {
        label: 'document anchor on permalink',
        referer: 'https://example.test/sample-page/',
        hash: '#section-2',
        expectedHash: '#section-2',
        expectedRedirect: 'https://example.test/sample-page/#section-2',
    },
    {
        label: 'month 13 rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-13',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'month 00 rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-00',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'year 0000 rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=0000-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'single-digit month rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-1',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'full ISO date rejected as month',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-01-10',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'empty month value rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'extra query parameter rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-01&next=https://evil.invalid',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'duplicate month parameter rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-01&month=2027-02',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'uppercase MONTH parameter rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?MONTH=2027-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'nested hash after calendar month rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-01#extra',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'trailing newline on calendar month rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-01\n',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'CRLF injection after calendar month rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/view_calendar?month=2027-01\r\nLocation: https://evil.invalid',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'month parameter on reader route rejected',
        referer: 'https://example.test/',
        hash: '#/read/42?month=2027-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'month parameter on editor route rejected',
        referer: 'https://example.test/',
        hash: '#/edit/42?month=2027-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'month parameter on database route without id rejected',
        referer: 'https://example.test/',
        hash: '#/database?month=2027-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'month parameter on zero database id rejected',
        referer: 'https://example.test/',
        hash: '#/database/0/view_calendar?month=2027-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'invalid saved view segment rejected',
        referer: 'https://example.test/',
        hash: '#/database/4/bad.view?month=2027-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'overlong saved view segment rejected',
        referer: 'https://example.test/',
        hash: `#/database/4/${'v'.repeat(65)}?month=2027-01`,
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'month query on document anchor rejected',
        referer: 'https://example.test/sample-page/',
        hash: '#section-2?month=2027-01',
        expectedHash: '',
        expectedRedirect: 'https://example.test/sample-page/',
    },
    {
        label: 'cross-origin referer rejected with valid calendar hash',
        referer: 'https://evil.invalid/phish',
        hash: '#/database/4/view_calendar?month=2027-01',
        expectedHash: '#/database/4/view_calendar?month=2027-01',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'protocol-relative referer rejected',
        referer: '//evil.invalid/phish',
        hash: '#/database/4/view_calendar?month=2027-01',
        expectedHash: '#/database/4/view_calendar?month=2027-01',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'javascript referer rejected',
        referer: 'javascript:alert(1)',
        hash: '#/database/4/view_calendar?month=2027-01',
        expectedHash: '#/database/4/view_calendar?month=2027-01',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'different port referer rejected',
        referer: 'https://example.test:8443/wp-admin/admin.php?page=wp-mem',
        hash: '#/database/4/view_calendar?month=2027-01',
        expectedHash: '#/database/4/view_calendar?month=2027-01',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'userinfo referer rejected',
        referer: 'https://user@example.test/',
        hash: '#/database/4/view_calendar?month=2027-01',
        expectedHash: '#/database/4/view_calendar?month=2027-01',
        expectedRedirect: 'https://example.test/',
    },
    {
        label: 'external URL passed as hash rejected',
        referer: 'https://example.test/',
        hash: 'https://evil.invalid/phish',
        expectedHash: '',
        expectedRedirect: 'https://example.test/',
    },
];

test('#18 PHP and JS high-contrast return validators agree on calendar, saved-view, document and external routes (#413)', () => {
    const phpResults = runPhpContrastRedirectCases(contrastReturnParityCases);
    contrastReturnParityCases.forEach((item, index) => {
        const jsRedirect = resolveContrastReturnUrl({
            referer: item.referer,
            returnHash: item.hash,
            fallbackUrl: 'https://example.test/',
            origin: 'https://example.test',
        });
        assert.equal(phpResults[index].hash, item.expectedHash, `PHP hash mismatch for ${item.label}`);
        assert.equal(phpResults[index].redirect, item.expectedRedirect, `PHP redirect mismatch for ${item.label}`);
        assert.equal(jsRedirect, item.expectedRedirect, `JS redirect mismatch for ${item.label}`);
        assert.equal(phpResults[index].redirect, jsRedirect, `PHP/JS divergence for ${item.label}`);
        if (item.parsed) {
            assert.deepEqual(parseRoute(item.hash), item.parsed, `Router parse mismatch for ${item.label}`);
        }
    });
});

test('#413 PHP and JS high-contrast return validators keep selected calendar months and reject malformed months and external destinations', () => {
    const focused = contrastReturnParityCases.filter(
        (item) => item.hash.includes('month=') || item.referer !== 'https://example.test/'
    );
    const phpResults = runPhpContrastRedirectCases(focused, true);
    focused.forEach((item, index) => {
        const jsRedirect = resolveContrastReturnUrl({
            referer: item.referer,
            returnHash: item.hash,
            fallbackUrl: 'https://example.test/',
            origin: 'https://example.test',
        });
        assert.equal(phpResults[index].hash, item.expectedHash, `PHP hash mismatch for ${item.label}`);
        assert.equal(phpResults[index].redirect, item.expectedRedirect, `PHP redirect mismatch for ${item.label}`);
        assert.equal(jsRedirect, item.expectedRedirect, `JS redirect mismatch for ${item.label}`);
    });
});

test('#33 capture help explains the draft destination and access only to people who can capture', () => {
    const steps = (canCreate) => buildHelpTopics({ canCreate }).find(({ id }) => id === 'capture').steps.join(' ');
    assert.match(steps(true), /Quick capture below Home/);
    assert.doesNotMatch(steps(false), /Quick capture below Home/);
    assert.match(steps(true), /draft page under Personal.*can edit the draft.*Share/);
    assert.match(steps(true), /database you can edit.*New database/);
    assert.doesNotMatch(steps(false), /draft page under Personal/);
    assert.doesNotMatch(steps(false), /New database/);
});

test('#33 tasks need a current, editable database while notes can be saved without one', () => {
    const task = { kind: 'task', title: 'Review replay policy', text: '', databaseId: '42' };
    const destinations = { canCreate: true, databases: [{ id: 42 }] };
    assert.equal(canSaveCapture(task, destinations), true);
    assert.equal(canSaveCapture({ ...task, title: ' ' }, destinations), false);
    assert.equal(canSaveCapture({ ...task, databaseId: 0 }, destinations), false);
    assert.equal(canSaveCapture(task, undefined), false);
    assert.equal(canSaveCapture(task, { canCreate: true, databases: [] }), false);
    assert.equal(canSaveCapture(task, { canCreate: true, databases: [{ id: 18 }] }), false);
    assert.equal(canSaveCapture({ ...task, kind: 'note' }, { canCreate: true, databases: [] }), true);
    assert.equal(canSaveCapture({ ...task, kind: 'note' }, { canCreate: false, databases: [] }), false);
});

test('#33 capture matches distinguish sharing from sidebar sections and editing rights (#684)', () => {
    const draft = { type: 'page', section: 'shared', status: 'draft', canEdit: true };
    assert.equal(captureMatchMeta({ ...draft, hasShares: false }), 'draft · Not shared');
    assert.equal(captureMatchMeta({ ...draft, context: 'Handbook', hasShares: true, canEdit: false }), 'Handbook · draft · Shared · Read-only');
    assert.equal(captureMatchMeta(draft), 'draft');
    assert.equal(captureMatchMeta({ ...draft, status: 'publish', hasShares: true }), 'publish');
});

test('#33 Quick capture distinguishes publication from the audience selected for a draft (#760)', () => {
    const internal = { type: 'page', status: 'private', visibility: 'internal', hasShares: false, canEdit: true };
    assert.equal(captureMatchMeta(internal), 'Published · Internal');
    assert.equal(captureMatchMeta({ ...internal, type: 'post', statusLabel: 'Published', canEdit: false }), 'Published · Internal · Read-only');
    assert.equal(captureMatchMeta({ ...internal, statusLabel: 'Pubblicato' }), 'Pubblicato · Internal');
    assert.equal(captureMatchMeta({ ...internal, visibility: 'private', statusLabel: 'Private' }), 'Private · Not shared');
    assert.equal(captureMatchMeta({ ...internal, status: 'future', statusLabel: 'Scheduled' }), 'Scheduled · Not shared');
    const draft = { ...internal, status: 'draft', statusLabel: 'Draft' };
    assert.equal(captureMatchMeta(draft), 'Draft · Not shared');
    assert.equal(captureMatchMeta({ ...draft, isEmptyDraft: true }), 'Empty draft · Not shared');
});

test('#33 Quick capture only labels an explicitly unprotected public match as Public (#760)', () => {
    const page = { type: 'page', status: 'publish', statusLabel: 'Published', visibility: 'public', canEdit: true };
    assert.equal(captureMatchMeta({ ...page, passwordProtected: false }), 'Published · Public');
    assert.equal(captureMatchMeta({ ...page, passwordProtected: true }), 'Published');
    assert.equal(captureMatchMeta(page), 'Published');
});

test('#33 capture shows the empty draft marker independently of snippets and sharing (#685)', () => {
    const post = { type: 'post', status: 'draft', canEdit: true, hasShares: true, snippet: '' };
    assert.equal(captureMatchMeta({ ...post, isEmptyDraft: true }), 'Empty draft · Shared');
    assert.equal(captureMatchMeta({ ...post, isEmptyDraft: false }), 'draft · Shared');
    assert.equal(captureMatchMeta({ ...post, type: 'record', context: 'Tasks', isEmptyDraft: true }), 'Tasks · Record');
});

test('#33 capture draft helpers distinguish intentional updates from new captures (#381)', () => {
    const destinations = { canCreate: true, databases: [] };
    const base = { kind: 'note', title: 'Instructor brief', text: 'Add arrival checklist.', databaseId: 0 };
    assert.deepEqual(captureMatchQuery(base), {
        title: 'Instructor brief',
        text: 'Add arrival checklist.',
        kind: 'note',
        databaseId: 0,
    });
    assert.equal(captureMatchQuery({ kind: 'note', title: ' ', text: 'a', databaseId: 0 }), null);
    assert.equal(captureSubmitLabel(base), 'Save');
    assert.equal(captureSubmitLabel({ ...base, targetId: 19 }), 'Update existing');
    assert.equal(canSaveCapture({ ...base, kind: 'task', targetId: 19, targetCanEdit: true }, destinations), true);
    assert.equal(canSaveCapture({ ...base, kind: 'note', targetId: 19, targetCanEdit: false }, destinations), false);
    assert.equal(canSaveCapture({ ...base, title: ' ', text: ' ', targetId: 19, targetCanEdit: true }, destinations), false);
    assert.equal(canSaveCapture({ ...base, targetId: 19, targetCanEdit: true }, { canCreate: false, databases: [] }), false);
});

test('#33 capture matching scores shorter titles and builds non-overwriting append blocks (#381, #694)', () => {
    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const runPhp = (code, payload) =>
        JSON.parse(
            execFileSync(
                'php',
                [
                    '-r',
                    `
                    define('ABSPATH', dirname($argv[1]) . '/');
                    function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
                    require $argv[1];
                    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                    ${code}
                    `,
                    file,
                ],
                { input: JSON.stringify(payload), encoding: 'utf8' }
            )
        );

    const scores = runPhp(
        `
        if (!function_exists('wp_mem_commands_score_capture_match')) {
            fwrite(STDERR, 'Missing wp_mem_commands_score_capture_match');
            exit(2);
        }
        $out = array();
        foreach ($input['cases'] as $name => $case) {
            $out[$name] = wp_mem_commands_score_capture_match($case['draft'], $case['candidate']);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        {
            cases: {
                starter: {
                    draft: { title: 'Workshop briefing about accessibility', text: 'Write a new page for this event.' },
                    candidate: { title: 'About', body: 'This is a new example page. Write about your site.' },
                },
                generic: { draft: { title: 'New page' }, candidate: { title: 'About', body: 'Write a new page here.' } },
                phrase: { draft: { title: 'Prepare the workshop tomorrow' }, candidate: { title: 'The workshop' } },
                unspaced: { draft: { title: '研讨会' }, candidate: { title: '春季研讨会计划' } },
                prolongedKana: { draft: { title: 'ワークショップ' }, candidate: { title: '春のワークショップ計画' } },
                thai: { draft: { title: 'ประชุม' }, candidate: { title: 'กำหนดประชุมประจำเดือน' } },
                mixed: { draft: { title: '第3回AI研修' }, candidate: { title: '春の第3回AI研修のお知らせ' } },
                mixedEdges: { draft: { title: 'AI研修3' }, candidate: { title: '春のAI研修3案内' } },
                closeHan: { draft: { title: '年度計画 来年' }, candidate: { title: '来年 年度計画書' } },
                completeLatin: { draft: { title: 'Agenda' }, candidate: { title: 'Agenda案内' } },
                reverseLatin: { draft: { title: 'Agenda案内' }, candidate: { title: 'Agenda' } },
                longSuffix: { draft: { title: 'Agenda' }, candidate: { title: 'Agenda参加者向けの案内' } },
                shortLatin: { draft: { title: 'FAQ' }, candidate: { title: 'FAQ案内' } },
                shortNumber: { draft: { title: '202' }, candidate: { title: '202会議室の予約' } },
                reverseNumber: { draft: { title: '第202会議室の予約' }, candidate: { title: '202' } },
                embeddedWord: { draft: { title: 'FAQ' }, candidate: { title: '参加者FAQ案内' } },
                embeddedFragment: { draft: { title: 'FAQ' }, candidate: { title: '参加者MyFAQ案内' } },
                cyrillic: { draft: { title: 'план' }, candidate: { title: '春のплан案内' } },
                cyrillicFragment: { draft: { title: 'план' }, candidate: { title: 'генплан案内' } },
                greekFragment: { draft: { title: '新しいθέματα' }, candidate: { title: 'θέμα' } },
                hangulFragment: { draft: { title: '사업계획書' }, candidate: { title: '계획書' } },
                fullHangul: { draft: { title: '계획書' }, candidate: { title: '新しい계획書' } },
                markedFragment: { draft: { title: 'שִׁיר' }, candidate: { title: 'שִׁירים案内' } },
                thaiDigits: { draft: { title: '๒๐๒' }, candidate: { title: '๒๐๒๖会議' } },
                shortFragment: { draft: { title: '202' }, candidate: { title: '2026会議室の予約' } },
                mixedTokens: { draft: { title: 'FAQ Agenda' }, candidate: { title: 'Agenda参加者向けの案内 FAQ案内' } },
                partialLatin: { draft: { title: 'Agenda' }, candidate: { title: 'Agendas案内' } },
                partialNumber: { draft: { title: '2026' }, candidate: { title: '20261年度' } },
                latinSuffix: { draft: { title: 'shop研修' }, candidate: { title: 'workshop研修' } },
                numberPrefix: { draft: { title: '年度計画2' }, candidate: { title: '年度計画24' } },
                latinPrefix: { draft: { title: '講習work' }, candidate: { title: '冬の講習workshops' } },
                reverse: { draft: { title: '春のワークショップ計画' }, candidate: { title: 'ワークショップ' } },
                incidental: {
                    draft: { title: 'Workshop briefing' },
                    candidate: { title: 'Workshop schedule' },
                },
                substring: {
                    draft: { title: 'Spring workshop' },
                    candidate: { title: 'Shop' },
                },
                topic: {
                    draft: { title: 'Workshop' },
                    candidate: { title: 'Workshop schedule' },
                },
                shorterTitle: {
                    draft: {
                        kind: 'note',
                        title: 'Instructor brief',
                        text: 'Add slide deck link for Sam.',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Follow up on instructor brief for Sam',
                        body: 'Confirm room setup and schedule.',
                        fieldsText: '',
                        context: 'Personal',
                        databaseId: 0,
                        captured: true,
                    },
                },
                reorderedTokens: {
                    draft: {
                        kind: 'note',
                        title: 'Sam brief workshop',
                        text: 'Share checklist.',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Workshop instructor brief for Sam',
                        body: 'Room prep.',
                        fieldsText: '',
                        context: 'Personal',
                        databaseId: 0,
                        captured: false,
                    },
                },
                stopWordsOnly: {
                    draft: {
                        kind: 'note',
                        title: 'For the with',
                        text: 'and to of',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Follow up for the team with notes',
                        body: 'Notes and details to share.',
                        fieldsText: '',
                        context: 'Personal',
                        databaseId: 0,
                        captured: false,
                    },
                },
                unrelated: {
                    draft: {
                        kind: 'note',
                        title: 'Instructor brief',
                        text: 'Add slide deck link.',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Quarterly invoice audit',
                        body: 'Review catering receipts.',
                        fieldsText: '',
                        context: 'Shared',
                        databaseId: 0,
                        captured: false,
                    },
                },
            },
        }
    );

    assert.ok(scores.shorterTitle > 50, 'Shorter title + extra details must score strongly');
    assert.equal(scores.starter, 0);
    assert.equal(scores.generic, 0);
    assert.ok(scores.phrase > 0);
    assert.ok(scores.unspaced > 0);
    assert.ok(scores.reverse > 0);
    assert.ok(scores.prolongedKana > 0);
    assert.ok(scores.thai > 0);
    assert.ok(scores.mixed > 0);
    assert.ok(scores.mixedEdges > 0);
    assert.ok(scores.closeHan > 0);
    assert.ok(scores.completeLatin > 0);
    assert.ok(scores.reverseLatin > 0);
    assert.ok(scores.longSuffix > 0);
    assert.ok(scores.shortLatin > 0);
    assert.ok(scores.shortNumber > 0);
    assert.ok(scores.reverseNumber > 0);
    assert.ok(scores.embeddedWord > 0);
    assert.equal(scores.embeddedFragment, 0);
    assert.ok(scores.cyrillic > 0);
    assert.equal(scores.cyrillicFragment, 0);
    assert.equal(scores.greekFragment, 0);
    assert.equal(scores.hangulFragment, 0);
    assert.ok(scores.fullHangul > 0);
    assert.equal(scores.markedFragment, 0);
    assert.equal(scores.thaiDigits, 0);
    assert.equal(scores.shortFragment, 0);
    assert.ok(scores.mixedTokens > 0);
    assert.equal(scores.partialLatin, 0);
    assert.equal(scores.partialNumber, 0);
    assert.equal(scores.latinSuffix, 0);
    assert.equal(scores.numberPrefix, 0);
    assert.equal(scores.latinPrefix, 0);
    assert.equal(scores.incidental, 0);
    assert.equal(scores.substring, 0);
    assert.ok(scores.topic > 0);
    assert.ok(scores.reorderedTokens > 30, 'Reordered overlapping tokens must score strongly');
    assert.equal(scores.stopWordsOnly, 0, 'Stopwords alone must not trigger matches');
    assert.equal(scores.unrelated, 0, 'Unrelated pages must score 0');

    const appended = runPhp(
        `
        if (!function_exists('wp_mem_commands_build_append_blocks')) {
            fwrite(STDERR, 'Missing wp_mem_commands_build_append_blocks');
            exit(2);
        }
        $out = array(
            'shorterTitle' => wp_mem_commands_build_append_blocks(
                'Follow up on instructor brief for Sam',
                'Instructor brief',
                'Add slide deck link.'
            ),
            'distinctTitle' => wp_mem_commands_build_append_blocks(
                'Follow up on instructor brief for Sam',
                'Arrival checklist',
                'Confirm badge pickup.'
            ),
            'emptyUpdate' => wp_mem_commands_build_append_blocks(
                'Follow up on instructor brief for Sam',
                'Instructor brief',
                ''
            ),
        );
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        {}
    );

    assert.match(appended.shorterTitle, /Add slide deck link\./);
    assert.doesNotMatch(appended.shorterTitle, /Instructor brief/);
    assert.match(appended.distinctTitle, /<strong>Arrival checklist<\/strong>/);
    assert.match(appended.distinctTitle, /Confirm badge pickup\./);
    assert.equal(appended.emptyUpdate, '');
});

test('#33 capture destination helpers support direct setup, access requests, and inbox routing (#386)', () => {
    assert.equal(canCreateCaptureDatabase({ canCreate: true, canCreateDatabase: true }), true);
    assert.equal(canCreateCaptureDatabase({ canCreate: true, canCreateDatabase: false }), false);
    assert.equal(canCreateCaptureDatabase({ canCreate: false, canCreateDatabase: false }), false);
    assert.equal(canRequestCaptureAccess({ canCreate: true, canRequestAccess: true }), true);
    assert.equal(canRequestCaptureAccess({ canCreate: false, canRequestAccess: false }), false);

    assert.deepEqual(
        inboxNavigation({ pageId: 14, route: { view: 'database', id: 14 } }),
        { view: 'database', id: 14 }
    );
    assert.deepEqual(
        inboxNavigation({ pageId: 0, route: { view: 'databases' } }),
        { view: 'databases' }
    );
    assert.deepEqual(
        inboxNavigation({ pageId: 10, scope: 'comment', threadId: '42' }),
        { view: 'read', id: 10, options: { scope: 'comment', threadId: '42' } }
    );
});

test('#33 pending quick capture task draft helpers resume, preserve fields, and gate save state (#420)', () => {
    const empty = {
        kind: 'note',
        title: '',
        text: '',
        ownerId: 0,
        dueDate: '',
        databaseId: 0,
        targetId: 0,
        targetTitle: '',
        targetCanEdit: false,
        baseVersion: '',
    };
    assert.equal(hasTaskDraftContent(empty), false);
    assert.equal(buildCaptureDraftPayload(empty, 42), null);

    const filled = {
        ...empty,
        kind: 'task',
        title: ' Review equipment ',
        text: ' Check adapters ',
        ownerId: '5',
        dueDate: '2027-02-15',
    };
    assert.equal(hasTaskDraftContent(filled), true);
    assert.deepEqual(buildCaptureDraftPayload(filled, 42), {
        title: 'Review equipment',
        text: 'Check adapters',
        ownerId: 5,
        dueDate: '2027-02-15',
        databaseId: 42,
    });

    const resumed = applyPendingTaskDraft(empty, {
        title: 'Review equipment',
        text: 'Check adapters',
        ownerId: 5,
        dueDate: '2027-02-15',
        databaseId: 42,
        updatedAt: '2027-02-01T10:00:00+00:00',
    });
    assert.equal(resumed.kind, 'task');
    assert.equal(resumed.title, 'Review equipment');
    assert.equal(resumed.text, 'Check adapters');
    assert.equal(resumed.ownerId, 5);
    assert.equal(resumed.dueDate, '2027-02-15');
    assert.equal(resumed.databaseId, 42);

    assert.equal(canSaveCapture(resumed, { canCreate: true, databases: [] }), false, 'Waiting or revoked: save stays disabled until the database is editable.');
    assert.equal(canSaveCapture(resumed, { canCreate: true, databases: [{ id: 42, title: 'Workshop Prep' }] }), true, 'Granted: save becomes enabled without losing resumed fields.');
    assert.equal(canSaveCapture(resumed, { canCreate: true, databases: [] }), false);
});

test('#420 private task draft persists per site and account, reloads, discards, and isolates users and sites', () => {
    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const result = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                class WP_Error {
                    public $code;
                    public $message;
                    public $data;
                    public function __construct($code, $message = '', $data = array()) {
                        $this->code = $code;
                        $this->message = $message;
                        $this->data = $data;
                    }
                }
                function is_wp_error($v) { return $v instanceof WP_Error; }
                function __($s) { return $s; }
                function absint($v) { return abs((int) $v); }
                function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
                function sanitize_textarea_field($s) { return trim(strip_tags((string) $s)); }
                $GLOBALS['__blog_id'] = 1;
                $GLOBALS['__user_opts'] = array();
                $GLOBALS['__user_opt_globals'] = array();
                function get_current_blog_id() { return $GLOBALS['__blog_id']; }
                function get_user_option($key, $uid = 0) {
                    $k = $GLOBALS['__blog_id'] . ':' . (int) $uid . ':' . $key;
                    return array_key_exists($k, $GLOBALS['__user_opts']) ? $GLOBALS['__user_opts'][$k] : false;
                }
                function wp_slash($value) {
                    return array_map(static fn($v) => is_string($v) ? addslashes($v) : $v, $value);
                }
                function update_user_option($uid, $key, $val, $global = false) {
                    $k = $GLOBALS['__blog_id'] . ':' . (int) $uid . ':' . $key;
                    $GLOBALS['__user_opts'][$k] = array_map(static fn($v) => is_string($v) ? stripslashes($v) : $v, $val);
                    $GLOBALS['__user_opt_globals'][$k] = (bool) $global;
                    return true;
                }
                function delete_user_option($uid, $key, $global = false) {
                    $k = $GLOBALS['__blog_id'] . ':' . (int) $uid . ':' . $key;
                    unset($GLOBALS['__user_opts'][$k]);
                    return true;
                }
                require $argv[1];

                $validators = array(
                    'isValidOwner' => static fn($id) => in_array((int) $id, array(1, 5), true),
                    'canReadDb'    => static fn($id) => in_array((int) $id, array(42, 77), true),
                    'now'          => '2027-02-01T10:00:00+00:00',
                );

                // Save on site 1 for author 5.
                $saved = wp_mem_commands_save_capture_draft(5, array(
                    'title'      => 'Review equipment',
                    'text'       => 'Check AV\\adapters',
                    'ownerId'    => 5,
                    'dueDate'    => '2027-02-15',
                    'databaseId' => 42,
                ), $validators);

                // Reload on site 1 for author 5.
                $reloaded = wp_mem_commands_get_capture_draft(5, $validators);
                // Other user / manager (user 1) on site 1 cannot read author 5 draft.
                $otherUser = wp_mem_commands_get_capture_draft(1, $validators);

                // Site 2 isolation for the same user 5.
                $GLOBALS['__blog_id'] = 2;
                $otherSiteBefore = wp_mem_commands_get_capture_draft(5, $validators);
                $savedSite2 = wp_mem_commands_save_capture_draft(5, array(
                    'title'      => 'Site 2 task',
                    'text'       => 'Separate site note',
                    'ownerId'    => 1,
                    'dueDate'    => '2027-03-01',
                    'databaseId' => 77,
                ), $validators);
                $site2Reload = wp_mem_commands_get_capture_draft(5, $validators);

                // Switch back to site 1: site 1 draft is untouched.
                $GLOBALS['__blog_id'] = 1;
                $site1StillIntact = wp_mem_commands_get_capture_draft(5, $validators);

                // Degraded read hides revoked databaseId and removed ownerId.
                $revokedRead = wp_mem_commands_get_capture_draft(5, array(
                    'isValidOwner' => static fn($id) => false,
                    'canReadDb'    => static fn($id) => false,
                ));

                // Validation errors on invalid save inputs.
                $errEmpty = wp_mem_commands_save_capture_draft(5, array('title' => ' ', 'text' => ''), $validators);
                $errOwner = wp_mem_commands_save_capture_draft(5, array('title' => 'Task', 'ownerId' => 999), $validators);
                $errDate  = wp_mem_commands_save_capture_draft(5, array('title' => 'Task', 'dueDate' => '2027-02-30'), $validators);
                $errDb    = wp_mem_commands_save_capture_draft(5, array('title' => 'Task', 'databaseId' => 999), $validators);

                // Discard on site 1 clears site 1 only and leaves site 2 intact.
                $discarded1 = wp_mem_commands_delete_capture_draft(5);
                $afterDiscard1 = wp_mem_commands_get_capture_draft(5, $validators);
                $discardedAgain = wp_mem_commands_delete_capture_draft(5);
                $GLOBALS['__blog_id'] = 2;
                $site2AfterSite1Discard = wp_mem_commands_get_capture_draft(5, $validators);

                // Defense-in-depth: mismatched stored userId/blogId never leaks.
                $GLOBALS['__user_opts']['2:5:' . WP_MEM_CAPTURE_TASK_DRAFT_OPTION]['blogId'] = 99;
                $tamperedBlog = wp_mem_commands_get_capture_draft(5, $validators);
                $GLOBALS['__user_opts']['2:5:' . WP_MEM_CAPTURE_TASK_DRAFT_OPTION]['blogId'] = 2;
                $GLOBALS['__user_opts']['2:5:' . WP_MEM_CAPTURE_TASK_DRAFT_OPTION]['userId'] = 88;
                $tamperedUser = wp_mem_commands_get_capture_draft(5, $validators);

                echo json_encode(array(
                    'saved' => $saved,
                    'reloaded' => $reloaded,
                    'otherUser' => $otherUser,
                    'otherSiteBefore' => $otherSiteBefore,
                    'savedSite2' => $savedSite2,
                    'site2Reload' => $site2Reload,
                    'site1StillIntact' => $site1StillIntact,
                    'revokedRead' => $revokedRead,
                    'isGlobalSite1' => $GLOBALS['__user_opt_globals']['1:5:' . WP_MEM_CAPTURE_TASK_DRAFT_OPTION],
                    'isGlobalSite2' => $GLOBALS['__user_opt_globals']['2:5:' . WP_MEM_CAPTURE_TASK_DRAFT_OPTION],
                    'errEmpty' => is_wp_error($errEmpty) ? $errEmpty->code : null,
                    'errOwner' => is_wp_error($errOwner) ? $errOwner->code : null,
                    'errDate'  => is_wp_error($errDate) ? $errDate->code : null,
                    'errDb'    => is_wp_error($errDb) ? $errDb->code : null,
                    'discarded1' => $discarded1,
                    'afterDiscard1' => $afterDiscard1,
                    'discardedAgain' => $discardedAgain,
                    'site2AfterSite1Discard' => $site2AfterSite1Discard,
                    'tamperedBlog' => $tamperedBlog,
                    'tamperedUser' => $tamperedUser,
                ), JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );

    assert.equal(result.isGlobalSite1, false, 'Draft user option must be site-scoped (is_global = false)');
    assert.equal(result.isGlobalSite2, false, 'Site 2 draft user option must be site-scoped');
    assert.deepEqual(result.reloaded, {
        title: 'Review equipment',
        text: 'Check AV\\adapters',
        ownerId: 5,
        dueDate: '2027-02-15',
        databaseId: 42,
        updatedAt: '2027-02-01T10:00:00+00:00',
    });
    assert.equal(result.otherUser, null, 'Another user / manager cannot read author draft');
    assert.equal(result.otherSiteBefore, null, 'Another site cannot read site 1 draft');
    assert.equal(result.site2Reload.title, 'Site 2 task');
    assert.equal(result.site1StillIntact.title, 'Review equipment');
    assert.equal(result.revokedRead.databaseId, 0, 'Unreadable database ID is scrubbed on read');
    assert.equal(result.revokedRead.ownerId, 0, 'Removed owner ID is scrubbed on read');
    assert.equal(result.errEmpty, 'wp_mem_capture_draft_empty');
    assert.equal(result.errOwner, 'wp_mem_invalid_owner');
    assert.equal(result.errDate, 'wp_mem_invalid_due_date');
    assert.equal(result.errDb, 'wp_mem_destination_forbidden');
    assert.equal(result.discarded1, true);
    assert.equal(result.afterDiscard1, null);
    assert.equal(result.discardedAgain, false);
    assert.equal(result.site2AfterSite1Discard.title, 'Site 2 task');
    assert.equal(result.tamperedBlog, null);
    assert.equal(result.tamperedUser, null);
});

test('#420 access request lifecycle deduplicates only live requests, finishes on grant, and allows a fresh request after revocation', () => {
    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const result = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                class WP_Post {
                    public $ID;
                    public $post_type;
                    public $post_status;
                    public $post_password = '';
                    public function __construct($data) {
                        foreach ($data as $k => $v) { $this->$k = $v; }
                    }
                }
                function absint($v) { return abs((int) $v); }
                function post_type_exists($t) { return 'wp_mem_db' === $t; }
                $GLOBALS['__posts'] = array(
                    42 => new WP_Post(array('ID' => 42, 'post_type' => 'wp_mem_db', 'post_status' => 'publish')),
                    99 => new WP_Post(array('ID' => 99, 'post_type' => 'wp_mem_db', 'post_status' => 'publish')),
                );
                $GLOBALS['__opts'] = array();
                $GLOBALS['__can_edit'] = array();
                function get_post($id) { return $GLOBALS['__posts'][(int) $id] ?? null; }
                function get_post_type($id) { return isset($GLOBALS['__posts'][(int) $id]) ? $GLOBALS['__posts'][(int) $id]->post_type : false; }
                function get_option($name, $default = false) {
                    return array_key_exists($name, $GLOBALS['__opts']) ? $GLOBALS['__opts'][$name] : $default;
                }
                function update_option($name, $value, $autoload = null) {
                    $GLOBALS['__opts'][$name] = $value;
                    return true;
                }
                function user_can($uid, $cap, ...$args) {
                    if ('edit_pages' === $cap || 'read' === $cap) { return true; }
                    if ('edit_post' === $cap) {
                        $pid = (int) ($args[0] ?? 0);
                        return !empty($GLOBALS['__can_edit'][(int) $uid][$pid]);
                    }
                    return false;
                }
                require $argv[1];

                // Initial pending requests: user 5 -> db 42, user 6 -> db 42, user 5 -> db 99.
                $GLOBALS['__opts']['wp_mem_capture_access_requests'] = array(
                    array('id' => 'car_u5_42_1', 'requesterId' => 5, 'databaseId' => 42, 'status' => 'pending', 'createdAt' => '2027-02-01T10:00:00Z'),
                    array('id' => 'car_u6_42_1', 'requesterId' => 6, 'databaseId' => 42, 'status' => 'pending', 'createdAt' => '2027-02-01T10:01:00Z'),
                    array('id' => 'car_u5_99_1', 'requesterId' => 5, 'databaseId' => 99, 'status' => 'pending', 'createdAt' => '2027-02-01T10:02:00Z'),
                );

                // Duplicate while still live pending.
                $liveBeforeGrant = wp_mem_commands_find_live_pending_access_request(
                    $GLOBALS['__opts']['wp_mem_capture_access_requests'], 5, 42
                );

                // View-only grant (still cannot edit) does NOT finish the request.
                wp_mem_commands_on_sharing_grants_updated(42, array(array('user_id' => 5, 'level' => 'view')));
                $liveAfterViewGrant = wp_mem_commands_find_live_pending_access_request(
                    $GLOBALS['__opts']['wp_mem_capture_access_requests'], 5, 42
                );

                // Edit grant for user 5 on db 42 finishes user 5 request on db 42 immediately.
                $GLOBALS['__can_edit'][5][42] = true;
                wp_mem_commands_on_sharing_grants_updated(42, array(array('user_id' => 5, 'level' => 'edit')));
                $afterGrant = $GLOBALS['__opts']['wp_mem_capture_access_requests'];

                // Revoke edit grant for user 5 on db 42.
                $GLOBALS['__can_edit'][5][42] = false;
                wp_mem_commands_on_sharing_grants_updated(42, array(array('user_id' => 5, 'level' => 'edit', 'revoked_at' => 1700000000)));
                $liveAfterRevoke = wp_mem_commands_find_live_pending_access_request(
                    $GLOBALS['__opts']['wp_mem_capture_access_requests'], 5, 42
                );
                // Other user (6 on db 42) and other DB (5 on db 99) stay live pending.
                $otherUserStillLive = wp_mem_commands_find_live_pending_access_request(
                    $GLOBALS['__opts']['wp_mem_capture_access_requests'], 6, 42
                );
                $otherDbStillLive = wp_mem_commands_find_live_pending_access_request(
                    $GLOBALS['__opts']['wp_mem_capture_access_requests'], 5, 99
                );

                // Second request after revocation is live and deduplicates its own retry.
                array_unshift($GLOBALS['__opts']['wp_mem_capture_access_requests'], array(
                    'id' => 'car_u5_42_2', 'requesterId' => 5, 'databaseId' => 42, 'status' => 'pending', 'createdAt' => '2027-02-01T10:10:00Z'
                ));
                $liveSecond = wp_mem_commands_find_live_pending_access_request(
                    $GLOBALS['__opts']['wp_mem_capture_access_requests'], 5, 42
                );

                // Removing DB 99 closes pending request for DB 99.
                wp_mem_commands_on_database_removed(99);
                $liveAfterDbRemoved = wp_mem_commands_find_live_pending_access_request(
                    $GLOBALS['__opts']['wp_mem_capture_access_requests'], 5, 99
                );

                // Trimming history >100 keeps live pending entries.
                $many = array();
                for ($i = 0; $i < 105; $i++) {
                    $many[] = array('id' => 'old_' . $i, 'requesterId' => 9, 'databaseId' => 42, 'status' => 'fulfilled');
                }
                $many[] = array('id' => 'live_tail', 'requesterId' => 5, 'databaseId' => 42, 'status' => 'pending');
                $trimmed = wp_mem_commands_trim_access_requests($many, 100);
                $trimmedHasLive = null !== wp_mem_commands_find_live_pending_access_request($trimmed, 5, 42);

                echo json_encode(array(
                    'liveBeforeGrant' => $liveBeforeGrant['id'] ?? null,
                    'liveAfterViewGrant' => $liveAfterViewGrant['id'] ?? null,
                    'statusAfterGrant' => $afterGrant[0]['status'] ?? null,
                    'hasResolvedAt' => !empty($afterGrant[0]['resolvedAt']),
                    'liveAfterRevoke' => $liveAfterRevoke,
                    'otherUserStillLive' => $otherUserStillLive['id'] ?? null,
                    'otherDbStillLive' => $otherDbStillLive['id'] ?? null,
                    'liveSecond' => $liveSecond['id'] ?? null,
                    'liveAfterDbRemoved' => $liveAfterDbRemoved,
                    'trimmedCount' => count($trimmed),
                    'trimmedHasLive' => $trimmedHasLive,
                ), JSON_THROW_ON_ERROR);
                `,
                file,
            ],
            { encoding: 'utf8' }
        )
    );

    assert.equal(result.liveBeforeGrant, 'car_u5_42_1');
    assert.equal(result.liveAfterViewGrant, 'car_u5_42_1', 'View-only grant must not prematurely finish edit request');
    assert.equal(result.statusAfterGrant, 'fulfilled');
    assert.equal(result.hasResolvedAt, true);
    assert.equal(result.liveAfterRevoke, null, 'Revoking granted access must not resurrect the completed request');
    assert.equal(result.otherUserStillLive, 'car_u6_42_1', 'Other users pending requests stay live');
    assert.equal(result.otherDbStillLive, 'car_u5_99_1', 'Requests for other databases stay live');
    assert.equal(result.liveSecond, 'car_u5_42_2', 'Second request becomes the sole live pending request');
    assert.equal(result.liveAfterDbRemoved, null, 'Trashing/deleting a database closes its pending requests');
    assert.equal(result.trimmedCount, 100);
    assert.equal(result.trimmedHasLive, true, 'History trimming must retain live pending requests');
});

check(
    83,
    'shortcut',
    "Command K opens search from the workspace.",
    {
        "key": "k",
        "metaKey": true
    },
    "search",
);

check(
    83,
    'shortcut',
    "Ctrl K opens search on a non-Mac keyboard.",
    {
        "key": "K",
        "ctrlKey": true
    },
    "search",
);

check(
    83,
    'shortcut',
    "Typing in the document leaves Ctrl K available to the link editor.",
    {
        "key": "k",
        "ctrlKey": true,
        "editable": true
    },
    null,
);

check(
    83,
    'shortcut',
    "Keyboard composition cannot trigger a workspace action.",
    {
        "key": "k",
        "metaKey": true,
        "isComposing": true
    },
    null,
);

check(
    83,
    'inboxCount',
    "The unread badge counts only unread updates on pages this user may read.",
    {
        "items": [
            {
                "pageId": 1,
                "read": false
            },
            {
                "pageId": 1,
                "read": true
            },
            {
                "pageId": 2,
                "read": false
            }
        ],
        "visible": [
            1
        ]
    },
    1,
);
