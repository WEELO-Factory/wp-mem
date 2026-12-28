import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';

import { isSupportedSpacedDateQuery, normalizeCalendarMonth } from '../src/admin/calendar.mjs';
import { hasOpenInteractiveOverlay, isFormInputTarget, isVisibleElement } from '../src/admin/dom-guards.mjs';
import { decodeBase64Bytes, triggerBinaryDownload } from '../src/admin/download.mjs';
import { isEmbeddedEditor, postToParent } from '../src/admin/editor-bridge.mjs';

import { normalizeCalendarMonth as bootNormalizeCalendarMonth } from '../src/admin/boot.mjs';
import { normalizeCalendarMonth as dbNormalizeCalendarMonth } from '../src/admin/databases.mjs';
import { isFormInputTarget as commandsIsFormInputTarget } from '../src/admin/commands.mjs';
import { isSupportedSpacedDateQuery as sharingIsSupportedSpacedDateQuery } from '../src/admin/sharing.mjs';
import { isSupportedSpacedDateQuery as collabIsSupportedSpacedDateQuery } from '../src/collaboration/66.mjs';
import {
	decodeBase64Bytes as backupDecodeBase64Bytes,
	triggerBinaryDownload as backupTriggerBinaryDownload,
} from '../src/admin/backup.mjs';
import { triggerBinaryDownload as exportTriggerBinaryDownload } from '../src/admin/workspace-export.mjs';

const REPO_ROOT = fileURLToPath(new URL('..', import.meta.url));

function listSourceFiles(dir) {
	const results = [];
	for (const entry of readdirSync(dir, { withFileTypes: true })) {
		const full = join(dir, entry.name);
		if (entry.isDirectory()) {
			results.push(...listSourceFiles(full));
		} else if (/\.(?:m?js|jsx)$/.test(entry.name)) {
			results.push(full);
		}
	}
	return results;
}

test('#470 normalizeCalendarMonth validates YYYY-MM strings and shares one implementation', () => {
	assert.equal(normalizeCalendarMonth('2026-01'), '2026-01');
	assert.equal(normalizeCalendarMonth('  2026-12  '), '2026-12');
	for (const bad of ['', '2026-00', '2026-13', '0000-05', '2026-1', '2026-01-01', 'nope', null, undefined, 202601]) {
		assert.equal(normalizeCalendarMonth(bad), '', `Expected empty month for ${String(bad)}`);
	}
	assert.equal(bootNormalizeCalendarMonth, normalizeCalendarMonth);
	assert.equal(dbNormalizeCalendarMonth, normalizeCalendarMonth);
});

test('#470 isSupportedSpacedDateQuery matches supported phrases and prefixes and shares one implementation', () => {
	for (const valid of [
		'next ',
		'next week',
		'Next Week',
		'last ',
		'last week',
		'next monday',
		'next sun',
		'in ',
		'in 3',
		'in 3 ',
		'in 3 d',
		'in 3 day',
		'in 3 days',
		'IN 120 DAYS',
	]) {
		assert.equal(isSupportedSpacedDateQuery(valid), true, `Expected true for "${valid}"`);
	}

	for (const invalid of [
		'',
		null,
		undefined,
		'tomorrow',
		'next  week',
		'next\nweek',
		'editor review',
		'in 1000 days',
		'in days',
	]) {
		assert.equal(isSupportedSpacedDateQuery(invalid), false, `Expected false for "${String(invalid)}"`);
	}

	assert.equal(sharingIsSupportedSpacedDateQuery, isSupportedSpacedDateQuery);
	assert.equal(collabIsSupportedSpacedDateQuery, isSupportedSpacedDateQuery);
});

