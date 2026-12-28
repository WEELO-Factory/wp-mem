import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const treePhp = fileURLToPath(new URL('../includes/tree.php', import.meta.url));
const commandsPhp = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
const guestsPhp = fileURLToPath(new URL('../includes/guests.php', import.meta.url));

function runPhp(code, args = []) {
	const out = execFileSync('php', ['-r', code, ...args], { encoding: 'utf8' });
	return JSON.parse(out);
}

test('#561 wp_mem_workspace_posts_visibility_where narrows SQL by role, guest scope, and post types', () => {
	const result = runPhp(
		`
		define('ABSPATH', dirname($argv[1]) . '/');
		class WP_Post { public $ID; public $post_type = 'page'; public $post_status = 'publish'; public $post_author = 1; }
		$GLOBALS['test_caps'] = [
			1 => ['read' => true, 'read_private_pages' => true, 'edit_others_pages' => true, 'read_private_posts' => true, 'edit_others_posts' => true],
			2 => ['read' => true, 'edit_posts' => true],
			3 => ['read' => true],
			4 => ['read' => true],
			5 => ['read' => true, 'read_private_posts' => true, 'edit_others_posts' => true],
		];
		$GLOBALS['test_guests'] = [4 => true];
		$GLOBALS['test_shared'] = [
			2 => [201],
			3 => [301, 302, 301, 0, -5],
			4 => [401, 402],
		];
		$GLOBALS['test_has_custom_filter'] = false;
		function user_can($uid, $cap) { return !empty($GLOBALS['test_caps'][(int)$uid][$cap]); }
		function wp_mem_guest_is_scoped_guest($uid) { return !empty($GLOBALS['test_guests'][(int)$uid]); }
		function get_user_option($key, $uid) { return $key === 'wp_mem_shared_pages' ? ($GLOBALS['test_shared'][(int)$uid] ?? []) : false; }
		function is_user_member_of_blog($uid) { return true; }
		function has_filter($tag) { return $tag === 'wp_mem_user_can_read_page' && $GLOBALS['test_has_custom_filter']; }

		require $argv[1];
		$tables = ['posts' => 'wp_posts', 'postmeta' => 'wp_postmeta'];

		$out = [
			'loggedOut'       => wp_mem_workspace_posts_visibility_where(0, ['page'], $tables),
			'adminAll'        => wp_mem_workspace_posts_visibility_where(1, ['page', 'post', 'wp_mem_record'], $tables),
			'subscriberDocs'  => wp_mem_workspace_posts_visibility_where(3, ['page', 'post', 'wp_mem_record'], $tables),
			'subscriberDbs'   => wp_mem_workspace_posts_visibility_where(3, 'wp_mem_db', $tables),
			'authorPages'     => wp_mem_workspace_posts_visibility_where(2, ['page', 'post'], $tables),
			'guestWithShared' => wp_mem_workspace_posts_visibility_where(4, ['page', 'post', 'wp_mem_record'], $tables),
			'guestNoShared'   => wp_mem_workspace_posts_visibility_where(4, ['page'], $tables),
			'mixedCaps'       => wp_mem_workspace_posts_visibility_where(5, ['page', 'post'], $tables),
			'unknownType'     => wp_mem_workspace_posts_visibility_where(3, ['page', 'custom_other'], $tables),
		];
		$GLOBALS['test_shared'][4] = [];
		$out['guestEmptyShared'] = wp_mem_workspace_posts_visibility_where(4, ['page', 'wp_mem_record'], $tables);
		$GLOBALS['test_has_custom_filter'] = true;
		$out['customFilter'] = wp_mem_workspace_posts_visibility_where(3, ['page'], $tables);

		echo json_encode($out, JSON_THROW_ON_ERROR);
		`,
		[treePhp]
	);

	// Logged-out visitors only query published, non-password pages.
	assert.match(result.loggedOut, /wp_posts\.post_status = 'publish'/);
	assert.match(result.loggedOut, /wp_posts\.post_password = ''/);

	// Admin / Editor with full private + edit_others caps need no visibility filter.
	assert.equal(result.adminAll, '');

	// Subscriber gets publish, own author, deduplicated shared IDs, internal pages/posts, and parent-DB-gated records.
	assert.match(result.subscriberDocs, /wp_posts\.post_type = 'page'/);
	assert.match(result.subscriberDocs, /wp_posts\.post_type = 'post'/);
	assert.match(result.subscriberDocs, /wp_posts\.post_type = 'wp_mem_record'/);
	assert.match(result.subscriberDocs, /wp_posts\.post_author = 3/);
	assert.match(result.subscriberDocs, /wp_posts\.ID IN \(301,302\)/);
	assert.match(result.subscriberDocs, /meta_key = '_wp_mem_audience' AND wp_mem_aud\.meta_value = 'internal'/);
	assert.match(result.subscriberDocs, /wp_mem_pdb\.post_type = 'wp_mem_db'/);
	assert.match(result.subscriberDocs, /NOT EXISTS \(SELECT 1 FROM wp_postmeta wp_mem_rdb0/);
	assert.doesNotMatch(result.subscriberDocs, /wp_posts\.post_status IN \('draft'/);

	// Databases do not support internal audience metadata.
	assert.match(result.subscriberDbs, /wp_posts\.post_status = 'publish'/);
	assert.match(result.subscriberDbs, /wp_posts\.ID IN \(301,302\)/);
	assert.doesNotMatch(result.subscriberDbs, /_wp_mem_audience/);

	// Author narrows pages/posts to publish, own authored, shared, or internal.
	assert.match(result.authorPages, /wp_posts\.post_author = 2/);
	assert.match(result.authorPages, /wp_posts\.ID IN \(201\)/);

	// Scoped guest NEVER queries general published or internal documents; only authored, shared IDs, and workspace records in shared DBs.
	assert.match(result.guestWithShared, /wp_posts\.post_author = 4/);
	assert.match(result.guestWithShared, /wp_posts\.ID IN \(401,402\)/);
	assert.match(result.guestWithShared, /meta_key = '_wp_mem_db' AND wp_mem_dbm\.meta_value IN \('401','402'\)/);
	assert.doesNotMatch(result.guestWithShared, /_wp_mem_audience/);
	assert.equal(result.guestEmptyShared, ' AND (wp_posts.post_author = 4)');

	// Mixed custom role keeps posts unrestricted while narrowing pages.
	assert.match(result.mixedCaps, /wp_posts\.post_type = 'post'/);
	assert.match(result.mixedCaps, /wp_posts\.post_type = 'page' AND \(/);

	// Unknown post types or custom read filters fail safe to empty SQL.
	assert.equal(result.unknownType, '');
	assert.equal(result.customFilter, '');
});

test('#561 wp_mem_workspace_user_shared_ids exact limit boundary keeps SQL IN() and overflow (>limit and >5,000) falls back cleanly', () => {
	const result = runPhp(
		`
		define('ABSPATH', dirname($argv[1]) . '/');
		class WP_Post { public $ID; public $post_type = 'page'; public $post_status = 'publish'; public $post_author = 1; }
		$GLOBALS['test_caps'] = [
			3 => ['read' => true],
			4 => ['read' => true],
		];
		$GLOBALS['test_guests'] = [4 => true];
		$GLOBALS['test_shared'] = [];
		function user_can($uid, $cap) { return !empty($GLOBALS['test_caps'][(int)$uid][$cap]); }
		function wp_mem_guest_is_scoped_guest($uid) { return !empty($GLOBALS['test_guests'][(int)$uid]); }
		function get_user_option($key, $uid) { return $key === 'wp_mem_shared_pages' ? ($GLOBALS['test_shared'][(int)$uid] ?? []) : false; }
		function is_user_member_of_blog($uid) { return true; }
		function apply_filters($tag, $value) { return $value; }

		require $argv[1];
		$tables = ['posts' => 'wp_posts', 'postmeta' => 'wp_postmeta'];
		$limit = WP_MEM_WORKSPACE_SHARED_IDS_LIMIT;

		// Exact limit distinct positive IDs mixed with duplicates and non-positive values must NOT truncate.
		$exact = array_merge([0, -9, 'bad'], range(10001, 10000 + $limit), [10001, 10000 + $limit, 0]);
		$GLOBALS['test_shared'][3] = $exact;
		$GLOBALS['test_shared'][4] = $exact;

		$truncExactSub = true;
		$idsExactSub = wp_mem_workspace_user_shared_ids(3, null, $truncExactSub);
		$whereExactSub = wp_mem_workspace_posts_visibility_where(3, ['page', 'wp_mem_record'], $tables);
		$whereExactGuest = wp_mem_workspace_posts_visibility_where(4, ['page', 'wp_mem_record'], $tables);

		// limit + 1 distinct positive IDs must flag truncation and fall back to ''.
		$overOne = array_merge($exact, [999999]);
		$GLOBALS['test_shared'][3] = $overOne;
		$GLOBALS['test_shared'][4] = $overOne;

		$truncOverOneSub = false;
		$idsOverOneSub = wp_mem_workspace_user_shared_ids(3, null, $truncOverOneSub);
		$whereOverOneSub = wp_mem_workspace_posts_visibility_where(3, ['page', 'wp_mem_record'], $tables);
		$whereOverOneGuest = wp_mem_workspace_posts_visibility_where(4, ['page', 'wp_mem_record'], $tables);

		// > 5,000 distinct positive IDs must also flag truncation and fall back cleanly.
		$overFiveK = array_merge(range(20001, 25000), [888888]);
		$GLOBALS['test_shared'][3] = $overFiveK;
		$GLOBALS['test_shared'][4] = $overFiveK;

		$truncOver5k = false;
		wp_mem_workspace_user_shared_ids(3, null, $truncOver5k);
		$whereOver5kSub = wp_mem_workspace_posts_visibility_where(3, ['page', 'wp_mem_record'], $tables);
		$whereOver5kGuest = wp_mem_workspace_posts_visibility_where(4, ['page', 'wp_mem_record'], $tables);

		echo json_encode([
			'limit' => $limit,
			'exactCount' => count($idsExactSub),
			'truncExactSub' => $truncExactSub,
			'exactSubHasIn' => str_contains($whereExactSub, 'wp_posts.ID IN (10001,') && str_contains($whereExactSub, ',' . (10000 + $limit) . ')'),
			'exactGuestHasIn' => str_contains($whereExactGuest, 'wp_posts.ID IN (10001,') && str_contains($whereExactGuest, ',' . (10000 + $limit) . ')'),
			'overOneCount' => count($idsOverOneSub),
			'truncOverOneSub' => $truncOverOneSub,
			'whereOverOneSub' => $whereOverOneSub,
			'whereOverOneGuest' => $whereOverOneGuest,
			'truncOver5k' => $truncOver5k,
			'whereOver5kSub' => $whereOver5kSub,
			'whereOver5kGuest' => $whereOver5kGuest,
		], JSON_THROW_ON_ERROR);
		`,
		[treePhp]
	);

	assert.equal(result.limit, 500);
	assert.equal(result.exactCount, 500);
	assert.equal(result.truncExactSub, false);
	assert.equal(result.exactSubHasIn, true);
	assert.equal(result.exactGuestHasIn, true);

	assert.equal(result.overOneCount, 500);
	assert.equal(result.truncOverOneSub, true);
	assert.equal(result.whereOverOneSub, '');
	assert.equal(result.whereOverOneGuest, '');

	assert.equal(result.truncOver5k, true);
	assert.equal(result.whereOver5kSub, '');
	assert.equal(result.whereOver5kGuest, '');
});

test('#561 wp_mem_workspace_posts caps batches and max_rows with constant page size and removes posts_where on early break', () => {
	const result = runPhp(
		`
		define('ABSPATH', dirname($argv[1]) . '/');
		class WP_Post {
			public $ID;
			public $post_type = 'page';
			public $post_status = 'publish';
			public function __construct($id) { $this->ID = $id; }
		}
		class WP_Query {
			private $vars;
			public function __construct($vars) { $this->vars = $vars; }
			public function get($key) { return $this->vars[$key] ?? null; }
		}
		$GLOBALS['wpdb'] = (object) ['posts' => 'wp_posts', 'postmeta' => 'wp_postmeta'];
		$GLOBALS['active_filters'] = [];
		$GLOBALS['calls'] = [];
		$GLOBALS['dataset'] = array_map(fn($i) => new WP_Post($i), range(1, 30));

		function get_current_user_id() { return 3; }
		function user_can($uid, $cap) { return $cap === 'read'; }
		function get_user_option($key, $uid) { return []; }
		function is_user_member_of_blog($uid) { return true; }
		function add_filter($tag, $cb, $prio = 10) { $GLOBALS['active_filters'][] = [$tag, $cb, $prio]; }
		function remove_filter($tag, $cb, $prio = 10) {
			$GLOBALS['active_filters'] = array_values(array_filter(
				$GLOBALS['active_filters'],
				fn($entry) => !($entry[0] === $tag && $entry[1] === $cb && $entry[2] === $prio)
			));
		}
		function apply_filters($tag, $value) { return $value; }
		function get_posts($args) {
			$where = '';
			$q = new WP_Query($args);
			foreach ($GLOBALS['active_filters'] as [$tag, $cb]) {
				if ($tag === 'posts_where') { $where = $cb($where, $q); }
			}
			$offset = isset($args['offset']) ? (int)$args['offset'] : (((int)$args['paged'] - 1) * (int)$args['posts_per_page']);
			$GLOBALS['calls'][] = [
				'posts_per_page' => $args['posts_per_page'],
				'paged'          => $args['paged'] ?? null,
				'offset'         => $offset,
				'where'          => $where,
				'filter_count'   => count($GLOBALS['active_filters']),
			];
			return array_slice($GLOBALS['dataset'], $offset, $args['posts_per_page']);
		}

		require $argv[1];

		// Case 1: max_batches cap stops strictly at 2 batches (8 items out of 30) and marks truncated=true.
		$state1 = new stdClass();
		$ids1 = [];
		foreach (wp_mem_workspace_posts(['post_type' => 'page'], ['batch_size' => 4, 'max_batches' => 2, 'state' => $state1]) as $p) {
			$ids1[] = $p->ID;
		}
		$calls1 = $GLOBALS['calls'];
		$filtersAfter1 = count($GLOBALS['active_filters']);

		// Case 1b: exact cap (dataset has exactly 8 rows, batch_size=4, max_batches=2) must NOT falsely mark truncated.
		$GLOBALS['dataset'] = array_map(fn($i) => new WP_Post($i), range(1, 8));
		$GLOBALS['calls'] = [];
		$stateExact = new stdClass();
		$idsExact = [];
		foreach (wp_mem_workspace_posts(['post_type' => 'page'], ['batch_size' => 4, 'max_batches' => 2, 'state' => $stateExact]) as $p) {
			$idsExact[] = $p->ID;
		}
		$GLOBALS['dataset'] = array_map(fn($i) => new WP_Post($i), range(1, 30));

		// Case 2: non-multiple max_rows = 7 with batch_size = 4 avoids OFFSET overlap and yields 7 exact rows.
		$GLOBALS['calls'] = [];
		$state2 = new stdClass();
		$ids2 = [];
		foreach (wp_mem_workspace_posts(['post_type' => 'page'], ['batch_size' => 4, 'max_batches' => 5, 'max_rows' => 7, 'state' => $state2]) as $p) {
			$ids2[] = $p->ID;
		}
		$calls2 = $GLOBALS['calls'];

		// Case 3: early break mid-batch leaves zero dangling posts_where filters.
		$GLOBALS['calls'] = [];
		$filtersDuringYield = -1;
		foreach (wp_mem_workspace_posts(['post_type' => 'page'], ['batch_size' => 4, 'max_batches' => 5]) as $p) {
			$filtersDuringYield = count($GLOBALS['active_filters']);
			break;
		}
		$filtersAfterBreak = count($GLOBALS['active_filters']);

		echo json_encode([
			'ids1' => $ids1,
			'state1' => $state1,
			'calls1' => $calls1,
			'filtersAfter1' => $filtersAfter1,
			'idsExact' => $idsExact,
			'stateExact' => $stateExact,
			'ids2' => $ids2,
			'state2' => $state2,
			'calls2' => $calls2,
			'filtersDuringYield' => $filtersDuringYield,
			'filtersAfterBreak' => $filtersAfterBreak,
		], JSON_THROW_ON_ERROR);
		`,
		[treePhp]
	);

	assert.deepEqual(result.ids1, [1, 2, 3, 4, 5, 6, 7, 8]);
	assert.equal(result.state1.batches, 2);
	assert.equal(result.state1.scanned, 8);
	assert.equal(result.state1.truncated, true);
	assert.equal(result.calls1.length, 2);
	assert.match(result.calls1[0].where, /wp_posts\.post_status = 'publish'/);
	assert.equal(result.filtersAfter1, 0);

	assert.deepEqual(result.idsExact, [1, 2, 3, 4, 5, 6, 7, 8]);
	assert.equal(result.stateExact.batches, 2);
	assert.equal(result.stateExact.scanned, 8);
	assert.equal(result.stateExact.truncated, false);

	assert.deepEqual(result.ids2, [1, 2, 3, 4, 5, 6, 7]);
	assert.equal(result.state2.batches, 2);
	assert.equal(result.state2.scanned, 7);
	assert.equal(result.state2.truncated, true);
	assert.deepEqual(
		result.calls2.map((c) => [c.offset, c.posts_per_page]),
		[
			[0, 4],
			[4, 4],
		]
	);

	// Filter is removed before yielding and stays clean after early break.
	assert.equal(result.filtersDuringYield, 0);
	assert.equal(result.filtersAfterBreak, 0);
});

test('#561 comment search caps candidate batches and checks access before yielding even when the first batch is denied', () => {
	const result = runPhp(
		`
		define('ABSPATH', dirname($argv[1]) . '/');
		class WP_Comment {
			public $comment_ID;
			public $comment_post_ID;
			public function __construct($id, $pid) { $this->comment_ID = $id; $this->comment_post_ID = $pid; }
		}
		$GLOBALS['calls'] = [];
		$GLOBALS['comments'] = array_map(fn($i) => new WP_Comment($i, ($i % 3) + 1), range(1, 25));
		function absint($v) { return abs((int)$v); }
		function apply_filters($tag, $value) { return $value; }
		class WP_Comment_Query {
			public function query($args) {
				$GLOBALS['calls'][] = $args;
				$list = $GLOBALS['comments'];
				if (!empty($args['post__in'])) {
					$allowed = array_map('intval', $args['post__in']);
					$list = array_values(array_filter($list, fn($c) => in_array((int)$c->comment_post_ID, $allowed, true)));
				}
				return array_column(array_slice($list, (int)$args['offset'], (int)$args['number']), 'comment_ID');
			}
		}
		function get_comment($id) { return $GLOBALS['comments'][$id - 1]; }
		function wp_mem_record_is_database_post($id) { return $id === 1; }
		function wp_mem_record_can_read_comment_post($id) { return false; }
		function wp_mem_sharing_comment_is_private($comment) { return $comment->comment_ID <= 3; }
		function wp_mem_core_notes_user_can_access_post($id) { return false; }

		require $argv[1];

		// Empty post__in must trigger zero queries.
		$emptyIds = [];
		foreach (wp_mem_commands_search_comments(['post__in' => []]) as $c) {
			$emptyIds[] = $c->comment_ID;
		}
		$callsAfterEmpty = count($GLOBALS['calls']);

		// Non-empty post__in passes deduplicated IDs and respects batch cap.
		$state = new stdClass();
		$scopedIds = [];
		foreach (wp_mem_commands_search_comments(['post__in' => [2, '2', 0]], ['batch_size' => 3, 'max_batches' => 2, 'state' => $state]) as $c) {
			$scopedIds[] = $c->comment_ID;
		}
		$scopedCalls = $GLOBALS['calls'];
		$batches = iterator_to_array(wp_mem_commands_search_comments([], ['batch_size' => 3, 'max_batches' => 2]), false);

		echo json_encode([
			'emptyIds' => $emptyIds,
			'callsAfterEmpty' => $callsAfterEmpty,
			'scopedIds' => $scopedIds,
			'state' => $state,
			'scopedCalls' => $scopedCalls,
			'visible' => array_column($batches, 'comment_ID'),
		], JSON_THROW_ON_ERROR);
		`,
		[commandsPhp]
	);

	assert.deepEqual(result.emptyIds, []);
	assert.equal(result.callsAfterEmpty, 0);
	assert.deepEqual(result.scopedIds, [4, 7, 10, 13, 16]);
	assert.deepEqual(result.visible, [4, 5]);
	assert.equal(result.scopedCalls[0].fields, 'ids');
	assert.equal(result.state.batches, 2);
	assert.equal(result.state.scanned, 6);
	assert.equal(result.state.truncated, true);
	assert.deepEqual(result.scopedCalls[0].post__in, [2]);
	assert.equal(result.scopedCalls[0].number, 3);
	assert.equal(result.scopedCalls[0].offset, 0);
	assert.equal(result.scopedCalls[1].offset, 3);
});

test('#561 wp_mem_guests_find_candidate_page_ids scopes non-admins to own author and caps batches without -1', () => {
	const result = runPhp(
		`
		define('ABSPATH', dirname($argv[1]) . '/');
		$GLOBALS['query_log'] = [];
		$GLOBALS['caps'] = [
			1 => ['manage_options' => true],
			2 => ['edit_posts' => true],
		];
		$GLOBALS['all_shared'] = range(101, 125);
		$GLOBALS['author_shared'] = [2 => [102, 105, 108]];

		function absint($v) { return abs((int)$v); }
		function user_can($uid, $cap) { return !empty($GLOBALS['caps'][(int)$uid][$cap]); }
		function apply_filters($tag, $value) {
			if ($tag === 'wp_mem_guests_candidate_batch_size') return 4;
			if ($tag === 'wp_mem_guests_candidate_max_batches') return 2;
			return $value;
		}
		class WP_Query {
			public $posts = [];
			public function __construct($args) {
				$GLOBALS['query_log'][] = $args;
				$pool = isset($args['author']) ? ($GLOBALS['author_shared'][(int)$args['author']] ?? []) : $GLOBALS['all_shared'];
				$offset = ((int)$args['paged'] - 1) * (int)$args['posts_per_page'];
				$this->posts = array_slice($pool, $offset, (int)$args['posts_per_page']);
			}
		}

		require $argv[1];

		$single = wp_mem_guests_find_candidate_page_ids(42, 2);
		$callsAfterSingle = count($GLOBALS['query_log']);

		$authorIds = wp_mem_guests_find_candidate_page_ids(0, 2);
		$authorCalls = $GLOBALS['query_log'];

		$GLOBALS['query_log'] = [];
		$adminIds = wp_mem_guests_find_candidate_page_ids(0, 1);
		$adminCalls = $GLOBALS['query_log'];

		echo json_encode([
			'single' => $single,
			'callsAfterSingle' => $callsAfterSingle,
			'authorIds' => $authorIds,
			'authorCalls' => $authorCalls,
			'adminIds' => $adminIds,
			'adminCalls' => $adminCalls,
		], JSON_THROW_ON_ERROR);
		`,
		[guestsPhp]
	);

	assert.deepEqual(result.single, [42]);
	assert.equal(result.callsAfterSingle, 0);

	// Non-admin caller is strictly scoped to author => 2 and never uses posts_per_page => -1.
	assert.deepEqual(result.authorIds, [102, 105, 108]);
	assert.equal(result.authorCalls.length, 1);
	assert.equal(result.authorCalls[0].author, 2);
	assert.equal(result.authorCalls[0].posts_per_page, 4);
	assert.equal(result.authorCalls[0].update_post_meta_cache, false);

	// Admin omits author filter, still uses bounded pagination, and stops at max_batches (2 * 4 = 8).
	assert.deepEqual(result.adminIds, [101, 102, 103, 104, 105, 106, 107, 108]);
	assert.equal(result.adminCalls.length, 2);
	assert.equal('author' in result.adminCalls[0], false);
	assert.equal(result.adminCalls[0].posts_per_page, 4);
	assert.equal(result.adminCalls[1].paged, 2);
});
