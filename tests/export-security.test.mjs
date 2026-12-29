import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const transferPhp = fileURLToPath(new URL('../includes/transfer.php', import.meta.url));
const workspaceExportPhp = fileURLToPath(new URL('../includes/workspace-export.php', import.meta.url));
const mediaPhp = fileURLToPath(new URL('../includes/media.php', import.meta.url));

function runPhp(snippet, files = [], payload = {}, args = []) {
	const wrapper = `
		$files = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
		$args = array_slice($argv, 2);
		$payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		${snippet}
	`;
	const out = execFileSync('php', ['-r', wrapper, JSON.stringify(files), ...args.map(String)], {
		input: JSON.stringify(payload),
		encoding: 'utf8',
	});
	return JSON.parse(out);
}

test('#543 neutralizes spreadsheet formula cells in shared CSV formatter and standalone workspace exporter', () => {
	const cells = [
		'=1+1',
		'=HYPERLINK("http://example.test","click")',
		"=cmd|'/c calc'!A1",
		'+1+1',
		'-1+1',
		'@SUM(1+1)',
		'  =1+1',
		'\t=1+1',
		'\tplain',
		'\r=1+1',
		'\n=1+1',
		'\uFEFF=1+1',
		'\u00A0=1+1',
		'  -1+1',
		'-42',
		-42,
		-3.14,
		0,
		true,
		false,
		null,
		'',
		'Normal text',
		'2 + 2 = 4',
		'user@example.test',
		'foo-bar',
		'Line 1\nLine 2',
	];

	const shared = runPhp(
		`
		define('ABSPATH', dirname($files[0]) . '/');
		function add_action() {}
		function add_filter() {}
		function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
		require $files[0];
		require $files[1];

		$lineTransfer = wp_mem_transfer_format_csv_line($payload['cells']);
		$lineWorkspace = wp_mem_workspace_export_csv_line($payload['cells']);

		$schema = [
			['id' => 'notes', 'name' => '=FormulaHeader', 'type' => 'text'],
			['id' => 'delta', 'name' => 'Delta', 'type' => 'number'],
			['id' => 'owner', 'name' => 'Owner', 'type' => 'person'],
			['id' => 'tags', 'name' => 'Tags', 'type' => 'tags'],
			['id' => 'rel', 'name' => 'Related', 'type' => 'relation'],
		];
		$records = [
			[
				'id' => 10,
				'title' => '=1+1',
				'fields' => [
					'notes' => '=HYPERLINK("http://example.test","click")',
					'delta' => -12.5,
					'owner' => 7,
					'tags' => ['+urgent', 'api'],
					'rel' => [99],
				],
				'resolvedRelations' => [
					'rel' => [['id' => 99, 'title' => '@Target']],
				],
			],
		];
		$resolver = static fn($uid) => 7 === (int) $uid ? '-Owner' : '';
		$dbCsv = wp_mem_transfer_build_database_csv($schema, $records, [
			'title_column' => '+Title',
			'person_resolver' => $resolver,
		]);
		$wsCsv = wp_mem_workspace_export_build_database_csv('+Title', $schema, $records, $resolver);

		$parseCsv = static function (string $csv): array {
			$fp = fopen('php://temp', 'r+');
			fwrite($fp, $csv);
			rewind($fp);
			$rows = [];
			while (false !== ($row = fgetcsv($fp, 0, ',', '"', ''))) {
				$rows[] = $row;
			}
			fclose($fp);
			return $rows;
		};

		echo json_encode([
			'lineTransfer' => $lineTransfer,
			'lineWorkspace' => $lineWorkspace,
			'parsedLine' => $parseCsv($lineTransfer)[0],
			'dbRows' => $parseCsv($dbCsv['content']),
			'wsRows' => $parseCsv($wsCsv),
			'dbColumnsMeta' => $dbCsv['columns'],
		], JSON_UNESCAPED_UNICODE);
		`,
		[transferPhp, workspaceExportPhp],
		{ cells }
	);

	// Standalone workspace-export.php (without transfer.php loaded) must match identically.
	const standalone = runPhp(
		`
		define('ABSPATH', dirname($files[0]) . '/');
		require $files[0];
		$line = wp_mem_workspace_export_csv_line($payload['cells']);
		echo json_encode(['line' => $line], JSON_UNESCAPED_UNICODE);
		`,
		[workspaceExportPhp],
		{ cells }
	);

	assert.equal(shared.lineTransfer, shared.lineWorkspace, 'Shared formatter and workspace wrapper must match');
	assert.equal(standalone.line, shared.lineTransfer, 'Standalone workspace-export fallback must match shared formatter');

	const expectedParsed = [
		"'=1+1",
		'\'=HYPERLINK("http://example.test","click")',
		"'=cmd|'/c calc'!A1",
		"'+1+1",
		"'-1+1",
		"'@SUM(1+1)",
		"'  =1+1",
		"'\t=1+1",
		"'\tplain",
		"'\r=1+1",
		"'\n=1+1",
		"'\uFEFF=1+1",
		"'\u00A0=1+1",
		"'  -1+1",
		'-42',
		'-42',
		'-3.14',
		'0',
		'true',
		'false',
		'',
		'',
		'Normal text',
		'2 + 2 = 4',
		'user@example.test',
		'foo-bar',
		'Line 1\nLine 2',
	];
	assert.deepStrictEqual(shared.parsedLine, expectedParsed);

	// Header row and data row neutralization in both database CSV and workspace records.csv.
	assert.deepStrictEqual(shared.dbColumnsMeta, ['+Title', '=FormulaHeader', 'Delta', 'Owner', 'Tags', 'Related']);
	const expectedDbRows = [
		["'+Title", "'=FormulaHeader", 'Delta', 'Owner', 'Tags', 'Related'],
		[
			"'=1+1",
			'\'=HYPERLINK("http://example.test","click")',
			'-12.5',
			"'-Owner",
			"'+urgent, api",
			"'@Target (#99)",
		],
	];
	assert.deepStrictEqual(shared.dbRows, expectedDbRows);
	assert.deepStrictEqual(shared.wsRows, expectedDbRows);
});

