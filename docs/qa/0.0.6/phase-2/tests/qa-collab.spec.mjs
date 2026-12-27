import { test, expect } from './fixtures.mjs';
const para = (s) => '<!-- wp:paragraph --><p>' + s + '</p><!-- /wp:paragraph -->';
const btn = (p, name) => p.getByRole('button', { name, exact: true });
const box = (p, name) => p.getByRole('textbox', { name, exact: true });
async function open(p, notes = true) {
    await p
        .locator('#wm-page-actions')
        .getByRole('button', { name: /^Discuss/ })
        .click();
    const d = p.getByRole('dialog', { name: 'Discuss' });
    if (notes) await d.getByRole('tab', { name: 'Private notes' }).click();
    return d;
}
async function compose(d, action, value) {
    await box(d, action).fill(value);
    await btn(d, action).click();
    await expect(d).toContainText(value);
}
async function note(page, site) {
    const id = await site.createPage('Draft', para('Before the budget forecast.'));
    await site.open(page, 'read/' + id);
    const p = page.locator('.wm-doc-body p').first();
    await p.evaluate((el) => {
        const t = el.firstChild;
        const i = t.data.indexOf('budget');
        getSelection().setBaseAndExtent(t, i, t, i + 6);
    });
    const d = await open(page);
    await expect(d.getByRole('checkbox', { name: /Attach to.*budget/ })).toBeChecked();
    await compose(d, 'Add note', 'Confirm totals');
    await expect(d.locator('blockquote')).toContainText('budget');
    await btn(d, 'Reply').click();
    await compose(d, 'Send reply', 'Confirmed by team');
    return { id, d };
}
test('#65.1 #65.2 two editors keep two separate threads and replies through resolve and reopen', async ({
    page,
    site,
}) => {
    const { id, d } = await note(page, site);
    await btn(d, 'Close').click();
    await page.reload();
    const first = await open(page);
    await compose(first, 'Add note', 'Unrelated text');
    await expect(btn(first, 'Resolve')).toHaveCount(2);
    await first
        .getByText('Confirm totals', { exact: true })
        .locator('xpath=ancestor::div[button[normalize-space(.)="Resolve"]][1]')
        .getByRole('button', { name: 'Resolve' })
        .click();
    await expect(first).not.toContainText('Confirm totals');
    await expect(first).toContainText('Unrelated text');
    const p = await site.login('editor');
    await site.open(p, 'read/' + id);
    const next = await open(p);
    await expect(next).toContainText('Unrelated text');
    await expect(next).not.toContainText('Confirm totals');
    await next.getByRole('checkbox', { name: 'Show resolved notes' }).check();
    await expect(next).toContainText('Confirm totals');
    await expect(next).toContainText('Confirmed by team');
    await btn(next, 'Reopen').click();
    await expect(btn(next, 'Reopen')).toHaveCount(0);
    await page.reload();
    const fresh = await open(page);
    await expect(btn(fresh, 'Resolve')).toHaveCount(2);
    for (const x of ['budget', 'Confirm totals', 'Confirmed by team', 'Unrelated text'])
        await expect(fresh).toContainText(x);
});
test('#64.2 a saved reading note navigates back to its quote after a nearby edit', async ({ site, page }) => {
    const { id, d } = await note(page, site);
    await btn(d, 'Close').click();
    await site.post('/wp/v2/pages/' + id, { content: para('Revised. Before the budget forecast.') });
    await page.reload();
    const fresh = await open(page);
    await expect(fresh).toContainText('Confirmed by team');
    await expect(fresh.locator('blockquote').first()).toHaveText(/budget/);
    await expect(fresh).not.toContainText('text changed');
    const locate = fresh
        .locator('blockquote')
        .first()
        .getByRole('button')
        .or(fresh.locator('blockquote').first().getByRole('link'));
    await expect(locate).toBeVisible({ timeout: 2000 });
    await locate.click();
    await expect.poll(() => page.evaluate(() => String(getSelection()))).toContain('budget');
});
test('#67.2 mention from the Inbox opens the intended discussion', async ({ site, page }) => {
    const id = await site.createPage('Review', para('Multiple threads'), { comment_status: 'open' });
    await site.open(page, 'read/' + id);
    const d = await open(page, false);
    await compose(d, 'Post comment', 'First thread');
    await expect(box(d, 'Post comment')).toHaveValue('');
    await box(d, 'Post comment').click();
    await box(d, 'Post comment').pressSequentially('Second thread for @editor');
    await d.getByRole('menuitem', { name: 'editor' }).click();
    await btn(d, 'Post comment').click();
    await expect(d).toContainText('Second thread for @editor');
    const p = await site.login('editor');
    await site.open(p, 'home');
    await p.locator('[data-wm-action=inbox]').click();
    await btn(p.locator('#wm-content .components-card'), 'Review').click();
    await expect(p.locator('article h1')).toHaveText('Review');
    await expect(p.getByText('Second thread for @editor', { exact: false })).toBeVisible({ timeout: 3000 });
});
test('#62.1 #62.2 live roster updates the other editor’s current block, then removes it', async ({
    site,
    page,
}) => {
    test.setTimeout(67000);
    const id = await site.createPage('Two writers', para('Alpha') + '\n' + para('Beta'));
    const p = await site.login('editor');
    await site.open(p, 'read/' + id);
    await btn(p, 'Edit together').click();
    const edit = p.getByRole('dialog', { name: 'Edit together' });
    await edit.getByLabel('Block 1').fill('Alpha revised');
    await expect(edit.getByRole('status')).toContainText('Up to date');
    await site.open(page, 'read/' + id);
    const active = btn(page, 'Active collaborators');
    await expect(active).toContainText('2');
    await active.click();
    const roster = page.getByRole('dialog', { name: 'Active collaborators' });
    await expect(roster).toContainText('admin');
    await expect(roster).toContainText('editor');
    for (const n of [1, 2]) {
        await edit.getByLabel('Block ' + n).focus();
        await expect(roster).toContainText('Block ' + n, { timeout: 16000 });
        console.log('position', await roster.innerText());
        expect.soft(await roster.innerText()).toContain('editor · editing · Block ' + n);
    }
    await btn(roster, 'Close').click();
    await btn(edit, 'Done').click();
    await p.locator('#wm-sidebar [data-wm-action=home]').click();
    await expect(active).toContainText('1', { timeout: 15000 });
});
