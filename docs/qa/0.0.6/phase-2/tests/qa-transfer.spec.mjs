import { test, expect, saveEditor } from './fixtures.mjs';
import { readFileSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import { PDF_BYTES, PNG_BYTES } from './media.mjs';
const dir = resolve(import.meta.dirname, '../../../run');
const btn = (p, name) => p.getByRole('button', { name, exact: true });
const para = (s) => '<!-- wp:paragraph --><p>' + s + '</p><!-- /wp:paragraph -->';
async function upload(page, site, name, mimeType, buffer) {
    await site.open(page);
    await page.locator('#wm-sidebar [data-wm-action=import]').click();
    const d = page.getByRole('dialog', { name: 'Import', exact: true });
    const [c] = await Promise.all([page.waitForEvent('filechooser'), btn(d, 'Choose file').click()]);
    await c.setFiles({ name, mimeType, buffer });
    await expect(btn(d, 'Import')).toBeEnabled();
    const preview = await d.innerText();
    const [resp] = await Promise.all([
        page.waitForResponse((r) => decodeURIComponent(r.url()).includes('/transfer/import')),
        btn(d, 'Import').click(),
    ]);
    const result = await resp.json();
    expect(resp.ok()).toBe(true);
    await expect(page.getByRole('dialog', { name: 'Import complete' })).toBeVisible();
    return { result, preview };
}
async function download(page, name) {
    const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('menuitem', { name }).click()]);
    return readFileSync(await file.path(), 'utf8');
}
test('#70.1 #70.2 #70.3 genuine Notion archive with database, hierarchy and assets', async ({ page, site }) => {
    const { preview, result: r } = await upload(
        page,
        site,
        'atlas.zip',
        'application/zip',
        readFileSync(dir + '/original.zip'),
    );
    console.log(
        'NOTION',
        JSON.stringify({
            summary: preview.slice(0, 125),
            pages: r.pages.map((p) => [p.id, p.title]),
            db: r.databases.map((d) => [d.title, d.importedCount]),
            assets: r.assets.length,
            warnings: r.warnings.map((x) => x.code),
        }),
    );
    writeFileSync(dir + '/imported.json', JSON.stringify(r, null, 2));
    const ids = ['WMQA19 Atlas', 'WMQA19 Review', 'WMQA19 Schedule'].map(
        (name) => r.pages.find((x) => x.title === name)?.id,
    );
    const docs = await Promise.all(ids.map((i) => site.api('GET', '/wp/v2/pages/' + i + '?context=edit')));
    console.log('PARENTS', JSON.stringify(docs.map((x) => x.parent)));
    expect.soft(docs.map((x) => x.parent)).toEqual([0, ids[0], ids[1]]);
    expect.soft(r.warnings).toHaveLength(0);
    const tasks = r.databases[0];
    const rows = await site.api('GET', '/wp-mem/v1/databases/' + tasks.id);
    expect(rows.records.map((x) => x.title).sort()).toEqual(['Check permissions', 'Verify links']);
    for (let i = 0; i < 2; i++) {
        await site.open(page, 'read/' + ids[i]);
        const nav = page
            .locator('.wm-doc-body a')
            .filter({ hasText: i ? 'WMQA19 Schedule' : 'WMQA19 Review' })
            .first();
        const href = await nav.getAttribute('href', { timeout: 3000 });
        console.log(
            'child href',
            href,
            'title count',
            await page.getByRole('heading', { name: i ? 'WMQA19 Review' : 'WMQA19 Atlas', exact: true }).count(),
        );
        expect.soft(href).toContain('/read/' + ids[i + 1]);
        expect
            .soft(
                await page
                    .getByRole('heading', { name: i ? 'WMQA19 Review' : 'WMQA19 Atlas', exact: true })
                    .count(),
            )
            .toBe(1);
        if (href?.includes('/read/')) {
            await nav.click();
            await expect(page.locator('article > h1')).toHaveText(i ? 'WMQA19 Schedule' : 'WMQA19 Review');
        }
    }
    await site.open(page, 'read/' + ids[2]);
    const body = page.locator('.wm-doc-body');
    for (const [sel, key, bytes] of [
        ['img', 'src', PNG_BYTES],
        ['a', 'href', PDF_BYTES],
    ]) {
        const url = await body.locator(sel).first().getAttribute(key);
        const f = await page.request.get(url);
        expect.soft(f.ok()).toBe(true);
        expect.soft((await f.body()).equals(bytes)).toBe(true);
    }
    console.log('validated assets', r.assets.length);
    expect.soft(r.assets).toHaveLength(2);
    expect.soft(r.databases).toHaveLength(1);
    expect.soft(r.pages).toHaveLength(3);
});
for (const ext of ['txt', 'md'])
    test('#71.2 reopen edited import ' + ext, async ({ page, site }) => {
        const { result: r } = await upload(
            page,
            site,
            'meeting.' + ext,
            ext === 'md' ? 'text/markdown' : 'text/plain',
            Buffer.from((ext === 'md' ? '# Roadmap\n\n' : '') + 'Please update this paragraph.'),
        );
        const id = r.page?.id ?? r.id ?? r.pages?.[0]?.id;
        console.log('import keys', Object.keys(r), id);
        const canvas = await site.editor(page, id);
        const block = canvas.locator('p').filter({ hasText: 'Please update' }).first();
        await block.click();
        await page.keyboard.press('End');
        await page.keyboard.type(' Done.');
        await saveEditor(page);
        await page.reload();
        await expect(block).toHaveText('Please update this paragraph. Done.');
        await site.open(page, 'read/' + id);
        await expect(page.locator('.wm-doc-body')).toContainText('paragraph. Done.');
    });
