import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { test, expect, openAccountMenu } from './fixtures.mjs';

async function captureDownload(page, trigger) {
	const [download] = await Promise.all([page.waitForEvent('download'), trigger()]);
	const filePath = await download.path();
	return {
		filename: download.suggestedFilename(),
		path: filePath,
		content: readFileSync(filePath, 'utf8'),
	};
}

function parseCsvRfc4180(text) {
	const src = text.replace(/^\uFEFF/, '');
	const rows = [];
	let row = [];
	let field = '';
	let inQuotes = false;
	for (let i = 0; i < src.length; i++) {
		const ch = src[i];
		if (inQuotes) {
			if (ch === '"') {
				if (i + 1 < src.length && src[i + 1] === '"') {
					field += '"';
					i++;
				} else {
					inQuotes = false;
				}
			} else {
				field += ch;
			}
			continue;
		}
		if (ch === '"' && field === '') {
			inQuotes = true;
			continue;
		}
		if (ch === ',') {
			row.push(field);
			field = '';
			continue;
		}
		if (ch === '\r' || ch === '\n') {
			row.push(field);
			field = '';
			rows.push(row);
			row = [];
			if (ch === '\r' && i + 1 < src.length && src[i + 1] === '\n') i++;
			continue;
		}
		field += ch;
	}
	if (field !== '' || row.length > 0) {
		row.push(field);
		rows.push(row);
	}
	return rows.filter((r) => !(r.length === 1 && r[0] === ''));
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
			$entries[$name] = str_starts_with($name, 'attachments/') ? null : $data;
		}
		$zip->close();
		echo json_encode($entries, JSON_UNESCAPED_UNICODE);
	`;
	return JSON.parse(execFileSync('php', ['-r', script, zipPath], { encoding: 'utf8' }));
}

test('#74 neutralizes spreadsheet formula cells in database CSV export while keeping negative numbers and access boundaries (#543)', async ({
	site,
}) => {
	const created = await site.post('/wp-mem/v1/databases', {
		title: 'Formula Safety DB',
		visibility: 'workspace',
		fields: [
			{ id: 'notes', name: 'Notes', type: 'text' },
			{ id: 'delta', name: 'Delta', type: 'number' },
		],
	});
	const dbId = created.database.id;

	const privateDb = await site.post('/wp-mem/v1/databases', {
		title: 'Private Formula DB',
		visibility: 'private',
	});
	const privateDbId = privateDb.database.id;

	await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
		title: '=1+1',
		visibility: 'workspace',
		fields: {
			notes: '=HYPERLINK("http://example.test","click")',
			delta: -7,
		},
	});
	await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
		title: '+2+2',
		visibility: 'workspace',
		fields: {
			notes: '-3+3',
			delta: 12,
		},
	});
	await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
		title: '@SUM(1,1)',
		visibility: 'workspace',
		fields: {
			notes: '  =1+1',
			delta: 0,
		},
	});
	await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
		title: '=PRIVATE_ROW',
		visibility: 'private',
		fields: { notes: 'Restricted formula row' },
	});

	const readerPage = await site.login('reader');
	await site.open(readerPage, `database/${dbId}`);
	await expect(readerPage.locator('#wm-content h1')).toHaveText('Formula Safety DB');
	await expect(readerPage.locator('#wm-content')).not.toContainText('=PRIVATE_ROW');

	await readerPage.getByRole('button', { name: 'Export', exact: true }).click();
	const csv = await captureDownload(readerPage, () =>
		readerPage.getByRole('menuitem', { name: 'Export database CSV' }).click()
	);

	expect(csv.filename).toBe('formula-safety-db.csv');
	expect(csv.content).not.toContain('PRIVATE_ROW');

	const parsed = parseCsvRfc4180(csv.content);
	expect(parsed[0]).toEqual(['Title', 'Notes', 'Delta']);
	const byTitle = Object.fromEntries(parsed.slice(1).map((r) => [r[0], r]));
	expect(byTitle["'=1+1"]).toEqual(["'=1+1", '\'=HYPERLINK("http://example.test","click")', '-7']);
	expect(byTitle["'+2+2"]).toEqual(["'+2+2", "'-3+3", '12']);
	expect(byTitle["'@SUM(1,1)"]).toEqual(["'@SUM(1,1)", "'  =1+1", '0']);

	// Permission boundary: subscriber cannot export a private database.
	const privStatus = await readerPage.evaluate(async (id) => {
		const res = await fetch('/index.php?rest_route=' + encodeURIComponent(`/wp-mem/v1/transfer/export/database/${id}`), {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': window.wpMemConfig?.nonce || '' },
		});
		return res.status;
	}, privateDbId);
	expect(privStatus).toBe(403);
});

test('#361 neutralizes CSV formulas in workspace export archives and refuses staging under the web root (#543, #559)', async ({
	page,
	site,
	server,
}) => {
	await site.open(page);

	const db = await site.post('/wp-mem/v1/databases', {
		title: 'Workspace Formula DB',
		visibility: 'private',
		fields: [
			{ id: 'notes', name: 'Notes', type: 'text' },
			{ id: 'delta', name: 'Delta', type: 'number' },
		],
	});
	const dbId = db.database?.id ?? db.id;

	await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
		title: '=1+1',
		visibility: 'private',
		fields: {
			notes: '=HYPERLINK("http://example.test","click")',
			delta: -9,
		},
	});
	await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
		title: '-cmd|\'/c calc\'!A1',
		visibility: 'private',
		fields: {
			notes: '@SUM(1,1)',
			delta: 3,
		},
	});

	const wpContentDir = join(process.env.WP_MEM_E2E_ROOT, 'wordpress/wp-content');

	// 1. Positive path: export stages outside the web root and neutralizes formula cells in records.csv.
	await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Export workspace', exact: true }).click();
	const dialog = page.getByRole('dialog', { name: 'Export workspace' });
	await expect(dialog).toBeVisible();
	await dialog.getByRole('button', { name: 'Generate export' }).click();
	await expect(dialog.getByText(/Complete portable workspace archive ready/i)).toBeVisible();

	const [download] = await Promise.all([
		page.waitForEvent('download'),
		dialog.getByRole('button', { name: 'Download archive' }).click(),
	]);
	const zipPath = await download.path();
	const entries = inspectZip(zipPath);
	const manifest = JSON.parse(entries['manifest.json']);
	const exportedDb = manifest.databases.find((d) => d.id === dbId);
	expect(exportedDb).toBeTruthy();

	const csvRows = parseCsvRfc4180(entries[exportedDb.paths.csv]);
	expect(csvRows[0]).toEqual(['Title', 'Notes', 'Delta']);
	const byTitle = Object.fromEntries(csvRows.slice(1).map((r) => [r[0], r]));
	expect(byTitle["'=1+1"]).toEqual(["'=1+1", '\'=HYPERLINK("http://example.test","click")', '-9']);
	expect(byTitle["'-cmd|'/c calc'!A1"]).toEqual(["'-cmd|'/c calc'!A1", "'@SUM(1,1)", '3']);

	expect(readdirSync(wpContentDir).filter((name) => name.startsWith('wp-mem-exports-'))).toEqual([]);

	// 2. Failure path (#559): when WordPress get_temp_dir() points inside wp-content/, export refuses to stage.
	const sentinel = join(server.state, 'public-temp');
	writeFileSync(sentinel, '');
	try {
		await dialog.getByRole('button', { name: 'Generate new export' }).click();
		const errNotice = dialog.locator('.components-notice.is-error');
		await expect(errNotice).toBeVisible();
		await expect(errNotice).toContainText(/web-accessible root/i);
		expect(readdirSync(wpContentDir).filter((name) => name.startsWith('wp-mem-exports-'))).toEqual([]);

		// Non-owner still receives 403 forbidden even when temp dir is misconfigured.
		const readerPage = await site.login('reader');
		await site.open(readerPage);
		const readerStatus = await readerPage.evaluate(async () => {
			const res = await fetch('/index.php?rest_route=' + encodeURIComponent('/wp-mem/v1/workspace-export'), {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': window.wpMemConfig?.nonce || '',
				},
				body: JSON.stringify({}),
			});
			return res.status;
		});
		expect(readerStatus).toBe(403);
	} finally {
		rmSync(sentinel, { force: true });
	}
});