test('#470 triggerBinaryDownload handles both Blob and base64 inputs and shares one implementation', () => {
	assert.equal(backupDecodeBase64Bytes, decodeBase64Bytes);
	assert.equal(backupTriggerBinaryDownload, triggerBinaryDownload);
	assert.equal(exportTriggerBinaryDownload, triggerBinaryDownload);

	const decoded = decodeBase64Bytes(Buffer.from('PK\x03\x04').toString('base64'));
	assert.deepEqual(Array.from(decoded), [80, 75, 3, 4]);

	const createdBlobs = [];
	const revokedUrls = [];
	const anchors = [];
	const scheduled = [];

	const origCreateObjectURL = URL.createObjectURL;
	const origRevokeObjectURL = URL.revokeObjectURL;
	const origDocument = globalThis.document;
	const origSetTimeout = globalThis.setTimeout;

	try {
		URL.createObjectURL = (blob) => {
			createdBlobs.push(blob);
			return `blob:mock-${createdBlobs.length}`;
		};
		URL.revokeObjectURL = (url) => {
			revokedUrls.push(url);
		};
		globalThis.document = {
			createElement(tag) {
				const el = {
					tag,
					href: '',
					download: '',
					style: {},
					clicked: false,
					removed: false,
					click() {
						this.clicked = true;
					},
					remove() {
						this.removed = true;
					},
				};
				anchors.push(el);
				return el;
			},
			body: {
				appended: [],
				appendChild(el) {
					this.appended.push(el);
				},
			},
		};
		globalThis.setTimeout = (fn, ms) => {
			scheduled.push({ fn, ms });
			return scheduled.length;
		};

		const exportBlob = new Blob(['export-data'], { type: 'application/zip' });
		triggerBinaryDownload('', exportBlob);
		assert.equal(createdBlobs[0], exportBlob);
		assert.equal(anchors[0].download, 'workspace-export.zip');
		assert.equal(anchors[0].href, 'blob:mock-1');
		assert.equal(anchors[0].style.display, 'none');
		assert.equal(anchors[0].clicked, true);
		assert.equal(anchors[0].removed, true);

		triggerBinaryDownload('snap.zip', 'application/zip', Buffer.from('snapshot').toString('base64'));
		assert.equal(createdBlobs[1].type, 'application/zip');
		assert.equal(createdBlobs[1].size, 8);
		assert.equal(anchors[1].download, 'snap.zip');
		assert.equal(anchors[1].clicked, true);
		assert.equal(anchors[1].removed, true);

		triggerBinaryDownload('', '', Buffer.from('x').toString('base64'));
		assert.equal(anchors[2].download, 'wp-mem-snapshot.zip');
		assert.equal(createdBlobs[2].type, 'application/zip');

		assert.equal(scheduled.length, 3);
		for (const item of scheduled) {
			assert.equal(item.ms, 1000);
			item.fn();
		}
		assert.deepEqual(revokedUrls, ['blob:mock-1', 'blob:mock-2', 'blob:mock-3']);
	} finally {
		URL.createObjectURL = origCreateObjectURL;
		URL.revokeObjectURL = origRevokeObjectURL;
		globalThis.document = origDocument;
		globalThis.setTimeout = origSetTimeout;
	}
});

test('#470 isVisibleElement, hasOpenInteractiveOverlay, and isFormInputTarget enforce DOM guards', () => {
	assert.equal(commandsIsFormInputTarget, isFormInputTarget);

	const makeEl = ({
		hidden = false,
		ariaHidden = null,
		inAdminBar = false,
		display = 'block',
		visibility = 'visible',
		width = 100,
		height = 40,
		withView = true,
	} = {}) => ({
		hidden,
		getAttribute: (name) => (name === 'aria-hidden' ? ariaHidden : null),
		closest: (sel) => (sel === '#wpadminbar' && inAdminBar ? {} : null),
		ownerDocument: withView
			? { defaultView: { getComputedStyle: () => ({ display, visibility }) } }
			: {},
		getBoundingClientRect: () => ({ width, height }),
	});

	assert.equal(isVisibleElement(null), false);
	assert.equal(isVisibleElement(makeEl({ hidden: true })), false);
	assert.equal(isVisibleElement(makeEl({ ariaHidden: 'true' })), false);
	assert.equal(isVisibleElement(makeEl({ inAdminBar: true })), false);
	assert.equal(isVisibleElement(makeEl({ display: 'none' })), false);
	assert.equal(isVisibleElement(makeEl({ visibility: 'hidden' })), false);
	assert.equal(isVisibleElement(makeEl({ width: 0, height: 10 })), false);
	assert.equal(isVisibleElement(makeEl({ width: 10, height: 0 })), false);
	assert.equal(isVisibleElement(makeEl()), true);
	assert.equal(isVisibleElement(makeEl({ withView: false })), true);

	assert.equal(hasOpenInteractiveOverlay(null), false);
	assert.equal(hasOpenInteractiveOverlay({ querySelectorAll: () => [] }), false);
	assert.equal(
		hasOpenInteractiveOverlay({ querySelectorAll: () => [makeEl({ display: 'none' })] }),
		false
	);
	assert.equal(
		hasOpenInteractiveOverlay({ querySelectorAll: () => [makeEl({ hidden: true }), makeEl()] }),
		true
	);

	assert.equal(isFormInputTarget(null), false);
	assert.equal(isFormInputTarget('input'), false);
	assert.equal(isFormInputTarget({ tagName: 'input' }), true);
	assert.equal(isFormInputTarget({ tagName: 'TEXTAREA' }), true);
	assert.equal(isFormInputTarget({ tagName: 'SELECT' }), true);
	assert.equal(isFormInputTarget({ tagName: 'DIV', getAttribute: () => 'ComboBox' }), true);
	assert.equal(isFormInputTarget({ tagName: 'DIV', getAttribute: () => 'searchbox' }), true);
	assert.equal(isFormInputTarget({ tagName: 'DIV', getAttribute: () => 'spinbutton' }), true);
	assert.equal(
		isFormInputTarget({ tagName: 'SPAN', closest: (sel) => (sel.includes('input') ? {} : null) }),
		true
	);
	assert.equal(
		isFormInputTarget({ tagName: 'DIV', getAttribute: () => 'textbox', closest: () => null }),
		false
	);
});

