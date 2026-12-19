import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, unlinkSync } from 'node:fs';
import { basename, join } from 'node:path';
import { test, expect } from './fixtures.mjs';
import { PNG_BYTES } from './media.mjs';

// Distinct second valid 1x1 PNG so two same-named uploads can be verified byte-for-byte.
const PNG_BYTES_ALT = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
	'base64'
);

async function uploadMedia(page, { name, mimeType, buffer, parentId = 0 }) {
	return page.evaluate(
		async ({ fileName, type, bytes, post }) => {
			const form = new FormData();
			form.append('file', new File([new Uint8Array(bytes)], fileName, { type }));
			if (post > 0) form.append('post', String(post));
			return window.wp.apiFetch({
				path: '/wp/v2/media',
				method: 'POST',
				body: form,
			});
		},
		{ fileName: name, type: mimeType, bytes: Array.from(buffer), post: parentId }
	);
}

function inspectZip(zipPath) {
	const script = `
		$zip = new ZipArchive();
		if ($zip->open($argv[1]) !== true) {
			fwrite(STDERR, "Failed to open ZIP");
			exit(1);
		}
		$entries = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			$data = $zip->getFromIndex($i);
			$entries[$name] = [
				'size' => strlen($data),
				'sha256' => hash('sha256', $data),
				'text' => str_starts_with($name, 'attachments/') ? null : $data,
			];
		}
		$zip->close();
		echo json_encode($entries, JSON_UNESCAPED_UNICODE);
	`;
	return JSON.parse(execFileSync('php', ['-r', script, zipPath], { encoding: 'utf8' }));
}

function sha256(buf) {
	return createHash('sha256').update(buf).digest('hex');
}