test('#559 refuses to stage workspace exports inside ABSPATH, WP_CONTENT_DIR, uploads, DOCUMENT_ROOT, or symlinks into webroot', () => {
	const sandbox = mkdtempSync(join(tmpdir(), 'wpmem-559-'));
	const webroot = join(sandbox, 'webroot');
	const wpContent = join(webroot, 'wp-content');
	const uploads = join(wpContent, 'uploads');
	const customContent = join(sandbox, 'custom-content');
	const docRoot = join(sandbox, 'docroot');
	const docRootSub = join(docRoot, 'sub');
	const outsideOk = join(sandbox, 'webroot-tmp');
	const linkToContent = join(sandbox, 'link-to-wp-content');

	mkdirSync(uploads, { recursive: true });
	mkdirSync(customContent, { recursive: true });
	mkdirSync(docRootSub, { recursive: true });
	mkdirSync(outsideOk, { recursive: true });
	symlinkSync(wpContent, linkToContent);

	try {
		const res = runPhp(
			`
			[$webroot, $wpContent, $uploads, $customContent, $docRoot, $docRootSub, $outsideOk, $linkToContent] = $args;
			define('ABSPATH', $webroot . '/');
			define('WP_CONTENT_DIR', $customContent);
			$_SERVER['DOCUMENT_ROOT'] = $docRoot;
			function wp_unslash($value) { return $value; }
			function sanitize_text_field($value) { return trim((string) $value); }

			class WP_Error {
				public $code; public $message; public $data;
				public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
				public function get_error_code() { return $this->code; }
				public function get_error_message() { return $this->message; }
				public function get_error_data() { return $this->data; }
			}
			function is_wp_error($v) { return $v instanceof WP_Error; }
			function __($s) { return $s; }
			function get_current_blog_id() { return 1; }
			function wp_get_upload_dir() { return ['basedir' => $GLOBALS['test_uploads']]; }
			function get_temp_dir() { return $GLOBALS['test_temp_dir']; }

			$GLOBALS['test_uploads'] = $uploads;
			$GLOBALS['test_temp_dir'] = $wpContent . '/';

			require $files[0];

			$errInfo = static function ($val) {
				if (!is_wp_error($val)) {
					return ['ok' => true, 'dir' => $val];
				}
				return [
					'ok' => false,
					'code' => $val->get_error_code(),
					'message' => $val->get_error_message(),
					'status' => $val->get_error_data()['status'] ?? null,
				];
			};

			// 1. Default get_temp_dir() falling back to wp-content/ inside ABSPATH must fail closed without creating any directory.
			$fallbackWpContent = $errInfo(wp_mem_workspace_export_temp_dir());
			// 2. ABSPATH directly.
			$directAbspath = $errInfo(wp_mem_workspace_export_temp_dir($webroot));
			// 3. Separate WP_CONTENT_DIR outside ABSPATH.
			$separateContent = $errInfo(wp_mem_workspace_export_temp_dir($customContent));
			// 4. Uploads dir.
			$insideUploads = $errInfo(wp_mem_workspace_export_temp_dir($uploads));
			// 5. DOCUMENT_ROOT subdirectory.
			$insideDocRoot = $errInfo(wp_mem_workspace_export_temp_dir($docRootSub));
			// 6. Symlink outside webroot pointing into wp-content/.
			$symlinkIntoWebroot = $errInfo(wp_mem_workspace_export_temp_dir($linkToContent));
			// 7. Traversal path containing ..
			$traversal = $errInfo(wp_mem_workspace_export_temp_dir($outsideOk . '/../webroot/wp-content'));
			// 8. Relative path.
			$relative = $errInfo(wp_mem_workspace_export_temp_dir('wp-content'));
			// 9. load_staged and cleanup_stale also refuse webroot staging dirs.
			$expId = 'exp_' . str_repeat('a', 32);
			$loadWebroot = $errInfo(wp_mem_workspace_export_load_staged($expId, 1, $wpContent));
			$cleanupWebroot = wp_mem_workspace_export_cleanup_stale(0, $wpContent);
			// 10. Outside-webroot sibling dir (shared prefix "webroot-tmp" vs "webroot") succeeds with 0700.
			$outsideResult = $errInfo(wp_mem_workspace_export_temp_dir($outsideOk));

			echo json_encode([
				'fallbackWpContent' => $fallbackWpContent,
				'directAbspath' => $directAbspath,
				'separateContent' => $separateContent,
				'insideUploads' => $insideUploads,
				'insideDocRoot' => $insideDocRoot,
				'symlinkIntoWebroot' => $symlinkIntoWebroot,
				'traversal' => $traversal,
				'relative' => $relative,
				'loadWebroot' => $loadWebroot,
				'cleanupWebroot' => $cleanupWebroot,
				'outsideResult' => $outsideResult,
			]);
			`,
			[workspaceExportPhp],
			{},
			[webroot, wpContent, uploads, customContent, docRoot, docRootSub, outsideOk, linkToContent]
		);

		for (const key of [
			'fallbackWpContent',
			'directAbspath',
			'separateContent',
			'insideUploads',
			'insideDocRoot',
			'symlinkIntoWebroot',
			'traversal',
			'relative',
			'loadWebroot',
		]) {
			assert.equal(res[key].ok, false, `${key} must be rejected`);
			assert.equal(res[key].code, 'wp_mem_export_temp_public', `${key} must return wp_mem_export_temp_public`);
			assert.equal(res[key].status, 500, `${key} must return HTTP 500`);
			assert.ok(!res[key].message.includes(sandbox), `${key} error message must not leak server filesystem paths`);
		}

		assert.equal(res.cleanupWebroot, 0);

		// Confirm NO wp-mem-exports-* directory was created inside any webroot directory.
		for (const dir of [webroot, wpContent, uploads, customContent, docRootSub]) {
			const entries = readdirSync(dir).filter((name) => name.startsWith('wp-mem-exports-'));
			assert.deepStrictEqual(entries, [], `Must not create export directory inside ${dir}`);
		}

		// Confirm valid outside-webroot sibling directory succeeds with 0700 permissions.
		assert.equal(res.outsideResult.ok, true);
		assert.ok(existsSync(res.outsideResult.dir));
		assert.equal(statSync(res.outsideResult.dir).mode & 0o777, 0o700);
	} finally {
		rmSync(sandbox, { recursive: true, force: true });
	}
});

