import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const frameCss = readFileSync(new URL('../assets/admin/frame.css', import.meta.url), 'utf8');
const databasesJsx = readFileSync(new URL('../src/admin/databases.jsx', import.meta.url), 'utf8');

function extractAtRuleBlock(css, marker) {
    const start = css.indexOf(marker);
    assert.notEqual(start, -1, `Expected ${marker} block in frame.css`);
    const open = css.indexOf('{', start);
    assert.notEqual(open, -1);
    let depth = 0;
    for (let i = open; i < css.length; i += 1) {
        if (css[i] === '{') depth += 1;
        else if (css[i] === '}') {
            depth -= 1;
            if (depth === 0) return css.slice(open + 1, i);
        }
    }
    assert.fail(`Unclosed ${marker} block in frame.css`);
}

function extractMediaBlock(css, condition) {
    return extractAtRuleBlock(css, `@media ${condition}`);
}

test('#664 database container uses responsive clamp padding and min-width containment', () => {
    assert.match(frameCss, /#wm-content\s+\.wm-database\s*\{[^}]*padding:\s*clamp\(12px,\s*3%,\s*24px\);/s);
    assert.match(frameCss, /#wm-content\s+\.wm-database\s*>\s*\[aria-busy\]\s*\{\s*min-width:\s*0;\s*\}/);
});

test('#664 DataViews table un-sticks actions column and hides fade pseudo-elements only on narrow viewports or narrow database panes', () => {
    const narrowBlock = extractMediaBlock(frameCss, '(max-width: 600px)');
    const narrowContainerBlock = extractAtRuleBlock(frameCss, '@container wm-database (max-width: 560px)');
    assert.match(narrowBlock, /#wm-content\s+\.dataviews-layout__container\s*\{[^}]*overflow-x:\s*auto;[^}]*-webkit-overflow-scrolling:\s*touch;/s);
    assert.match(narrowBlock, /#wm-content\s+\.dataviews-view-table\s+tr\s*>\s*td\.dataviews-view-table__actions-column[\s\S]*?position:\s*static;/);
    assert.match(narrowBlock, /\.dataviews-view-table__actions-column::before[\s\S]*?display:\s*none;/);
    assert.match(narrowBlock, /#wm-content\s+\.dataviews-view-table\s+td,[\s\S]*?padding-inline:\s*var\(--wpds-dimension-padding-sm,\s*8px\);/);
    assert.match(narrowContainerBlock, /#wm-content\s+\.dataviews-view-table\s+tr\s*>\s*td\.dataviews-view-table__actions-column[\s\S]*?position:\s*static;/);

    const outsideNarrow = frameCss.replace(narrowBlock, '').replace(narrowContainerBlock, '');
    assert.doesNotMatch(outsideNarrow, /dataviews-view-table__actions-column/);
});

test('#664 board and calendar enable touch scrolling and responsive narrow sizing while keeping DOM structure', () => {
    assert.match(
        frameCss,
        /#wm-content\s+\.wm-board\s*\{[^}]*-webkit-overflow-scrolling:\s*touch;[^}]*scroll-snap-type:\s*x\s+proximity;[^}]*scroll-padding-inline:\s*2px;/s
    );
    assert.match(
        frameCss,
        /#wm-content\s+\.wm-calendar\s*\{[^}]*grid-template-columns:\s*repeat\(7,\s*minmax\(112px,\s*1fr\)\);[^}]*-webkit-overflow-scrolling:\s*touch;/s
    );

    const narrowBlock = extractMediaBlock(frameCss, '(max-width: 600px)');
    assert.match(
        narrowBlock,
        /#wm-content\s+\.wm-board\s*>\s*section\s*\{[^}]*flex:\s*0\s+0\s+min\(82vw,\s*300px\);[^}]*scroll-snap-align:\s*start;/s
    );
    assert.match(
        narrowBlock,
        /#wm-content\s+\.wm-calendar\s*\{[^}]*grid-template-columns:\s*repeat\(7,\s*minmax\((?:88|92)px,\s*1fr\)\);/s
    );
});

test('#664 compact and coarse pointer viewports enforce 36px minimum touch targets for small database controls', () => {
    const touchBlock = extractMediaBlock(frameCss, '(pointer: coarse), (max-width: 900px)');
    assert.match(touchBlock, /#wm-content\s+\.wm-board\s+\.components-button\.is-small:not\(\.is-link\)/);
    assert.match(touchBlock, /#wm-content\s+\.wm-calendar\s+\.components-button\.is-small:not\(\.is-link\)/);
    assert.match(touchBlock, /#wm-content\s+\.wm-cell-edit\.components-button/);
    assert.match(touchBlock, /min-height:\s*36px;/);
    assert.match(touchBlock, /min-width:\s*36px;/);
});

test('#664 property edit popover constrains min-width and max-width inside mobile viewports', () => {
    assert.match(
        frameCss,
        /\.wm-property\s*\{[^}]*min-width:\s*min\(260px,\s*calc\(100vw\s*-\s*32px\)\);[^}]*max-width:\s*calc\(100vw\s*-\s*24px\);[^}]*box-sizing:\s*border-box;/s
    );
});

test('#664 classic table fallback wraps widefat tables and database forms/cards wrap flex rows cleanly', () => {
    assert.match(frameCss, /\.wm-table-wrap\s*\{[^}]*overflow-x:\s*auto;[^}]*-webkit-overflow-scrolling:\s*touch;/s);
    assert.match(databasesJsx, /<div className="wm-table-wrap">\s*<table className="widefat striped">/);
    assert.match(databasesJsx, /<CardHeader wrap gap=\{2\}>/);
    assert.match(databasesJsx, /<Flex key=\{field\.id\} className="wm-record-prop-row" wrap gap=\{2\} align="center" justify="space-between">/);
    assert.match(databasesJsx, /<Flex wrap gap=\{2\}>\s*<h1>Databases<\/h1>/);
    assert.match(databasesJsx, /<Flex\s+key=\{record\.id\}\s+className="wm-member-row wm-calendar-undated-row"\s+wrap\s+gap=\{2\}\s+align="center"\s+justify="space-between"\s+\{\.\.\.draggable\(record\)\}\s*>/);
    assert.match(databasesJsx, /<Flex key=\{field\.id\} wrap gap=\{2\} align="center" className="wm-member-row">/);
    assert.match(databasesJsx, /<Flex key=\{t\.id\} wrap gap=\{2\} align="center">/);
    assert.match(databasesJsx, /<Flex wrap gap=\{2\} align="center">\s*<strong>Editing “\{editingTemplate\.name\}”<\/strong>/);
});