test('#470 isEmbeddedEditor and postToParent detect embedded frames and post safely', () => {
	assert.equal(isEmbeddedEditor(null), false);
	assert.equal(isEmbeddedEditor({ wpMemEmbedConfig: { postId: 5 } }), true);
	assert.equal(isEmbeddedEditor({ location: { search: '?post=5&wp_mem_embed=1' } }), true);
	assert.equal(isEmbeddedEditor({ location: { search: '?post=5&wp_mem_embed=0' } }), false);
	assert.equal(isEmbeddedEditor({ location: { search: '?post=5' } }), false);

	const sent = [];
	const parentWin = {
		postMessage(msg, targetOrigin) {
			sent.push({ msg, targetOrigin });
		},
	};
	const iframeWin = {
		parent: parentWin,
		location: { origin: 'https://workspace.invalid' },
	};
	assert.equal(postToParent({ type: 'wp-mem:editor', event: 'ready' }, undefined, iframeWin), true);
	assert.deepEqual(sent, [
		{ msg: { type: 'wp-mem:editor', event: 'ready' }, targetOrigin: 'https://workspace.invalid' },
	]);

	assert.equal(
		postToParent({ source: 'wp-mem-sharing-editor', type: 'editor-state', data: {} }, 'https://override.invalid', iframeWin),
		true
	);
	assert.equal(sent[1].targetOrigin, 'https://override.invalid');

	const topWin = { location: { origin: 'https://workspace.invalid' } };
	topWin.parent = topWin;
	assert.equal(postToParent({ ok: true }, undefined, topWin), false);

	const throwingWin = {
		parent: {
			postMessage() {
				throw new Error('detached');
			},
		},
		location: { origin: 'https://workspace.invalid' },
	};
	assert.equal(postToParent({ ok: true }, undefined, throwingWin), false);
});

