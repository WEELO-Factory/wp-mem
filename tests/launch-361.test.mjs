import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { chmodSync, mkdirSync, mkdtempSync, readdirSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { summarizeExportResult } from '../src/admin/workspace-export.mjs';

const phpModule = fileURLToPath(new URL('../includes/workspace-export.php', import.meta.url));
const transferPhp = fileURLToPath(new URL('../includes/transfer.php', import.meta.url));

function runPhp(snippet, args = []) {
	const wrapper = `
		define('ABSPATH', dirname($argv[1]) . '/');
		$GLOBALS['wp_mem_test_args'] = array_slice($argv, 2);
		require $argv[1];
		${snippet}
	`;
	const out = execFileSync('php', ['-r', wrapper, phpModule, ...args.map(String)], {
		encoding: 'utf8',
	});
	return JSON.parse(out);
}

test('#361 enumerates items across multiple pages beyond a single batch without dropping or duplicating entries', () => {
	const result = runPhp(`
		$source = range(1, 10);
		$calls = 0;
		$all = wp_mem_workspace_export_paginate(function ($page, $per) use ($source, &$calls) {
			++$calls;
			return array_slice($source, ($page - 1) * $per, $per);
		}, 3);
		echo json_encode(['calls' => $calls, 'all' => $all]);
	`);
	assert.equal(result.calls, 4);
	assert.deepEqual(result.all, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
});

test('#361 preserves Unicode names, sanitizes unsafe characters, and disambiguates duplicate or case-colliding paths deterministically', () => {
	const result = runPhp(`
		$used = [];
		$out = [
			'unicode'    => wp_mem_workspace_export_sanitize_segment('日本語 ノート — Café Résumé', 'fallback'),
			'unsafe'     => wp_mem_workspace_export_sanitize_segment('../secret/a:b*c?"<>|', 'fallback'),
			'reserved'   => wp_mem_workspace_export_sanitize_segment('CON', 'page-9'),
			'dup1'       => wp_mem_workspace_export_unique_path('attachments', 'diagram', '.png', 101, $used),
			'dup2'       => wp_mem_workspace_export_unique_path('attachments', 'diagram', '.png', 102, $used),
			'caseDup'    => wp_mem_workspace_export_unique_path('attachments', 'DIAGRAM', '.png', 103, $used),
			'literalDup' => wp_mem_workspace_export_unique_path('attachments', 'diagram-102', '.png', 104, $used),
		];
		echo json_encode($out, JSON_UNESCAPED_UNICODE);
	`);
	assert.equal(result.unicode, '日本語 ノート — Café Résumé');
	assert.ok(!result.unsafe.includes('..') && !result.unsafe.includes('/') && !result.unsafe.includes(':'));
	assert.equal(result.reserved, 'page-9');
	assert.equal(result.dup1, 'attachments/diagram.png');
	assert.equal(result.dup2, 'attachments/diagram-102.png');
	assert.equal(result.caseDup, 'attachments/DIAGRAM-103.png');
	assert.equal(result.literalDup, 'attachments/diagram-102-104.png');
});

test('#361 computes stable relative paths and rewrites shared attachments, resized images, and internal links for offline use', () => {
	const result = runPhp(`
		$html = '<p>See <a href="https://example.test/handbook/spec/">Spec</a> and <a href="https://example.test/#/database/50">Tasks</a>.</p>'
			. '<figure><img class="wp-image-77" src="https://example.test/wp-content/uploads/2026/12/diagram-300x200.png" srcset="https://example.test/wp-content/uploads/2026/12/diagram-300x200.png 300w" alt="Diagram"/></figure>';
		$rewritten = wp_mem_workspace_export_rewrite_html_links(
			$html,
			'pages/Engineering Handbook/Nested Note.html',
			[
				'https://example.test/handbook/spec/' => 'pages/Engineering Handbook/Architecture Spec.html',
				'https://example.test/wp-content/uploads/2026/12/diagram.png' => 'attachments/diagram.png',
			],
			[77 => 'attachments/diagram.png'],
			[12 => 'pages/Engineering Handbook/Architecture Spec.html'],
			[50 => 'databases/Tasks/records.csv']
		);
		$rel = wp_mem_workspace_export_relative_path('pages/Engineering Handbook/Nested Note.html', 'attachments/日本語 図.png');
		$encoded = wp_mem_workspace_export_encode_href($rel);
		echo json_encode(['html' => $rewritten, 'rel' => $rel, 'encoded' => $encoded], JSON_UNESCAPED_UNICODE);
	`);
	assert.equal(result.rel, '../../attachments/日本語 図.png');
	assert.ok(result.encoded.startsWith('../../attachments/'));
	assert.ok(!result.encoded.includes(' '));
	assert.ok(result.html.includes('href="Architecture%20Spec.html"'));
	assert.ok(result.html.includes('href="../../databases/Tasks/records.csv"'));
	assert.ok(result.html.includes('src="../../attachments/diagram.png"'));
	assert.ok(!result.html.includes('srcset='));
});

test('#361 formats typed database rows and escapes RFC 4180 CSV cells without leaking person emails', () => {
	const result = runPhp(`
		$schema = [
			['id' => 'notes', 'name' => 'Notes', 'type' => 'text'],
			['id' => 'points', 'name' => 'Points', 'type' => 'number'],
			['id' => 'done', 'name' => 'Done', 'type' => 'boolean'],
			['id' => 'tags', 'name' => 'Tags', 'type' => 'tags'],
			['id' => 'owner', 'name' => 'Owner', 'type' => 'person'],
			['id' => 'project', 'name' => 'Project', 'type' => 'relation'],
		];
		$records = [
			[
				'title' => 'Ship "Q4", Offline Export',
				'fields' => [
					'notes' => "Line 1\\nLine 2, \\"quoted\\"",
					'points' => 8,
					'done' => true,
					'tags' => ['launch', 'portability'],
					'owner' => 7,
					'project' => [91, 92],
				],
				'resolvedRelations' => [
					'project' => [
						['id' => 91, 'title' => 'Core Launch'],
						['id' => 92, 'title' => 'Data Exit'],
					],
				],
			],
		];
		$csv = wp_mem_workspace_export_build_database_csv('Task', $schema, $records, fn($id) => 7 === $id ? 'Ada Lovelace' : '');
		echo json_encode(['csv' => $csv]);
	`);
	const csv = result.csv;
	assert.ok(csv.startsWith('Task,Notes,Points,Done,Tags,Owner,Project\n'));
	assert.ok(csv.includes('"Ship ""Q4"", Offline Export"'));
	assert.ok(csv.includes('"Line 1\nLine 2, ""quoted"""'));
	assert.ok(csv.includes(',8,true,"launch, portability",Ada Lovelace,Core Launch (#91); Data Exit (#92)'));
});

test('#361 strips credentials, tokens, and sharing secrets from metadata while keeping allowed workspace metadata and enforcing owner caps', () => {
	const result = runPhp(`
		function is_user_logged_in() { return true; }
		function current_user_can($cap) { return 'export' === $cap; } // missing manage_options
		function user_can($uid, $cap) {
			if (1 === $uid) return in_array($cap, ['export', 'manage_options'], true);
			return 'edit_pages' === $cap;
		}
		$filtered = wp_mem_workspace_export_filter_metadata([
			'_wp_mem_explicit_public' => '1',
			'_wp_mem_title_column' => 'Task',
			'_wp_mem_sharing_links' => [['tokenHash' => 'abc123']],
			'_wp_mem_sharing_invites' => [['token' => 'raw-invite']],
			'_wp_mem_sharing_grants' => [['userId' => 2]],
			'_edit_lock' => '12345:1',
			'api_key' => 'sk-secret',
			'webhook_secret' => 'whsec_123',
			'unrelated_plugin_meta' => 'ignore-me',
		]);
		echo json_encode([
			'filtered' => $filtered,
			'partialCapAllowed' => wp_mem_workspace_export_can_export(0),
			'ownerAllowed' => wp_mem_workspace_export_can_export(1),
			'memberAllowed' => wp_mem_workspace_export_can_export(2),
			'secretChecks' => [
				'token' => wp_mem_workspace_export_is_secret_key('oauth_access_token'),
				'pass' => wp_mem_workspace_export_is_secret_key('post_password'),
				'safe' => wp_mem_workspace_export_is_secret_key('_wp_mem_title_column'),
			],
		]);
	`);
	assert.deepEqual(result.filtered, {
		_wp_mem_explicit_public: '1',
		_wp_mem_title_column: 'Task',
	});
	assert.equal(result.partialCapAllowed, false);
	assert.equal(result.ownerAllowed, true);
	assert.equal(result.memberAllowed, false);
	assert.deepEqual(result.secretChecks, { token: true, pass: true, safe: false });
});

test('#361 verifies attachment byte integrity and rejects missing, unreadable, and symlink-escaping files without leaking absolute paths', () => {
	const sandbox = mkdtempSync(join(tmpdir(), 'wpmem-361-att-'));
	const uploads = join(sandbox, 'uploads');
	const outside = join(sandbox, 'outside.txt');
	mkdirSync(join(uploads, '2026/12'), { recursive: true });

	const goodFile = join(uploads, '2026/12/good.bin');
	const goodBytes = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0x42, 0x99]);
	writeFileSync(goodFile, goodBytes);
	const expectedSha = createHash('sha256').update(goodBytes).digest('hex');

	const missingFile = join(uploads, '2026/12/missing.bin');
	writeFileSync(outside, 'secret-outside-uploads');
	const symlinkFile = join(uploads, '2026/12/escape.bin');
	symlinkSync(outside, symlinkFile);

	const unreadableFile = join(uploads, '2026/12/unreadable.bin');
	writeFileSync(unreadableFile, 'cannot-read');
	chmodSync(unreadableFile, 0o000);

	try {
		const res = runPhp(
			`
			$args = $GLOBALS['wp_mem_test_args'];
			$map = [
				10 => ['rel' => '2026/12/good.bin', 'disk' => $args[1]],
				11 => ['rel' => '2026/12/missing.bin', 'disk' => $args[2]],
				12 => ['rel' => '2026/12/escape.bin', 'disk' => $args[3]],
				13 => ['rel' => '2026/12/unreadable.bin', 'disk' => $args[4]],
			];
			function get_post_meta($id, $key, $single) {
				global $map;
				return '_wp_attached_file' === $key ? ($map[$id]['rel'] ?? '') : '';
			}
			function get_attached_file($id) {
				global $map;
				return $map[$id]['disk'] ?? '';
			}
			function wp_basename($p) { return basename($p); }
			echo json_encode([
				'good' => wp_mem_workspace_export_resolve_attachment_file(10, $args[0]),
				'missing' => wp_mem_workspace_export_resolve_attachment_file(11, $args[0]),
				'escape' => wp_mem_workspace_export_resolve_attachment_file(12, $args[0]),
				'unreadable' => wp_mem_workspace_export_resolve_attachment_file(13, $args[0]),
			]);
			`,
			[uploads, goodFile, missingFile, symlinkFile, unreadableFile]
		);

		assert.equal(res.good.ok, true);
		assert.equal(res.good.sizeBytes, goodBytes.length);
		assert.equal(res.good.sha256, expectedSha);

		assert.equal(res.missing.ok, false);
		assert.equal(res.missing.code, 'missing_attachment_file');
		assert.equal(res.missing.expectedPath, '2026/12/missing.bin');
		assert.ok(!res.missing.expectedPath.includes(sandbox));

		assert.equal(res.escape.ok, false);
		assert.equal(res.escape.code, 'unsafe_attachment_path');
		assert.ok(!res.escape.expectedPath.includes(sandbox));

		// On non-root POSIX runs chmod 0000 makes the file unreadable.
		if (process.getuid && process.getuid() !== 0) {
			assert.equal(res.unreadable.ok, false);
			assert.equal(res.unreadable.code, 'unreadable_attachment_file');
		}
	} finally {
		chmodSync(unreadableFile, 0o600);
		rmSync(sandbox, { recursive: true, force: true });
	}
});