test('#559 enforces webroot refusal, filter overrides, and symlink rejection when media helpers are loaded', () => {
	const sandbox = mkdtempSync(join(tmpdir(), 'wpmem-559-media-'));
	const webroot = join(sandbox, 'webroot');
	const wpContent = join(webroot, 'wp-content');
	const outsideOk = join(sandbox, 'outside-tmp');
	const symlinkTarget = join(sandbox, 'symlink-target');

	mkdirSync(wpContent, { recursive: true });
	mkdirSync(outsideOk, { recursive: true });
	mkdirSync(symlinkTarget, { recursive: true });

	try {
		const res = runPhp(
			`
			[$webroot, $wpContent, $outsideOk, $symlinkTarget] = $args;
			define('ABSPATH', $webroot . '/');
			define('WP_CONTENT_DIR', $wpContent);

			class WP_Error {
				public $code; public $message; public $data;
				public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
				public function get_error_code() { return $this->code; }
				public function get_error_data() { return $this->data; }
			}
			$GLOBALS['test_filters'] = [];
			function is_wp_error($v) { return $v instanceof WP_Error; }
			function __($s) { return $s; }
			function add_action() {}
			function add_filter($tag, $fn) { $GLOBALS['test_filters'][$tag][] = $fn; }
			function apply_filters($tag, $value) {
				foreach ($GLOBALS['test_filters'][$tag] ?? [] as $fn) {
					$value = $fn($value);
				}
				return $value;
			}
			function get_current_blog_id() { return 1; }
			function get_temp_dir() { return $GLOBALS['test_temp_dir']; }
			function wp_get_upload_dir() { return ['basedir' => $GLOBALS['test_wp_content'] . '/uploads']; }

			$GLOBALS['test_wp_content'] = $wpContent;
			$GLOBALS['test_temp_dir'] = $outsideOk . '/';

			require $files[0]; // media.php
			require $files[1]; // workspace-export.php

			$errCode = static fn($v) => is_wp_error($v) ? $v->get_error_code() : null;

			// 1. Relative path still rejected even when wp_mem_media_is_outside_webroot() is loaded.
			$relativeCode = $errCode(wp_mem_workspace_export_temp_dir('wp-content'));

			// 2. Filter redirecting base into wp-content/ is refused before mkdir.
			add_filter('wp_mem_workspace_export_temp_base', static fn() => $wpContent);
			$filteredWebrootCode = $errCode(wp_mem_workspace_export_temp_dir());
			$GLOBALS['test_filters'] = [];

			// 3. Explicit symlink at the resolved export directory returns wp_mem_export_temp_unsafe.
			$siteHash = substr(hash('sha256', ABSPATH . '|1'), 0, 16);
			$linkDir = $outsideOk . '/wp-mem-exports-' . $siteHash;
			symlink($symlinkTarget, $linkDir);
			$symlinkDirCode = $errCode(wp_mem_workspace_export_temp_dir($outsideOk));

			echo json_encode([
				'relativeCode' => $relativeCode,
				'filteredWebrootCode' => $filteredWebrootCode,
				'symlinkDirCode' => $symlinkDirCode,
			]);
			`,
			[mediaPhp, workspaceExportPhp],
			{},
			[webroot, wpContent, outsideOk, symlinkTarget]
		);

		assert.equal(res.relativeCode, 'wp_mem_export_temp_public');
		assert.equal(res.filteredWebrootCode, 'wp_mem_export_temp_public');
		assert.equal(res.symlinkDirCode, 'wp_mem_export_temp_unsafe');
		assert.deepStrictEqual(
			readdirSync(wpContent).filter((name) => name.startsWith('wp-mem-exports-')),
			[]
		);
	} finally {
		rmSync(sandbox, { recursive: true, force: true });
	}
});

