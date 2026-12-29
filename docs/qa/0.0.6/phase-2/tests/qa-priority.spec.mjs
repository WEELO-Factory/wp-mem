import { test, expect } from './fixtures.mjs';
import { PDF_BYTES } from './media.mjs';
import { DatabaseSync } from 'node:sqlite';
import { join } from 'node:path';
const para = (s) => '<!-- wp:paragraph --><p>' + s + '</p><!-- /wp:paragraph -->';
const btn = (p, name) => p.getByRole('button', { name, exact: true });
const openLive = async (p) => {
    await btn(p, 'Edit together').click();
    const modal = p.getByRole('dialog', { name: 'Edit together' });
    await expect(modal.getByRole('status')).toContainText('Up to date');
    return modal;
};
const dbPath = '/wp-mem/v1/databases';
test('#60.1 #60.2 direct comment invitation in a private family', async ({ page, site }) => {
    const create = (title, parent = 0) =>
        site.createPage(title, para('QA ' + title), { status: 'private', comment_status: 'open', parent });
    const p = await create('Parent secret'),
        s = await create('Sibling secret', p),
        id = await create('Review only', p),
        c = await create('Child secret', id);
    await site.open(page, 'read/' + id);
    await btn(page, 'Share').click();
    const dlg = page.getByRole('dialog', { name: 'Share page' });
    await dlg.getByLabel('Access', { exact: true }).selectOption('comment');
    await dlg.getByLabel('Email address').fill('reader@example.test');
    await btn(dlg, 'Invite').click();
    const url = await dlg.getByLabel('Copy this link before closing').inputValue();
    const r = await site.login('reader');
    await r.goto(url);
    await expect(r.locator('article h1')).toHaveText('Review only');
    await expect(r.locator('#wm-main')).not.toContainText('secret');
    await expect(r.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
    await r
        .locator('#wm-page-actions')
        .getByRole('button', { name: /^Discuss/ })
        .click();
    const dialog = r.getByRole('dialog', { name: 'Discuss' });
    await dialog.getByRole('textbox', { name: 'Post comment' }).fill('Validated as reviewer');
    await btn(dialog, 'Post comment').click();
    await expect(dialog.locator('p', { hasText: 'Validated as reviewer' })).toBeVisible();
    await r.reload();
    await expect(r.locator('article h1')).toHaveText('Review only');
    const res = await r.evaluate(async (id) => {
        try {
            await wp.apiFetch({
                path: '/wp-mem/v1/document/' + id,
                method: 'POST',
                data: { title: 'Not allowed' },
            });
            return 'allowed';
        } catch (e) {
            return e.data?.status;
        }
    }, id);
    console.log('restricted save', res);
    expect([401, 403]).toContain(res);
    const result = await r.evaluate(() => wp.apiFetch({ path: '/wp-mem/v1/search?q=secret' }));
    expect(result.total).toBe(0);
    for (const hidden of [p, s, c]) {
        await site.open(r, 'read/' + hidden);
        await expect(r.locator('article')).toHaveCount(0);
        await expect(r.locator('#wm-content')).not.toContainText('secret');
    }
});
for (const disconnect of [false, true])
    test(
        disconnect
            ? '#61.3 offline queued change reconnects and reads back'
            : '#61.2 two users race in one paragraph',
        async ({ page, site }) => {
            const id = await site.createPage('Race', para('launch'));
            const peer = await site.login('editor');
            await Promise.all([site.open(page, 'read/' + id), site.open(peer, 'read/' + id)]);
            const [a, b] = await Promise.all([openLive(page), openLive(peer)]);
            if (disconnect) await peer.context().setOffline(true);
            await Promise.all([
                a.getByLabel('Block 1').fill('ready launch'),
                b.getByLabel('Block 1').fill('launch soon'),
            ]);
            if (disconnect) {
                await expect(b.getByRole('status')).toContainText('Connection interrupted');
                await expect(a.getByRole('status')).toContainText('Up to date');
                await peer.context().setOffline(false);
            }
            await expect
                .poll(
                    async () => [
                        await a.getByLabel('Block 1').inputValue(),
                        await b.getByLabel('Block 1').inputValue(),
                    ],
                    { timeout: 14000 },
                )
                .toEqual(['ready launch soon', 'ready launch soon']);
            for (const m of [a, b]) {
                await expect(m.getByRole('status')).toContainText('Up to date');
                await btn(m, 'Done').click();
            }
            for (const p of [page, peer]) {
                await p.reload();
                await expect(p.locator('.wm-doc-body')).toContainText('ready launch soon');
            }
            const doc = await site.api('GET', '/wp/v2/pages/' + id + '?context=edit');
            expect(doc.content.raw).toContain('ready launch soon');
            const revisions = await site.api('GET', '/wp/v2/pages/' + id + '/revisions?context=edit');
            expect(revisions[0].content.raw).toContain('ready launch soon');
        },
    );
test('#75.1 #75.2 editor trashes and restores a private nested document and file', async ({ page, site }) => {
    const parent = await site.createPage('Parent archive', '', { status: 'private', author: 2 });
    const p = await site.login('editor');
    await site.open(p, 'home');
    const media = await p.evaluate((bytes) => {
        const f = new FormData();
        f.append('file', new File([new Uint8Array(bytes)], 'atlas.pdf', { type: 'application/pdf' }));
        return wp.apiFetch({ path: '/wp/v2/media', method: 'POST', body: f });
    }, Array.from(PDF_BYTES));
    const original =
        '<!-- wp:group --><div class="wp-block-group">' +
        para('Reference <a href="' + new URL('/#/read/' + parent, p.url()) + '">parent link</a>') +
        para('<a href="' + media.source_url + '">Attached PDF</a>') +
        '</div><!-- /wp:group -->';
    const id = await site.createPage('Editor bundle', original, { status: 'private', parent, author: 2 });
    const snapshot = () => site.api('GET', '/wp/v2/pages/' + id + '?context=edit');
    const initial = await snapshot();
    await site.open(p, 'read/' + id);
    await btn(p, 'Export and history').click();
    await p.getByRole('menuitem', { name: 'Move to trash' }).click();
    await btn(p.getByRole('dialog', { name: 'Move to trash?' }), 'Move to trash').click();
    await expect(p.locator('.wm-notifications')).toContainText('Moved to trash.');
    await expect(p.locator('#wm-tree')).not.toContainText('Editor bundle');
    await p.locator('#wm-sidebar [data-wm-action=trash]').click();
    await btn(p.getByRole('dialog', { name: 'Trash' }), 'Restore').click();
    await btn(p.getByRole('dialog', { name: 'Restore page?' }), 'Restore').click();
    await expect(p.locator('#wm-content h1')).toHaveText('Editor bundle');
    await p.reload();
    const after = await snapshot();
    expect([after.status, after.parent, after.author]).toEqual(['private', parent, 2]);
    expect(after.content.raw).toBe(initial.content.raw);
    const pdf = p.getByRole('link', { name: 'Attached PDF' });
    await expect(pdf).toBeVisible();
    const download = await p.request.get(await pdf.getAttribute('href'));
    expect(await download.body()).toEqual(PDF_BYTES);
    await p.getByRole('link', { name: 'parent link' }).click();
    await expect(p.locator('#wm-content h1')).toHaveText('Parent archive');
    const r = await site.login('reader');
    await site.open(r, 'read/' + id);
    await expect(r.locator('#wm-content')).not.toContainText('Editor bundle');
});
test('#58.1 #58.3 500 rows sorted, filtered and paged with exact IDs', async ({ page, site, server }) => {
    test.setTimeout(150000);
    await site.open(page);
    const lines = Array.from(
        { length: 500 },
        (_, i) =>
            'Task ' +
            String(i + 1).padStart(4, '0') +
            ',' +
            (i + 1) +
            ',' +
            (i % 2 ? 'east' : 'west') +
            ',2026-12-19',
    );
    const bytes = Buffer.from(['Name,Score,Region,Due', ...lines].join('\r\n'));
    await page.locator('#wm-sidebar [data-wm-action=import]').click();
    const dialog = page.getByRole('dialog', { name: 'Import', exact: true });
    const [file] = await Promise.all([page.waitForEvent('filechooser'), btn(dialog, 'Choose file').click()]);
    await file.setFiles({ name: 'tracker.csv', mimeType: 'text/csv', buffer: bytes });
    await expect(dialog.getByText('500 rows')).toBeVisible();
    await dialog.getByLabel('Title').fill('Atlas tracker');
    const t = Date.now();
    await btn(dialog, 'Import').click();
    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible({ timeout: 80000 });
    await expect(complete.getByText('500 imported · 0 rejected')).toBeVisible();
    const elapsed = Date.now() - t;
    const start = Date.now();
    const response = page.waitForResponse(
        (r) => /wp-mem\/v1\/databases\/\d+/.test(decodeURIComponent(r.url())) && r.request().method() === 'GET',
    );
    await btn(complete, 'Atlas tracker').click();
    const first = await response;
    const payload = await first.json();
    const id = payload.database.id;
    const firstBtn = btn(page.locator('#wm-content'), payload.records[0].title);
    await expect(firstBtn).toBeEnabled();
    const firstReady = Date.now() - start;
    await firstBtn.click();
    await expect(page.locator('#wm-content h1')).toHaveText(payload.records[0].title);
    const db = new DatabaseSync(join(server.state, 'site.sqlite'), { readOnly: true });
    const list = db
        .prepare("SELECT name FROM sqlite_master WHERE type='table'")
        .all()
        .map((row) => row.name);
    const table = list.find((x) => x.endsWith('_wp_mem_values'));
    const posts = list.find((x) => x.endsWith('_posts'));
    const items = db
        .prepare('SELECT ID,post_title FROM ' + posts + " WHERE post_type='wp_mem_record' ORDER BY post_title")
        .all();
    expect(items.length).toBe(500);
    const indexed = table
        ? db
              .prepare('SELECT COUNT(DISTINCT record_id) AS n FROM ' + table + " WHERE db_id=? AND field_key=''")
              .get(id).n
        : 0;
    const metrics = {
        rows: items.length,
        bytes: bytes.length,
        importMs: elapsed,
        firstReadyMs: firstReady,
        firstOpenMs: Date.now() - start,
        firstResponseBytes: (await first.body()).length,
        firstRows: payload.records.length,
        indexed,
    };
    db.close();
    console.log('METRICS', JSON.stringify(metrics));
    expect(payload.records.length).toBeLessThan(500);
    expect(payload.pagination.total).toBe(500);
    for (const [direction, filtered] of [
        ['asc', false],
        ['desc', false],
        ['desc', true],
    ]) {
        const wanted = items.map((x) => x.ID).filter((_, i) => !filtered || i % 2 === 1);
        if (direction === 'desc') wanted.reverse();
        let actual = [];
        const times = [];
        let more = true;
        for (let pg = 1; more && pg < 20; pg++) {
            const t = Date.now();
            const r = await site.api('GET', dbPath + '/' + id, {
                sort: JSON.stringify([{ field: 'csv_2', direction }]),
                filters: JSON.stringify(filtered ? [{ field: 'csv_3', op: 'eq', value: 'east' }] : []),
                page: pg,
                perPage: 50,
            });
            times.push(Date.now() - t);
            actual.push(...r.records.map((x) => x.id));
            more = r.pagination.hasMore;
        }
        console.log(
            'QUERY',
            JSON.stringify({ direction, filtered, times, total: actual.length, unique: new Set(actual).size }),
        );
        expect(actual).toEqual(wanted);
    }
    await test.step('Measure the visible update separately from isolated request timings.', async () => {
        await site.open(page, 'database/' + id);
        const tableUI = page.locator('.dataviews-view-table');
        const titles = tableUI.getByRole('button', { name: /^Task \d{4}$/ });
        await expect(titles).toHaveCount(25);
        await btn(page, 'Advanced filters').click();
        const filters = page.getByRole('dialog', { name: 'Advanced filters' });
        await btn(filters, 'Add filter').click();
        await filters.getByLabel('Property', { exact: true }).selectOption({ label: 'Region' });
        await filters.getByLabel('Condition', { exact: true }).selectOption('eq');
        await filters.getByLabel('Region', { exact: true }).fill('east');
        const everyTitle = [];
        const latencies = [];
        for (let n = 0; n < 10; n++) {
            const response = page.waitForResponse(
                (r) => r.request().method() === 'GET' &&
                    decodeURIComponent(r.url()).includes('/wp-mem/v1/databases/' + id) &&
                    decodeURIComponent(r.url()).includes('east'),
                { timeout: 10000 },
            );
            const time = Date.now();
            if (n === 0) await btn(filters, 'Apply').click();
            else await btn(page, 'Next page').click();
            const body = await (await response).json();
            expect(body.pagination.total).toBe(250);
            expect(body.records).toHaveLength(25);
            const wanted = body.records.map((r) => r.title);
            await expect(titles).toHaveText(wanted);
            await expect(titles.first()).toBeEnabled();
            latencies.push(Date.now() - time);
            everyTitle.push(...(await titles.allTextContents()));
        }
        const east = items.filter((_, n) => n % 2 === 1).map((r) => r.post_title);
        expect(everyTitle.sort()).toEqual(east.sort());
        console.log('VISIBLE_FILTER', JSON.stringify({ rows: everyTitle.length, latencies }));
    });
});