test('#361 protects temp directory with 0700, enforces owner isolation, sweeps stale files, and cleans up after interrupted generation', () => {
	const tempBase = mkdtempSync(join(tmpdir(), 'wpmem-361-tmp-'));
	try {
		const res = runPhp(
			`
			class WP_Error {
				public $code; public $message; public $data;
				public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
				public function get_error_code() { return $this->code; }
			}
			function is_wp_error($v) { return $v instanceof WP_Error; }
			function __($s) { return $s; }
			$base = $GLOBALS['wp_mem_test_args'][0];
			$dir = wp_mem_workspace_export_temp_dir($base);

			// Simulate interrupted generation tracked temp file cleanup.
			$part = $dir . '/exp_' . str_repeat('a', 32) . '.zip.part';
			file_put_contents($part, 'partial-bytes');
			wp_mem_workspace_export_track_temp($part);
			wp_mem_workspace_export_shutdown_cleanup();
			$partExistsAfterShutdown = file_exists($part);

			// Create a staged export owned by user 1 and verify user 2 is denied.
			$expId = 'exp_' . str_repeat('b', 32);
			file_put_contents($dir . '/' . $expId . '.zip', 'PK-test');
			file_put_contents($dir . '/' . $expId . '.json', json_encode([
				'exportId' => $expId,
				'ownerUserId' => 1,
				'expiresAtUnix' => time() + 600,
			]));
			$ownerLoad = wp_mem_workspace_export_load_staged($expId, 1, $base);
			$otherLoad = wp_mem_workspace_export_load_staged($expId, 2, $base);

			// Sweep stale files with ttl=0 removes staged and leftover part files.
			$stalePart = $dir . '/exp_' . str_repeat('c', 32) . '.zip.part';
			file_put_contents($stalePart, 'stale-part');
			$removed = wp_mem_workspace_export_cleanup_stale(0, $base);

			echo json_encode([
				'dir' => $dir,
				'partExistsAfterShutdown' => $partExistsAfterShutdown,
				'ownerLoaded' => is_array($ownerLoad) && ($ownerLoad['exportId'] ?? '') === $expId,
				'otherCode' => is_wp_error($otherLoad) ? $otherLoad->get_error_code() : null,
				'removed' => $removed,
			]);
			`,
			[tempBase]
		);

		assert.equal(res.partExistsAfterShutdown, false);
		assert.equal(res.ownerLoaded, true);
		assert.equal(res.otherCode, 'wp_mem_forbidden');
		assert.equal(res.removed, 3);
		assert.equal(statSync(res.dir).mode & 0o777, 0o700);
		assert.deepEqual(readdirSync(res.dir), []);
	} finally {
		rmSync(tempBase, { recursive: true, force: true });
	}
});