test('#559 purges stranded legacy webroot archives on cleanup and delete_files without following symlinks or deleting unrelated files', () => {
	const sandbox = mkdtempSync(join(tmpdir(), 'wpmem-559-legacy-'));
	const webroot = join(sandbox, 'webroot');
	const wpContent = join(webroot, 'wp-content');
	const outsideOk = join(sandbox, 'outside-tmp');
	const victimFile = join(sandbox, 'outside-victim.txt');

	mkdirSync(wpContent, { recursive: true });
	mkdirSync(outsideOk, { recursive: true });
	writeFileSync(victimFile, 'must-survive');

	try {
		const res = runPhp(
			`
			[$webroot, $wpContent, $outsideOk, $victimFile] = $args;
			define('ABSPATH', $webroot . '/');
			define('WP_CONTENT_DIR', $wpContent);

			class WP_Error {
				public $code; public $message; public $data;
				public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
				public function get_error_code() { return $this->code; }
				public function get_error_data() { return $this->data; }
			}
			function is_wp_error($v) { return $v instanceof WP_Error; }
			function __($s) { return $s; }
			function get_current_blog_id() { return 1; }
			function get_temp_dir() { return $GLOBALS['test_temp_dir']; }

			$GLOBALS['test_temp_dir'] = $wpContent . '/';
			require $files[0];

			$legacyDir = $wpContent . '/' . wp_mem_workspace_export_dir_name();
			mkdir($legacyDir, 0700, true);

			// 1. delete_files() removes a specific stranded export even when temp_dir() refuses webroot.
			$id1 = 'exp_' . str_repeat('1', 32);
			file_put_contents($legacyDir . '/' . $id1 . '.zip', 'PK-legacy-1');
			file_put_contents($legacyDir . '/' . $id1 . '.json', '{"ownerUserId":1}');
			$deletedSpecific = wp_mem_workspace_export_delete_files($id1, $wpContent);
			$dirRemovedAfterDelete = !is_dir($legacyDir);

			// 2. cleanup_stale() purges stranded webroot files even after WP_TEMP_DIR moves outside webroot
			//    and even with a large TTL, while keeping fresh outside-webroot files and skipping symlinks/unrelated files.
			mkdir($legacyDir, 0700, true);
			$id2 = 'exp_' . str_repeat('2', 32);
			$id3 = 'exp_' . str_repeat('3', 32);
			$idLink = 'exp_' . str_repeat('4', 32);
			file_put_contents($legacyDir . '/' . $id2 . '.zip', 'PK-legacy-2');
			file_put_contents($legacyDir . '/' . $id2 . '.json', '{"ownerUserId":1}');
			file_put_contents($legacyDir . '/' . $id3 . '.zip.part', 'partial');
			symlink($victimFile, $legacyDir . '/' . $idLink . '.zip');
			file_put_contents($legacyDir . '/keep-unrelated.txt', 'keep');

			$GLOBALS['test_temp_dir'] = $outsideOk . '/';
			$safeDir = wp_mem_workspace_export_temp_dir();
			$freshId = 'exp_' . str_repeat('5', 32);
			file_put_contents($safeDir . '/' . $freshId . '.zip', 'PK-fresh');

			$removedCount = wp_mem_workspace_export_cleanup_stale(900);

			echo json_encode([
				'deletedSpecific' => $deletedSpecific,
				'dirRemovedAfterDelete' => $dirRemovedAfterDelete,
				'removedCount' => $removedCount,
				'legacyZipGone' => !file_exists($legacyDir . '/' . $id2 . '.zip'),
				'legacyJsonGone' => !file_exists($legacyDir . '/' . $id2 . '.json'),
				'legacyPartGone' => !file_exists($legacyDir . '/' . $id3 . '.zip.part'),
				'unrelatedKept' => file_exists($legacyDir . '/keep-unrelated.txt'),
				'symlinkNotUnlinkedTarget' => file_exists($victimFile),
				'freshSafeKept' => file_exists($safeDir . '/' . $freshId . '.zip'),
			]);
			`,
			[workspaceExportPhp],
			{},
			[webroot, wpContent, outsideOk, victimFile]
		);

		assert.equal(res.deletedSpecific, true);
		assert.equal(res.dirRemovedAfterDelete, true);
		assert.equal(res.removedCount, 3);
		assert.equal(res.legacyZipGone, true);
		assert.equal(res.legacyJsonGone, true);
		assert.equal(res.legacyPartGone, true);
		assert.equal(res.unrelatedKept, true);
		assert.equal(res.symlinkNotUnlinkedTarget, true);
		assert.equal(res.freshSafeKept, true);
	} finally {
		rmSync(sandbox, { recursive: true, force: true });
	}
});