test('#470 browser helper bundles (IIFE and ESM) match canonical helpers and wire classic/module scripts', async () => {
	const helpersIife = readFileSync(new URL('../assets/admin/helpers.js', import.meta.url), 'utf8');
	const sandbox = { URLSearchParams };
	sandbox.window = sandbox;
	runInNewContext(helpersIife, sandbox);

	assert.equal(typeof sandbox.wpMemHelpers, 'object');
	for (const name of [
		'isVisibleElement',
		'hasOpenInteractiveOverlay',
		'isFormInputTarget',
		'isSupportedSpacedDateQuery',
		'isEmbeddedEditor',
		'postToParent',
	]) {
		assert.equal(typeof sandbox.wpMemHelpers[name], 'function', `Missing IIFE helper ${name}`);
	}

	assert.equal(sandbox.wpMemHelpers.isSupportedSpacedDateQuery('next week'), true);
	assert.equal(sandbox.wpMemHelpers.isFormInputTarget({ tagName: 'INPUT' }), true);
	assert.equal(sandbox.wpMemHelpers.isEmbeddedEditor({ location: { search: '?wp_mem_embed=1' } }), true);

	const helpersEsm = await import(new URL('../assets/admin/helpers.mjs', import.meta.url));
	assert.equal(helpersEsm.isSupportedSpacedDateQuery('in 3 days'), true);
	assert.equal(helpersEsm.isFormInputTarget({ tagName: 'SELECT' }), true);
	assert.equal(helpersEsm.isEmbeddedEditor({ wpMemEmbedConfig: {} }), true);

	// Verify 23-action.mjs imports from ../admin/helpers.mjs cleanly and posts duplicate events when embedded.
	const posted = [];
	const origWindow = globalThis.window;
	try {
		globalThis.window = {
			wpMemEmbedConfig: { postId: 12 },
			location: { origin: 'https://workspace.invalid', search: '?wp_mem_embed=1', assign() {} },
			parent: {
				postMessage(msg, origin) {
					posted.push({ msg, origin });
				},
			},
			wp: {
				apiFetch: async () => ({
					id: 99,
					title: 'Copied page',
					editUrl: '/wp-admin/post.php?post=99',
					embedEditUrl: '/wp-admin/post.php?post=99&wp_mem_embed=1',
					workspaceEditUrl: '/#/page/99',
				}),
			},
		};
		const actionModule = await import(new URL('../assets/features/23-action.mjs', import.meta.url));
		const action = actionModule.default['wp-mem-duplicate-page'];
		assert.equal(action.isEligible({ id: 12, type: 'page', status: 'publish' }), true);
		await action.callback([{ id: 12 }]);
		assert.equal(posted.length, 1);
		assert.equal(posted[0].origin, 'https://workspace.invalid');
		assert.equal(posted[0].msg.type, 'wp-mem:editor');
		assert.equal(posted[0].msg.event, 'duplicated');
		assert.equal(posted[0].msg.postId, 99);
	} finally {
		globalThis.window = origWindow;
	}
	// Verify classic scripts load cleanly with assets/admin/helpers.js and call window.wpMemHelpers.
	// 1) document-editor.js: routes Ctrl+\ to parent via postToParent, blocks on form input & open overlay.
	{
		const postedMessages = [];
		let keydownHandler = null;
		let overlayOpen = false;
		const doc = {
			readyState: 'complete',
			body: {},
			documentElement: {},
			addEventListener() {},
			querySelectorAll(sel) {
				if (sel === 'iframe[name="editor-canvas"]') return [];
				if (!overlayOpen) return [];
				return [
					{
						hidden: false,
						getAttribute: () => null,
						closest: () => null,
						ownerDocument: { defaultView: { getComputedStyle: () => ({ display: 'block', visibility: 'visible' }) } },
						getBoundingClientRect: () => ({ width: 200, height: 100 }),
					},
				];
			},
			getElementById: () => null,
		};
		const ctx = {
			URLSearchParams,
			WeakSet,
			document: doc,
			location: { origin: 'https://workspace.invalid', search: '?post=7&wp_mem_embed=1' },
			parent: {
				postMessage(msg, targetOrigin) {
					postedMessages.push({ msg, targetOrigin });
				},
			},
			addEventListener(type, fn) {
				if (type === 'keydown') keydownHandler = fn;
			},
			setInterval: () => 1,
			clearInterval() {},
		};
		doc.defaultView = ctx;
		ctx.window = ctx;
		runInNewContext(helpersIife, ctx);
		const docEditorScript = readFileSync(new URL('../assets/admin/document-editor.js', import.meta.url), 'utf8');
		runInNewContext(docEditorScript, ctx);

		assert.equal(typeof keydownHandler, 'function');

		// Form input target is ignored via isFormInputTarget.
		let prevented = false;
		keydownHandler({
			key: '\\',
			ctrlKey: true,
			target: { tagName: 'INPUT', ownerDocument: doc },
			preventDefault() {
				prevented = true;
			},
			stopPropagation() {},
		});
		assert.equal(prevented, false);
		assert.equal(postedMessages.length, 0);

		// Open interactive overlay is ignored via hasOpenInteractiveOverlay.
		overlayOpen = true;
		keydownHandler({
			key: '\\',
			ctrlKey: true,
			target: { tagName: 'DIV', ownerDocument: doc },
			preventDefault() {
				prevented = true;
			},
			stopPropagation() {},
		});
		assert.equal(prevented, false);
		assert.equal(postedMessages.length, 0);

		// Clean editor canvas routes command to parent via postToParent.
		overlayOpen = false;
		keydownHandler({
			key: '\\',
			ctrlKey: true,
			target: { tagName: 'DIV', ownerDocument: doc },
			preventDefault() {
				prevented = true;
			},
			stopPropagation() {},
		});
		assert.equal(prevented, true);
		assert.equal(postedMessages.length, 1);
		assert.deepEqual(JSON.parse(JSON.stringify(postedMessages[0])), {
			msg: { type: 'wp-mem:editor', event: 'command', command: 'toggle-sidebar' },
			targetOrigin: 'https://workspace.invalid',
		});
	}

	// 2) sharing-editor.js: posts draft-snapshot to parent via window.wpMemHelpers.postToParent.
	{
		const postedMessages = [];
		let messageHandler = null;
		const ctx = {
			URLSearchParams,
			document: { addEventListener() {}, querySelector: () => null },
			location: { origin: 'https://workspace.invalid' },
			parent: {
				postMessage(msg, targetOrigin) {
					postedMessages.push({ msg, targetOrigin });
				},
			},
			addEventListener(type, fn) {
				if (type === 'message') messageHandler = fn;
			},
			setTimeout,
			wp: {
				data: {
					select: (store) =>
						store === 'core/editor'
							? {
									getCurrentPostId: () => 42,
									getEditedPostAttribute: () => 'Draft Title',
									getEditedPostContent: () => '<p>Body</p>',
									isEditedPostDirty: () => true,
								}
							: null,
					subscribe: () => () => {},
				},
			},
		};
		ctx.window = ctx;
		runInNewContext(helpersIife, ctx);
		const sharingEditorScript = readFileSync(new URL('../assets/admin/sharing-editor.js', import.meta.url), 'utf8');
		runInNewContext(sharingEditorScript, ctx);

		assert.equal(typeof messageHandler, 'function');
		messageHandler({
			origin: 'https://workspace.invalid',
			data: { source: 'wp-mem-sharing-workspace', type: 'request-draft-snapshot' },
		});
		assert.equal(postedMessages.length, 1);
		assert.deepEqual(JSON.parse(JSON.stringify(postedMessages[0])), {
			msg: {
				source: 'wp-mem-sharing-editor',
				type: 'draft-snapshot',
				data: { postId: 42, title: 'Draft Title', content: '<p>Body</p>', isDirty: true },
			},
			targetOrigin: 'https://workspace.invalid',
		});
	}

	// 3) assets/features/23.js: uses window.wpMemHelpers.isEmbeddedEditor and postToParent.
	{
		const postedMessages = [];
		const ctx = {
			URLSearchParams,
			wpMemEmbedConfig: { postId: 15 },
			location: { origin: 'https://workspace.invalid', search: '?wp_mem_embed=1', assign() {} },
			parent: {
				postMessage(msg, targetOrigin) {
					postedMessages.push({ msg, targetOrigin });
				},
			},
			wp: {
				plugins: { registerPlugin() {} },
				element: { createElement() {}, Fragment: 'Fragment', useState: () => [false, () => {}] },
				data: { useSelect: () => null, useDispatch: () => null },
				apiFetch: () =>
					Promise.resolve({
						id: 55,
						title: 'Duplicated',
						editUrl: '/wp-admin/post.php?post=55',
						embedEditUrl: '/wp-admin/post.php?post=55&wp_mem_embed=1',
						workspaceEditUrl: '/#/page/55',
					}),
				components: {},
			},
		};
		ctx.window = ctx;
		runInNewContext(helpersIife, ctx);
		const feat23Script = readFileSync(new URL('../assets/features/23.js', import.meta.url), 'utf8');
		runInNewContext(feat23Script, ctx);
		await ctx.window.wpMemDuplicatePage(15);
		assert.equal(postedMessages.length, 1);
		assert.equal(postedMessages[0].msg.event, 'duplicated');
		assert.equal(postedMessages[0].msg.postId, 55);
	}
});