test('#361 UI summary helper never marks an archive complete when missing files or limits are present', () => {
	const ok = summarizeExportResult({
		exportId: 'exp_' + '1'.repeat(32),
		filename: 'workspace-export-site-20261219.zip',
		sizeBytes: 4096,
		complete: true,
		status: 'complete',
		counts: { pages: 3, posts: 1, databases: 2, records: 5, attachments: 4 },
		missingFiles: [],
		warnings: [],
		limits: { reached: [], truncated: false },
	});
	assert.equal(ok.complete, true);
	assert.equal(ok.status, 'complete');
	assert.equal(ok.summaryLine, '3 pages · 1 post · 2 databases · 5 records · 4 attachments');

	const missing = summarizeExportResult({
		exportId: 'exp_' + '2'.repeat(32),
		filename: 'workspace-export-site-20261219-incomplete.zip',
		sizeBytes: 2048,
		complete: true,
		status: 'complete',
		counts: { pages: 1, posts: 0, databases: 0, records: 0, attachments: 0 },
		missingFiles: [{ attachmentId: 9, filename: 'lost.png', reason: 'Missing file' }],
		warnings: [{ code: 'missing_attachment_file', message: 'Missing lost.png' }],
		limits: { reached: [], truncated: false },
	});
	assert.equal(missing.complete, false, 'Even if a caller passed inconsistent complete=true, missingFiles forces incomplete!');
	assert.equal(missing.status, 'incomplete');

	const limited = summarizeExportResult({
		exportId: 'exp_' + '3'.repeat(32),
		filename: 'workspace-export-site-20261219-incomplete.zip',
		sizeBytes: 2048,
		complete: false,
		status: 'incomplete',
		counts: { pages: 1, posts: 0, databases: 0, records: 0, attachments: 0 },
		missingFiles: [],
		warnings: [],
		limits: { reached: ['maxArchiveBytes'], truncated: true },
	});
	assert.equal(limited.complete, false);
	assert.equal(limited.status, 'incomplete');
	assert.deepEqual(limited.limitsReached, ['maxArchiveBytes']);
});

