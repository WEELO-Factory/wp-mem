import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import setup from './e2e/setup.mjs';

let observations;
function result() {
    if (observations) return observations;
    const clean = setup();
    try {
        const root = process.env.WP_MEM_E2E_ROOT;
        const script = fileURLToPath(new URL('./integration/core-workflows.php', import.meta.url));
        observations = JSON.parse(execFileSync('php', [script], {
            cwd: root, env: { ...process.env, WP_MEM_E2E_STATE: root }, encoding: 'utf8',
        }));
        return observations;
    } finally {
        clean();
    }
}

test('#723 theme palette classes stay on their original paragraph', () => {
    assert.equal(result().colors, '<p class="has-base-color has-accent-3-background-color">Chosen</p><p>Default</p>');
});

test('#724 reader retains the column wrappers and list in source order', () => {
    assert.ok(result().styles.includes('wp-block-columns'));
    assert.match(result().columns, /wp-block-columns.*wp-block-column.*<li>Left<\/li>.*wp-block-column.*Right/);
});

test('#725 the full-width Content block has no constrained layout', () => {
    assert.equal(result().readerLayout.fullWidth, true);
    assert.equal(result().otherLayout.fullWidth, false);
    assert.match(result().wide, /alignfull/);
    assert.doesNotMatch(result().wide, /is-layout-constrained/);
    assert.match(result().wide, /Report/);
});

test('#726 a typeface preset decorates the Content wrapper', () => {
    assert.equal(result().readerLayout.fontFamily, 'besley');
    assert.equal(result().otherLayout.fontFamily, 'inter');
    assert.match(result().face, /has-besley-font-family.*Report/s);
});

test('#727 small typography decorates the Content wrapper', () => {
    assert.equal(result().readerLayout.fontSize, 'small');
    assert.equal(result().otherLayout.fontSize, 'medium');
    assert.match(result().small, /has-small-font-size.*Report/s);
});

test('#728 a template slug belongs to one page and reset leaves the body intact', () => {
    assert.equal(result().readerLayout.titleAfter, true);
    assert.equal(result().resetLayout.titleAfter, false);
    assert.deepEqual(result().resetLayout, result().otherLayout);
    assert.deepEqual(result().assigned, ['single-report', '']);
    assert.equal(result().reset[0], '');
    assert.match(result().reset[1], /<p>Report<\/p>/);
});

test('#729 the reader preserves the banner source, heading and following paragraph', () => {
    assert.ok(result().styles.includes('wp-block-cover'));
    assert.match(result().cover, /wp-block-cover.*cover\.png.*<h2>Title<\/h2><\/div><p>Next<\/p>/);
});

function readerBlock(type) {
    const { html, readerBlocks } = result().reader;
    const block = readerBlocks.find(entry => entry.type === type);
    assert.ok(block && html.includes('data-wp-mem-reader="' + block.slotId + '"'));
    return block;
}

test('#730 reader applies a validated block crop without accepting raw styles', () => {
    const { ratio, scale } = readerBlock('core/image');
    assert.deepEqual([ratio, scale], ['1', 'cover']);
    assert.equal(result().badCrop, null);
    assert.match(result().crop, /aligncenter.*photo\.png.*<figcaption>Legend<\/figcaption>/);
    assert.doesNotMatch(result().crop, /aspect-ratio|object-fit/);
});

test('#731 only a Math block supplies presentation MathML, without arbitrary attributes', () => {
    assert.equal(readerBlock('core/math').mathML, '<math><mfrac><mi>a</mi><mi>b</mi></mfrac></math>');
    assert.deepEqual(result().hiddenBlocks, []);
    assert.equal(result().math, '<p>Left</p><p>Right</p>');
});

test('#732 reader permits a native HTML disclosure', () => {
    assert.equal(result().details, '<details><summary>More</summary>Optional</details>');
});

test('#733 use panel labels and the saved tab index without accepting raw buttons', () => {
    assert.deepEqual(result().tabList, { labels: ['Time', 'Paper & pens'], active: 1 });
    assert.match(result().tabs, /Time.*Friday/);
    assert.doesNotMatch(result().tabs, /<button/);
});

test('#734 a reusable reference resolves to the current checklist', () => {
    assert.match(result().linked, /Chairs/);
});

test('#735 editing the source changes the linked copy only', () => {
    assert.match(result().updated, /Books/);
    assert.doesNotMatch(result().updated, /Chairs/);
    assert.match(result().detached, /Local/);
    assert.doesNotMatch(result().detached, /Books/);
});

test('#736 a player must match the saved provider and ID, and raw frames stay blocked', () => {
    const [valid, ...invalid] = result().players;
    assert.deepEqual(valid, { player: 'https://player.vimeo.com/video/76979871' });
    for (const player of invalid) assert.equal(player, null);
    assert.doesNotMatch(result().embed, /iframe/);
    assert.match(result().embed, /href="https:\/\/vimeo.com\/76979871">Source/);
});

test('#737 explicit publication permits public viewing until withdrawal', () => {
    assert.deepEqual(result().public, [true, false]);
    assert.equal(result().withdrawn, false);
});

test('#738 public links retain fragments while staff, locked and draft targets stay restricted', () => {
    assert.equal(result().home, true);
    assert.match(result().links[0], /href="[^"]+page_id=\d+#date">See dates<\/a>/);
    for (const link of result().links.slice(1)) assert.doesNotMatch(link, /href|data-id/);
    assert.equal(result().guestLookup, null);
});

test('#739 anonymous page navigation omits private pages', () => {
    assert.match(result().menu, />Front<\/a>/);
    assert.doesNotMatch(result().menu, /Staff/);
});

test('#740 Ipsum registers a multi-block page pattern with a portrait', () => {
    assert.ok(readerBlock('core/social-link').paths[0].startsWith('M'));
    assert.doesNotMatch(result().reader.html, /<svg/);
    assert.match(result().pattern, /wp:columns[\s\S]*wp:image[\s\S]*wp:heading/);
});

test('#741 navigation buttons keep all three destinations', () => {
    assert.match(result().buttons, /wp-block-button__link.*page_id=5.*example\.test\/form.*wordpress\.org/);
});

test('#742 draft REST access is denied to guests and read-only users', () => {
    assert.equal(result().draft, 401);
    assert.equal(result().denied, 403);
    assert.equal(result().title, 'Renamed');
});

test('#743 updating the page resource title preserves ID and body', () => {
    assert.deepEqual(result().renamed.slice(0, 2), [true, 'Renamed']);
    assert.match(result().renamed[2], /<p>Report<\/p>/);
});

test('#744 the connector registry is populated and settings are admin-only for these roles', () => {
    assert.ok(result().connectors.includes('openai'));
    assert.equal(result().manage[0], true);
    assert.equal(result().restricted[0], false);
});

test('#745 core allows an administrator to install plugins and denies a subscriber', () => {
    assert.equal(result().manage[1], true);
    assert.equal(result().restricted[1], false);
});