test('#470 PHP enqueues register wp-mem-helpers and declare it as a dependency for all classic helper consumers', () => {
	const phpScript = `
	define('ABSPATH', $argv[1] . '/');
	define('WP_MEM_DIR', $argv[1] . '/');
	define('WP_MEM_URL', 'https://example.test/wp-content/plugins/wp-mem/');
	$registered = array();
	$enqueued = array();
	function add_action() {}
	function add_filter() {}
	function plugin_dir_path($f) { return rtrim(dirname($f), '/') . '/'; }
	function plugin_dir_url($f) { return 'https://example.test/wp-content/plugins/wp-mem/'; }
	function trailingslashit($s) { return rtrim((string) $s, '/\\\\') . '/'; }
	function wp_register_script($h, $src = '', $deps = array()) { global $registered; $registered[$h] = array('src' => $src, 'deps' => $deps); }
	function wp_script_is($h, $list = 'enqueued') { global $registered, $enqueued; return $list === 'registered' ? isset($registered[$h]) : isset($enqueued[$h]); }
	function wp_enqueue_script($h, $src = '', $deps = array()) { global $enqueued; $enqueued[$h] = array('src' => $src, 'deps' => $deps); }
	function wp_add_inline_script() {}
	function wp_register_style() {}
	function wp_enqueue_style() {}
	function wp_add_inline_style() {}
	function wp_json_encode($v) { return json_encode($v); }
	function wp_date($f) { return '2026-12-26'; }
	function wp_mem_version() { return '0.0.16'; }
	function is_admin() { return true; }
	function is_user_logged_in() { return true; }
	function current_user_can() { return true; }
	function absint($v) { return abs((int) $v); }
	function get_current_screen() { return (object) array('post_type' => 'page'); }
	function get_post_type_object($t) { return (object) array('cap' => (object) array('create_posts' => 'edit_pages')); }
	function wp_unslash($v) { return $v; }
	function sanitize_text_field($v) { return (string) $v; }
	function sanitize_key($v) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $v)); }
	$_GET['wp_mem_embed'] = '1';
	$_GET['post_type'] = 'page';
	$pagenow = 'post-new.php';

	require WP_MEM_DIR . 'includes/helpers.php';
	require WP_MEM_DIR . 'includes/document.php';
	require WP_MEM_DIR . 'includes/sharing.php';
	require WP_MEM_DIR . 'includes/features/14.php';
	require WP_MEM_DIR . 'includes/features/23.php';
	require WP_MEM_DIR . 'includes/features/66.php';

	wp_mem_document_enqueue_embed_assets();
	wp_mem_sharing_enqueue_editor_bridge('post-new.php');
	wp_mem_feature_14_enqueue_block_editor_assets();
	wp_mem_feature_23_enqueue_editor_assets();
	wp_mem_mentions_enqueue_editor_assets();

	echo json_encode(array('registered' => $registered, 'enqueued' => $enqueued), JSON_THROW_ON_ERROR);
	`;
	const out = execFileSync('php', ['-r', phpScript, REPO_ROOT], { encoding: 'utf8' });
	const parsed = JSON.parse(out);
	assert.ok(parsed.registered['wp-mem-helpers'], 'wp-mem-helpers should be registered');
	assert.match(parsed.registered['wp-mem-helpers'].src, /assets\/admin\/helpers\.js$/);

	for (const handle of [
		'wp-mem-document-editor',
		'wp-mem-sharing-editor',
		'wp-mem-feature-14-table-nav',
		'wp-mem-feature-23',
		'wp-mem-inline-mentions',
	]) {
		assert.ok(
			parsed.enqueued[handle]?.deps.includes('wp-mem-helpers'),
			`${handle} must depend on wp-mem-helpers`
		);
	}
});