test('#361 uses canonical unfiltered stored titles, tracks visibility as metadata, and resolves same-title collisions safely', () => {
	const result = runPhp(`
		$privatePost = (object) [
			'post_title'    => 'Q4 Board &amp; Ops Plan',
			'post_status'   => 'private',
			'post_password' => '',
			'post_type'     => 'page',
		];
		$literalPrivateTitle = (object) [
			'post_title'    => 'Private: Literal User Title',
			'post_status'   => 'private',
			'post_password' => '',
			'post_type'     => 'page',
		];
		$protectedPost = (object) [
			'post_title'    => 'Board Minutes',
			'post_status'   => 'publish',
			'post_password' => 'pw123',
			'post_type'     => 'page',
		];
		$blankPost = (object) [
			'post_title'    => '   ',
			'post_status'   => 'draft',
			'post_password' => '',
			'post_type'     => 'page',
		];
		$usedStems = [];
		$publicStem  = wp_mem_workspace_export_unique_stem('pages', wp_mem_workspace_export_sanitize_segment(wp_mem_workspace_export_canonical_title($privatePost), 'page-10'), 10, $usedStems);
		$privateStem = wp_mem_workspace_export_unique_stem('pages', wp_mem_workspace_export_sanitize_segment(wp_mem_workspace_export_canonical_title($privatePost), 'page-20'), 20, $usedStems);
		echo json_encode([
			'canonical'    => wp_mem_workspace_export_canonical_title($privatePost),
			'literal'      => wp_mem_workspace_export_canonical_title($literalPrivateTitle),
			'blank'        => wp_mem_workspace_export_canonical_title($blankPost, 'page-99'),
			'visPrivate'   => wp_mem_workspace_export_object_visibility('private', false, 'page'),
			'visPublic'    => wp_mem_workspace_export_object_visibility('publish', false, 'page'),
			'visProtected' => wp_mem_workspace_export_object_visibility('publish', true, 'page'),
			'visDraft'     => wp_mem_workspace_export_object_visibility('draft', false, 'page'),
			'visDb'        => wp_mem_workspace_export_object_visibility('publish', false, 'wp_mem_db'),
			'publicStem'   => $publicStem,
			'privateStem'  => $privateStem,
		], JSON_UNESCAPED_UNICODE);
	`);
	assert.equal(result.canonical, 'Q4 Board & Ops Plan');
	assert.equal(result.literal, 'Private: Literal User Title');
	assert.equal(result.blank, 'page-99');
	assert.equal(result.visPrivate, 'private');
	assert.equal(result.visPublic, 'public');
	assert.equal(result.visProtected, 'protected');
	assert.equal(result.visDraft, 'draft');
	assert.equal(result.visDb, 'workspace');
	assert.equal(result.publicStem, 'pages/Q4 Board & Ops Plan');
	assert.equal(result.privateStem, 'pages/Q4 Board & Ops Plan-20');
});