test('#72.2 #74.2 multiline and empty field roundtrip both exports', async ({ page, site }) => {
    const rows = [
        'Task,Group,Notes',
        '"Fix, ""session""",East,"Café 東京\nsecond line"',
        'Blank,West,',
        'Tokyo,East,""',
    ];
    const { result: r } = await upload(page, site, 'atlas.csv', 'text/csv', Buffer.from(rows.join('\r\n')));
    const id = r.database?.id ?? r.result?.database?.id;
    console.log('csv import keys', Object.keys(r), id);
    const path = '/wp-mem/v1/databases/' + id;
    const stored = await site.api('GET', path);
    console.log(
        'stored',
        stored.records.map((r) => [r.title, r.fields]),
    );
    expect
        .soft(stored.records.find((x) => x.title === 'Fix, "session"')?.fields.csv_3)
        .toBe('Café 東京\nsecond line');
    expect.soft(stored.records.filter((x) => !x.fields.csv_3).length).toBe(2);
    await site.open(page, 'database/' + id);
    await expect(page.locator('table')).toContainText('Blank');
    await btn(page, 'Export').click();
    const full = await download(page, 'Export database CSV');
    const { view } = await site.post(path + '/views', {
        name: 'East',
        layout: 'table',
        visibility: 'shared',
        filters: [{ field: 'csv_2', op: 'eq', value: 'East' }],
        visibleFields: ['csv_2', 'csv_3'],
        sort: [{ field: 'title', direction: 'asc' }],
    });
    await page.reload();
    await page.getByLabel('Saved view').selectOption(view.id);
    await expect(page.locator('table')).not.toContainText('Blank');
    await expect(page.locator('table')).toContainText('Tokyo');
    await btn(page, 'Export').click();
    const filtered = await download(page, 'Export filtered CSV');
    for (const [name, content] of [
        ['full', full],
        ['filtered', filtered],
    ]) {
        writeFileSync(dir + '/' + name + '.csv', content);
        const external = JSON.parse(
            execFileSync('python3', ['-c', 'import csv,json,sys; print(json.dumps(list(csv.reader(sys.stdin))))'], {
                input: content,
                encoding: 'utf8',
            }),
        );
        console.log(name, external);
        const data = external.slice(1).sort();
        const wanted = [
            ['Fix, "session"', 'East', 'Café 東京\nsecond line'],
            ['Tokyo', 'East', ''],
        ];
        if (name === 'full') wanted.unshift(['Blank', 'West', '']);
        expect.soft(data).toEqual(wanted);
    }
});
test('#73.1 #73.2 independent readers preserve attachments without private notes', async ({
    page,
    site,
    browser,
}) => {
    await site.open(page);
    const f = await page.evaluate((bytes) => {
        const data = new FormData();
        data.append('file', new File([new Uint8Array(bytes)], 'agenda.pdf', { type: 'application/pdf' }));
        return wp.apiFetch({ path: '/wp/v2/media', method: 'POST', body: data });
    }, Array.from(PDF_BYTES));
    const id = await site.createPage(
        'Agenda release',
        [
            '<!-- wp:heading --><h2 class="wp-block-heading">Next steps</h2><!-- /wp:heading -->',
            para('Read <a href="https://example.org/ref">the reference</a>'),
            '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Approve</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
            para('<a href="' + f.source_url + '">Download agenda</a>'),
        ].join('\n\n'),
        { status: 'private' },
    );
    await site.post('/wp/v2/media/' + f.id, { post: id });
    await site.post('/wp-mem/v1/sharing/pages/' + id + '/notes', { content: 'Secret Zebra 1123' });
    await site.createPage('Unrelated note', para('Private neighbor'));
    await site.open(page, 'read/' + id);
    for (const fmt of ['Markdown', 'HTML']) {
        await btn(page, 'Export and history').click();
        const data = await download(page, 'Export ' + fmt);
        expect(data).not.toMatch(/Zebra 1123|Private neighbor|Unrelated note/);
        console.log(fmt, data.length, 'characters');
        const html =
            fmt === 'HTML'
                ? data
                : execFileSync('pandoc', ['-f', 'gfm', '-t', 'html'], { input: data, encoding: 'utf8' });
        const file = dir + '/agenda-' + fmt + '.html';
        writeFileSync(file, html);
        const reader = await browser.newPage();
        await reader.goto('file://' + file);
        for (const [tag, txt] of [
            ['h1', 'Private: Agenda release'],
            ['h2', 'Next steps'],
            ['li', 'Approve'],
        ])
            expect.soft(await reader.locator(tag).allTextContents()).toContain(txt);
        expect
            .soft(await reader.locator('a').evaluateAll((as) => as.map((a) => a.href)))
            .toEqual(expect.arrayContaining(['https://example.org/ref', f.source_url]));
        const res = await reader.request.get(f.source_url);
        expect.soft((await res.body()).equals(PDF_BYTES)).toBe(true);
        await reader.close();
    }
});