test('#470 prevents duplicate definitions of extracted shared helpers across src/ and assets/', () => {
	const canonicalOwners = {
		isVisibleElement: 'src/admin/dom-guards.mjs',
		hasOpenInteractiveOverlay: 'src/admin/dom-guards.mjs',
		isFormInputTarget: 'src/admin/dom-guards.mjs',
		isSupportedSpacedDateQuery: 'src/admin/calendar.mjs',
		normalizeCalendarMonth: 'src/admin/calendar.mjs',
		triggerBinaryDownload: 'src/admin/download.mjs',
		postToParent: 'src/admin/editor-bridge.mjs',
		isEmbeddedEditor: 'src/admin/editor-bridge.mjs',
	};

	const compiledBundles = new Set([
		'assets/admin/workspace.js',
		'assets/admin/dataviews.js',
		'assets/admin/helpers.js',
		'assets/admin/helpers.mjs',
	]);

	const files = [
		...listSourceFiles(join(REPO_ROOT, 'src')),
		...listSourceFiles(join(REPO_ROOT, 'assets')),
	].filter((file) => !compiledBundles.has(relative(REPO_ROOT, file)));

	const definitions = new Map(Object.keys(canonicalOwners).map((name) => [name, []]));

	for (const file of files) {
		const relPath = relative(REPO_ROOT, file);
		const content = readFileSync(file, 'utf8');
		for (const name of Object.keys(canonicalOwners)) {
			const declPattern = new RegExp(
				`(?:\\bfunction\\s+${name}\\s*\\(|\\b(?:const|let|var)\\s+${name}\\s*=\\s*(?:async\\s*)?(?:function\\b|\\(|[A-Za-z_$][\\w$]*\\s*=>))`,
				'g'
			);
			const matches = content.match(declPattern);
			if (matches) {
				for (let i = 0; i < matches.length; i += 1) {
					definitions.get(name).push(relPath);
				}
			}
		}
	}

	for (const [name, expectedOwner] of Object.entries(canonicalOwners)) {
		assert.deepEqual(
			definitions.get(name),
			[expectedOwner],
			`Expected ${name} to be defined only in ${expectedOwner}, found in: ${definitions.get(name).join(', ') || 'nowhere'}`
		);
	}
});