test('#361 guards the Notion ZIP importer against accidentally importing wp-mem portable exports or snapshots', () => {
	const sandbox = mkdtempSync(join(tmpdir(), 'wpmem-361-guard-'));
	try {
		const wrapper = `
			function current_user_can($cap) { return false; }
			function wp_kses_post($html) { return $html; }
			require dirname($argv[1], 2) . '/tests/support/core-serialize-block.php';
			define('ABSPATH', dirname($argv[1]) . '/');
			class WP_Error {
				public $code; public $message; public $data;
				public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
				public function get_error_code() { return $this->code; }
				public function get_error_message() { return $this->message; }
				public function get_error_data() { return $this->data; }
			}
			function is_wp_error($v) { return $v instanceof WP_Error; }
			function add_action() {}
			function __($s) { return $s; }
			function wp_basename($p) { return basename($p); }
			function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
			function wp_strip_all_tags($s) { return strip_tags((string) $s); }
			function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
			require $argv[1];

			$dir = $argv[2];
			$exportZip = $dir . '/portable-export.zip';
			$z1 = new ZipArchive();
			$z1->open($exportZip, ZipArchive::OVERWRITE | ZipArchive::CREATE);
			$z1->addFromString('manifest.json', json_encode(['format' => 'wp-mem-workspace-export', 'schemaVersion' => '1.0']));
			$z1->addFromString('pages/Handbook.md', "# Handbook\\n\\nHello\\n");
			$z1->addFromString('databases/Tasks/records.csv', "Title,Status\\nRow 1,Open\\n");
			$z1->addFromString('databases/Tasks/records/Row 1.md', "# Row 1\\n\\nRecord body\\n");
			$z1->close();

			$snapZip = $dir . '/snapshot.zip';
			$z2 = new ZipArchive();
			$z2->open($snapZip, ZipArchive::OVERWRITE | ZipArchive::CREATE);
			$z2->addFromString('manifest.json', json_encode(['format' => 'wp-mem-workspace-snapshot', 'schemaVersion' => 1]));
			$z2->addFromString('data/documents.json', '[]');
			$z2->close();

			$notionZip = $dir . '/notion.zip';
			$z3 = new ZipArchive();
			$z3->open($notionZip, ZipArchive::OVERWRITE | ZipArchive::CREATE);
			$z3->addFromString('Team Wiki 0123456789abcdef0123456789abcdef.md', "# Team Wiki\\n\\nWelcome\\n");
			$z3->close();

			$r1 = wp_mem_transfer_inspect_zip($exportZip, false);
			$r2 = wp_mem_transfer_inspect_zip($snapZip, false);
			$r3 = wp_mem_transfer_inspect_zip($notionZip, false);
			echo json_encode([
				'exportCode'    => is_wp_error($r1) ? $r1->get_error_code() : null,
				'exportMessage' => is_wp_error($r1) ? $r1->get_error_message() : null,
				'exportStatus'  => is_wp_error($r1) ? ($r1->get_error_data()['status'] ?? null) : null,
				'snapCode'      => is_wp_error($r2) ? $r2->get_error_code() : null,
				'snapMessage'   => is_wp_error($r2) ? $r2->get_error_message() : null,
				'notionPages'   => is_wp_error($r3) ? null : count($r3['pages']),
			]);
		`;
		const out = JSON.parse(execFileSync('php', ['-r', wrapper, transferPhp, sandbox], { encoding: 'utf8' }));
		assert.equal(out.exportCode, 'wp_mem_wrong_archive_format');
		assert.equal(out.exportStatus, 400);
		assert.match(out.exportMessage, /wp-mem-workspace-export/i);
		assert.match(out.exportMessage, /Backup & restore/i);
		assert.equal(out.snapCode, 'wp_mem_wrong_archive_format');
		assert.match(out.snapMessage, /wp-mem-workspace-snapshot/i);
		assert.equal(out.notionPages, 1);
	} finally {
		rmSync(sandbox, { recursive: true, force: true });
	}
});
