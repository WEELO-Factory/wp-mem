import { compare, expect, paragraph, insert, save, change } from './core-workflows.mjs';

const colors = body => body.locator('p').evaluateAll(nodes => nodes.map(p => {
    const { color, backgroundColor } = getComputedStyle(p);
    return [color, backgroundColor];
}));

compare('#723 paragraph colors reset independently', async ({ site, edit, read }) => {
    const id = await site.createPage('Palette');
    const { frame } = await edit(id);
    await insert(frame, [paragraph('Contrast', { textColor: 'base', backgroundColor: 'accent-3' }), paragraph('Default')]);
    await save(frame);
    const reopened = await edit(id);
    await expect(reopened.canvas.locator('p.has-base-color.has-accent-3-background-color')).toHaveText('Contrast');
    const body = await read(id);
    await expect(body.locator('p')).toHaveText(['Contrast', 'Default']);
    const [chosen, plain] = await colors(body);
    expect(chosen).toEqual(['rgb(252, 252, 252)', 'rgb(0, 0, 0)']);
    expect(plain).not.toEqual(chosen);
    const reset = await edit(id);
    await change(reset.frame, [0], { textColor: undefined, backgroundColor: undefined });
    await save(reset.frame);
    const result = await read(id);
    await expect(result.locator('p')).toHaveText(['Contrast', 'Default']);
    expect(await colors(result)).toEqual([plain, plain]);
});

compare('#724 columns preserve order and stack on phones', async ({ site, page, edit, read }) => {
    const id = await site.createPage('Activity plan');
    const { frame } = await edit(id);
    await insert(frame, [['columns', { isStackedOnMobile: true }, [
        ['column', {}, [['list', {}, [['list-item', { content: 'Paper' }], ['list-item', { content: 'Pens' }]]]]],
        ['column', {}, [paragraph('Friday')]],
    ]]]);
    await save(frame);
    const update = await edit(id);
    await change(update.frame, [0, 1, 0], { content: 'Saturday' });
    await save(update.frame);
    const { canvas } = await edit(id);
    await expect(canvas.locator('.wp-block-column')).toHaveText([/Paper.*Pens/s, 'Saturday']);
    const body = await read(id);
    const columns = body.locator('.wp-block-column');
    await expect(columns).toHaveText([/Paper.*Pens/s, 'Saturday']);
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        const boxes = await columns.evaluateAll(items => items.map(el => {
            const { x, right, y, bottom } = el.getBoundingClientRect();
            return { x, right, y, bottom, clipped: el.scrollWidth > el.clientWidth };
        }));
        const [left, right] = boxes;
        expect(boxes.every(b => !b.clipped && b.x >= 0 && b.right <= width)).toBe(true);
        if (width === 390) {
            expect(right.y).toBeGreaterThanOrEqual(left.bottom);
        } else {
            expect(right.x).toBeGreaterThanOrEqual(left.right);
        }
    }
});

const sample = [
    '<!-- wp:paragraph --><p>Inherited</p><!-- /wp:paragraph -->',
    '<!-- wp:paragraph {"fontFamily":"manrope","fontSize":"large"} --><p class="has-manrope-font-family has-large-font-size">Explicit</p><!-- /wp:paragraph -->',
    '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>Report</td></tr></tbody></table></figure><!-- /wp:table -->',
].join('\n\n');

async function measure(body) {
    await expect(body.locator('p')).toHaveText(['Inherited', 'Explicit']);
    await expect(body.locator('td')).toHaveText('Report');
    return body.evaluate(el => [...el.querySelectorAll('p, table')].map(node => {
        const { fontSize, fontFamily } = getComputedStyle(node);
        return { width: node.clientWidth, font: fontFamily.split(',')[0], size: parseFloat(fontSize) };
    }));
}

async function templates({ site, read, active, page }, attrs) {
    const a = await site.createPage('First', sample);
    const b = await site.createPage('Other', sample);
    const visitor = await site.visitor();
    async function snapshot(id, titleAfter = false) {
        await visitor.goto('/?page_id=' + id);
        const result = { public: await measure(visitor.locator('.wp-block-post-content')), workspace: null };
        if (active) {
            const body = await read(id);
            const order = titleAfter ? '.wm-doc-body ~ h1' : 'h1 ~ .wm-doc-body';
            await expect(body.page().locator('article.wm-screen > ' + order)).toBeVisible();
            await expect(body.page().locator('article.wm-screen > h1')).toHaveText(id === a ? 'First' : 'Other');
            result.workspace = await measure(body);
            for (const i of [0, 1]) {
                expect(result.workspace[i].font).toBe(result.public[i].font);
                expect(result.workspace[i].size).toBe(result.public[i].size);
            }
        }
        return result;
    }
    const original = new Map();
    for (const id of [a, b]) original.set(id, (await site.api('GET', '/wp/v2/pages/' + id + '?context=edit')).content.raw);
    const before = await snapshot(a);
    expect(await snapshot(b)).toEqual(before);
    const template = await site.post('/wp/v2/templates', {
        slug: 'single-report', title: 'Single report', status: 'publish',
        content: '<!-- wp:post-content ' + JSON.stringify(attrs) + ' /--><!-- wp:post-title {"level":1} /-->',
    });
    async function assign(slug) {
        await site.post('/wp/v2/pages/' + a, { template: slug });
        for (const id of [a, b]) {
            const saved = await site.api('GET', '/wp/v2/pages/' + id + '?context=edit');
            expect(saved.template).toBe(id === a ? slug : '');
            expect(saved.content.raw).toBe(original.get(id));
        }
        expect(await snapshot(b)).toEqual(before);
        const result = await snapshot(a, Boolean(slug));
        const order = await visitor.locator('.wp-block-post-title, .wp-block-post-content').evaluateAll(
            nodes => nodes.map(node => node.classList.contains('wp-block-post-title') ? 'title' : 'body')
        );
        expect(order).toEqual(slug ? ['body', 'title'] : ['title', 'body']);
        return result.workspace ?? result.public;
    }
    const after = await assign(template.slug);
    return { before: before.workspace ?? before.public, after, reader: active ? page : visitor, reset: () => assign('') };
}

compare('#725 full width affects only the assigned page', async context => {
    const { before, after } = await templates(context, { align: 'full', layout: { type: 'default' } });
    for (const i of [0, 2]) expect(after[i].width).toBeGreaterThan(before[i].width);
});

compare('#726 template typeface leaves explicit fonts intact', async context => {
    const { before, after, reader } = await templates(context, { fontFamily: 'besley', layout: { type: 'constrained' } });
    expect(after[0].font).toMatch(/Besley/);
    expect(after[0].font).not.toBe(before[0].font);
    expect(after[1].font).toMatch(/Manrope/);
    expect(after[1].font).toBe(before[1].font);
    for (const { font } of after.slice(0, 2)) {
        expect(await reader.evaluate(async family => (await document.fonts.load('16px ' + family)).length, font)).toBeGreaterThan(0);
    }
});

compare('#727 small template type preserves explicit size', async context => {
    const { before, after } = await templates(context, { fontSize: 'small', layout: { type: 'constrained' } });
    expect(after[0].size).toBeLessThan(before[0].size);
    expect(after[1].size).toBe(before[1].size);
    expect(after[1].size).toBeGreaterThan(after[0].size);
});

compare('#728 a custom page template can be assigned and reset without changing content', async context => {
    const { before, reset } = await templates(context, { layout: { type: 'constrained' } });
    expect(await reset()).toEqual(before);
});