test('#601 forbids duplicate URL and srcset safety validators outside the canonical modules', () => {
	const canonicalJs = 'src/shared/url.mjs';
	const canonicalPhp = 'includes/shared.php';
	const jsDecl = /(?:\bfunction\s+(isSafeUrl|isSafeLinkUrl)\s*\()/g;
	const phpDecl = /function\s+(\w*(?:is_safe_url|extract_srcset_urls))\s*\(/g;

	const jsFiles = [
		...listSourceFiles(join(REPO_ROOT, 'src')),
		...listSourceFiles(join(REPO_ROOT, 'assets')),
	].filter((file) => {
		const rel = relative(REPO_ROOT, file);
		return ![
			'assets/admin/workspace.js',
			'assets/admin/dataviews.js',
			'assets/admin/helpers.js',
			'assets/admin/helpers.mjs',
		].includes(rel);
	});

	const jsFound = [];
	for (const file of jsFiles) {
		const relPath = relative(REPO_ROOT, file);
		const content = readFileSync(file, 'utf8');
		for (const match of content.matchAll(jsDecl)) {
			jsFound.push(`${relPath}:${match[1]}`);
		}
	}

	assert.deepEqual(
		jsFound.filter((entry) => !entry.startsWith(`${canonicalJs}:`)).sort(),
		[],
		`Duplicate JS URL validators found: ${jsFound.join(', ')}`
	);
	assert.ok(
		jsFound.includes(`${canonicalJs}:isSafeUrl`) && jsFound.includes(`${canonicalJs}:isSafeLinkUrl`),
		'Canonical JS URL helpers must live in src/shared/url.mjs'
	);

	const phpFiles = [];
	const walkPhp = (dir) => {
		for (const entry of readdirSync(dir, { withFileTypes: true })) {
			const full = join(dir, entry.name);
			if (entry.isDirectory()) {
				walkPhp(full);
			} else if (entry.name.endsWith('.php')) {
				phpFiles.push(full);
			}
		}
	};
	walkPhp(join(REPO_ROOT, 'includes'));

	const phpFound = [];
	for (const file of phpFiles) {
		const relPath = relative(REPO_ROOT, file);
		const content = readFileSync(file, 'utf8');
		for (const match of content.matchAll(phpDecl)) {
			phpFound.push(`${relPath}:${match[1]}`);
		}
	}

	assert.deepEqual(
		phpFound.filter((entry) => !entry.startsWith(`${canonicalPhp}:`)).sort(),
		[],
		`Duplicate PHP URL/srcset validators found: ${phpFound.join(', ')}`
	);
	assert.ok(
		phpFound.includes(`${canonicalPhp}:wp_mem_is_safe_url`) &&
			phpFound.includes(`${canonicalPhp}:wp_mem_extract_srcset_urls`),
		'Canonical PHP URL helpers must live in includes/shared.php'
	);
});