test('#361 owner downloads a complete offline workspace archive with nested pages, private draft, related databases, and same-named uploads', async ({
	page,
	site,
}) => {
	await site.open(page);

	const parentId = await site.createPage(
		'Engineering Handbook',
		'<!-- wp:paragraph --><p>Top-level handbook page for offline exit.</p><!-- /wp:paragraph -->'
	);

	// Upload two distinct PNG files with the exact same filename "diagram.png".
	const upload1 = await uploadMedia(page, {
		name: 'diagram.png',
		mimeType: 'image/png',
		buffer: PNG_BYTES,
		parentId,
	});
	const upload2 = await uploadMedia(page, {
		name: 'diagram.png',
		mimeType: 'image/png',
		buffer: PNG_BYTES_ALT,
	});

	const childId = await site.createPage(
		'Architecture Spec',
		`<!-- wp:paragraph --><p>Nested architecture notes inside handbook.</p><!-- /wp:paragraph -->` +
			`<!-- wp:image {"id":${upload1.id}} --><figure class="wp-block-image"><img src="${upload1.source_url}" alt="Primary diagram" class="wp-image-${upload1.id}"/></figure><!-- /wp:image -->`,
		{ status: 'private', parent: parentId }
	);

	const draftId = await site.createPage(
		'Q4 Confidential Draft',
		`<!-- wp:paragraph --><p>Owner draft content for offline review.</p><!-- /wp:paragraph -->` +
			`<!-- wp:image {"id":${upload2.id}} --><figure class="wp-block-image"><img src="${upload2.source_url}" alt="Alternate diagram" class="wp-image-${upload2.id}"/></figure><!-- /wp:image -->`,
		{ status: 'draft' }
	);

	// Create two related databases and linked records.
	const projDb = await site.post('/wp-mem/v1/databases', { title: 'Projects 361' });
	const projDbId = projDb.database?.id ?? projDb.id;
	const taskDb = await site.post('/wp-mem/v1/databases', {
		title: 'Tasks 361',
		fields: [
			{ id: 'notes', name: 'Notes', type: 'text' },
			{ id: 'points', name: 'Points', type: 'number' },
			{ id: 'done', name: 'Done', type: 'boolean' },
			{ id: 'project', name: 'Project', type: 'relation', targetDb: projDbId },
		],
	});
	const taskDbId = taskDb.database?.id ?? taskDb.id;

	const projRec = await site.post(`/wp-mem/v1/databases/${projDbId}/records`, {
		title: 'Offline Exit Initiative',
	});
	const projRecId = projRec.record?.id ?? projRec.id;

	const taskRec = await site.post(`/wp-mem/v1/databases/${taskDbId}/records`, {
		title: 'Verify "ZIP", offline',
		fields: {
			notes: 'Check manifest, hierarchy, and media bytes',
			points: 8,
			done: true,
			project: [projRecId],
		},
	});
	const taskRecId = taskRec.record?.id ?? taskRec.id;

	// Trigger portable export through the workspace sidebar UI.
	const exportBtn = page.locator('#wm-sidebar button[data-wm-action="workspace-export"]');
	await expect(exportBtn).toBeVisible();
	await exportBtn.click();

	const dialog = page.getByRole('dialog', { name: 'Export workspace' });
	await expect(dialog).toBeVisible();
	await dialog.getByRole('button', { name: 'Generate export' }).click();

	await expect(dialog.getByText(/Complete portable workspace archive ready/i)).toBeVisible();
	await expect(dialog.locator('[data-wm-export-summary="complete"]')).toBeVisible();

	const [download] = await Promise.all([
		page.waitForEvent('download'),
		dialog.getByRole('button', { name: 'Download archive' }).click(),
	]);

	const filename = download.suggestedFilename();
	expect(filename).toMatch(/^workspace-export-.*\.zip$/);
	expect(filename).not.toContain('-incomplete');

	const zipPath = await download.path();
	expect(zipPath).toBeTruthy();

	const entries = inspectZip(zipPath);
	expect(entries['manifest.json']).toBeTruthy();
	expect(entries['index.html']).toBeTruthy();
	expect(entries['index.html'].text).toContain('Engineering Handbook');
	expect(entries['index.html'].text).not.toContain('Incomplete archive');

	const manifest = JSON.parse(entries['manifest.json'].text);
	expect(manifest.complete).toBe(true);
	expect(manifest.status).toBe('complete');
	expect(manifest.counts.databases).toBeGreaterThanOrEqual(2);
	expect(manifest.counts.records).toBeGreaterThanOrEqual(2);
	expect(manifest.counts.attachments).toBeGreaterThanOrEqual(2);
	expect(manifest.counts.missingFiles).toBe(0);

	// Verify nested private child page & private draft match fixtures and use relative local links.
	const childPage = manifest.pages.find((p) => p.id === childId);
	const draftPage = manifest.pages.find((p) => p.id === draftId);
	expect(childPage).toBeTruthy();
	expect(childPage.parentId).toBe(parentId);
	expect(childPage.status).toBe('private');
	expect(childPage.paths.markdown).toContain('Engineering Handbook/');
	expect(entries[childPage.paths.markdown].text).toContain('Nested architecture notes inside handbook.');
	expect(entries[childPage.paths.markdown].text).toContain('../../attachments/');

	expect(draftPage).toBeTruthy();
	expect(draftPage.status).toBe('draft');
	expect(entries[draftPage.paths.markdown].text).toContain('Owner draft content for offline review.');

	// Verify related records and database files.
	const exportedTasksDb = manifest.databases.find((d) => d.id === taskDbId);
	expect(exportedTasksDb).toBeTruthy();
	expect(entries[exportedTasksDb.paths.csv].text).toContain('"Verify ""ZIP"", offline"');
	expect(entries[exportedTasksDb.paths.csv].text).toContain(`Offline Exit Initiative (#${projRecId})`);
	const exportedTaskRecords = JSON.parse(entries[exportedTasksDb.paths.records].text);
	const matchedTask = exportedTaskRecords.find((r) => r.id === taskRecId);
	expect(matchedTask.resolvedRelations.project[0].id).toBe(projRecId);
	expect(matchedTask.resolvedRelations.project[0].htmlPath).toBeTruthy();

	// Verify both same-named uploads exist at distinct archive paths with exact original bytes.
	const att1 = manifest.attachments.find((a) => a.id === upload1.id);
	const att2 = manifest.attachments.find((a) => a.id === upload2.id);
	expect(att1).toBeTruthy();
	expect(att2).toBeTruthy();
	expect(att1.archivePath).not.toBe(att2.archivePath);
	expect(entries[att1.archivePath].sha256).toBe(sha256(PNG_BYTES));
	expect(entries[att2.archivePath].sha256).toBe(sha256(PNG_BYTES_ALT));
});

test('#361 non-owner member cannot see export controls, initiate an export, or retrieve an owner export', async ({
	site,
}) => {
	// Owner creates a staged export.
	const created = await site.post('/wp-mem/v1/workspace-export', {
		includeDrafts: true,
		includePrivate: true,
	});
	const exportId = created.exportId;
	expect(exportId).toMatch(/^exp_[a-f0-9]{32}$/);

	try {
		for (const memberRole of ['editor', 'reader']) {
			const memberPage = await site.login(memberRole);
			await site.open(memberPage);
			await expect(memberPage.locator('#wm-sidebar button[data-wm-action="workspace-export"]')).toHaveCount(0);

			const statuses = await memberPage.evaluate(async (id) => {
				const nonce = window.wpMemConfig?.nonce || '';
				const req = async (method, route) => {
					const url = '/index.php?rest_route=' + encodeURIComponent('/wp-mem/v1' + route);
					const res = await fetch(url, {
						method,
						credentials: 'same-origin',
						headers: {
							'X-WP-Nonce': nonce,
							...(method === 'POST' ? { 'Content-Type': 'application/json' } : {}),
						},
						...(method === 'POST' ? { body: JSON.stringify({}) } : {}),
					});
					return res.status;
				};
				return {
					create: await req('POST', '/workspace-export'),
					get: await req('GET', '/workspace-export/' + id),
					download: await req('GET', '/workspace-export/' + id + '/download'),
					remove: await req('DELETE', '/workspace-export/' + id),
				};
			}, exportId);

			expect(statuses.create, `${memberRole} POST create`).toBe(403);
			expect(statuses.get, `${memberRole} GET metadata`).toBe(403);
			expect(statuses.download, `${memberRole} GET download`).toBe(403);
			expect(statuses.remove, `${memberRole} DELETE`).toBe(403);
		}
	} finally {
		await site.api('DELETE', `/wp-mem/v1/workspace-export/${exportId}`);
	}
});

test('#361 missing attachment file produces an explicitly incomplete archive warning in UI and unpacked manifest', async ({
	page,
	site,
	server,
}) => {
	await site.open(page);

	const pageId = await site.createPage(
		'Asset Integrity Page',
		'<!-- wp:paragraph --><p>Page with an asset that goes missing on disk.</p><!-- /wp:paragraph -->'
	);
	const media = await uploadMedia(page, {
		name: 'missing-asset.png',
		mimeType: 'image/png',
		buffer: PNG_BYTES,
		parentId: pageId,
	});

	// Delete the uploaded file inside this test's isolated disposable uploads directory.
	const relFile = media.media_details?.file;
	expect(relFile).toBeTruthy();
	const diskPath = join(
		process.env.WP_MEM_E2E_ROOT,
		'wordpress/wp-content/uploads',
		basename(server.state),
		relFile
	);
	expect(existsSync(diskPath)).toBe(true);
	unlinkSync(diskPath);

	await page.locator('#wm-sidebar button[data-wm-action="workspace-export"]').click();
	const dialog = page.getByRole('dialog', { name: 'Export workspace' });
	await expect(dialog).toBeVisible();
	await dialog.getByRole('button', { name: 'Generate export' }).click();

	await expect(dialog.getByText(/Incomplete archive — do not treat as a complete export/i)).toBeVisible();
	await expect(dialog.locator('[data-wm-export-summary="incomplete"]')).toBeVisible();
	await expect(dialog.getByText(/missing-asset\.png: Attachment file is missing/i)).toBeVisible();

	const [download] = await Promise.all([
		page.waitForEvent('download'),
		dialog.getByRole('button', { name: 'Download incomplete archive' }).click(),
	]);

	expect(download.suggestedFilename()).toMatch(/-incomplete\.zip$/);
	const zipPath = await download.path();
	const entries = inspectZip(zipPath);
	const manifest = JSON.parse(entries['manifest.json'].text);
	expect(manifest.complete).toBe(false);
	expect(manifest.status).toBe('incomplete');
	expect(manifest.counts.missingFiles).toBe(1);
	expect(manifest.missingFiles[0].attachmentId).toBe(media.id);
	expect(manifest.missingFiles[0].expectedPath).not.toContain(process.env.WP_MEM_E2E_ROOT);
	expect(entries['index.html'].text).toContain('Incomplete archive');
});
