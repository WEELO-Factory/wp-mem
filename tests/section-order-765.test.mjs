import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import {
    HOME_SECTION_DEFAULTS,
    SIDEBAR_SECTION_DEFAULTS,
    areTreeSectionsContiguous,
    normalizeSectionOrder,
    orderSections,
    reorderSection,
    resolveDropPlacement,
    shouldIgnoreLongPressTarget,
    stepSection,
} from '../src/admin/section-order.mjs';

const frameCss = readFileSync(new URL('../assets/admin/frame.css', import.meta.url), 'utf8');
const workspaceJsx = readFileSync(new URL('../src/admin/workspace.jsx', import.meta.url), 'utf8');
const reorderJsx = readFileSync(new URL('../src/admin/reorder.jsx', import.meta.url), 'utf8');

function phpEval(code, input) {
    const out = execFileSync(
        'php',
        [
            '-r',
            `define('ABSPATH', true); require 'includes/section-order.php'; $input = json_decode(stream_get_contents(STDIN), true); ${code}`,
        ],
        { input: JSON.stringify(input), encoding: 'utf8' }
    );
    return JSON.parse(out);
}

test('#765 normalizeSectionOrder deduplicates valid IDs and appends remaining canonical defaults', () => {
    assert.deepEqual(normalizeSectionOrder(null, HOME_SECTION_DEFAULTS), HOME_SECTION_DEFAULTS);
    assert.deepEqual(
        normalizeSectionOrder(['databases', 'invalid', 'pages', 'databases', 42], HOME_SECTION_DEFAULTS),
        ['databases', 'pages', 'assignments', 'recents', 'favorites', 'posts']
    );
    assert.deepEqual(
        normalizeSectionOrder(['shared', 'personal'], SIDEBAR_SECTION_DEFAULTS),
        ['shared', 'personal', 'wikis', 'create', 'favorites', 'recents', 'databases']
    );
});

test('#765 reorderSection and stepSection preserve hidden sections while moving visible ones', () => {
    const order = ['assignments', 'recents', 'favorites', 'pages', 'posts', 'databases'];
    assert.deepEqual(reorderSection(order, 'pages', 'recents', 'before'), [
        'assignments',
        'pages',
        'recents',
        'favorites',
        'posts',
        'databases',
    ]);
    assert.deepEqual(reorderSection(order, 'recents', 'posts', 'after'), [
        'assignments',
        'favorites',
        'pages',
        'posts',
        'recents',
        'databases',
    ]);
    assert.equal(reorderSection(order, 'pages', 'pages', 'before'), order);

    const visible = ['recents', 'pages', 'posts'];
    assert.deepEqual(stepSection(order, visible, 'pages', -1), [
        'assignments',
        'pages',
        'recents',
        'favorites',
        'posts',
        'databases',
    ]);
    assert.deepEqual(stepSection(order, visible, 'pages', 1), [
        'assignments',
        'recents',
        'favorites',
        'posts',
        'pages',
        'databases',
    ]);
    assert.equal(stepSection(order, visible, 'recents', -1), order);
    assert.equal(stepSection(order, visible, 'posts', 1), order);
});

test('#765 orderSections and resolveDropPlacement compute accurate drop targets and skip no-op placements', () => {
    const items = [{ id: 'pages' }, { id: 'posts' }, { id: 'databases' }];
    assert.deepEqual(
        orderSections(items, ['databases', 'pages', 'posts']).map((i) => i.id),
        ['databases', 'pages', 'posts']
    );

    const rects = [
        { id: 'recents', top: 0, bottom: 100 },
        { id: 'pages', top: 120, bottom: 220 },
        { id: 'posts', top: 240, bottom: 340 },
    ];
    assert.deepEqual(resolveDropPlacement(rects, 'posts', 20), { targetId: 'recents', position: 'before' });
    assert.deepEqual(resolveDropPlacement(rects, 'posts', 130), { targetId: 'pages', position: 'before' });
    assert.equal(resolveDropPlacement(rects, 'posts', 200), null);
    assert.deepEqual(resolveDropPlacement(rects, 'recents', 310), { targetId: 'posts', position: 'after' });
    assert.equal(resolveDropPlacement(rects, 'recents', 140), null);
});

test('#765 areTreeSectionsContiguous and shouldIgnoreLongPressTarget guard DOM structure and interactive controls', () => {
    assert.equal(areTreeSectionsContiguous(['create', 'personal', 'shared', 'databases']), true);
    assert.equal(areTreeSectionsContiguous(['create', 'shared', 'personal', 'databases']), true);
    assert.equal(areTreeSectionsContiguous(['create', 'personal', 'databases']), true);
    assert.equal(areTreeSectionsContiguous(['create', 'personal', 'databases', 'shared']), false);

    assert.equal(shouldIgnoreLongPressTarget({ closest: (sel) => sel.includes('input') }), true);
    assert.equal(shouldIgnoreLongPressTarget({ closest: () => null }), false);
});

test('#765 PHP section-order validation rejects invalid fields, unknown IDs, and duplicates atomically', () => {
    const ok = phpEval(
        'echo json_encode(wp_mem_section_order_evaluate_update($input["current"], $input["update"]));',
        {
            current: { home: [], sidebar: [] },
            update: { home: ['databases', 'pages'] },
        }
    );
    assert.equal(ok.ok, true);
    assert.deepEqual(ok.order.home, ['databases', 'pages', 'assignments', 'recents', 'favorites', 'posts']);
    assert.deepEqual(ok.order.sidebar, SIDEBAR_SECTION_DEFAULTS);

    const dup = phpEval(
        'echo json_encode(wp_mem_section_order_evaluate_update($input["current"], $input["update"]));',
        {
            current: { home: HOME_SECTION_DEFAULTS, sidebar: SIDEBAR_SECTION_DEFAULTS },
            update: { sidebar: ['personal', 'personal'] },
        }
    );
    assert.equal(dup.ok, false);
    assert.equal(dup.code, 'wp_mem_section_order_duplicate_section');

    const badField = phpEval(
        'echo json_encode(wp_mem_section_order_evaluate_update($input["current"], $input["update"]));',
        {
            current: { home: HOME_SECTION_DEFAULTS, sidebar: SIDEBAR_SECTION_DEFAULTS },
            update: { userId: 2, home: ['pages'] },
        }
    );
    assert.equal(badField.ok, false);
    assert.equal(badField.code, 'wp_mem_section_order_unsupported_field');
});

test('#765 desktop drag affordance, mobile long-press touch styling, and workspace hooks are wired', () => {
    assert.match(workspaceJsx, /data-wm-reorder-list="home"/);
    assert.match(workspaceJsx, /data-wm-reorder-list="sidebar"/);
    assert.match(workspaceJsx, /\/section-order/);
    assert.match(reorderJsx, /LONG_PRESS_DELAY_MS/);
    assert.match(reorderJsx, /data-wm-drag-handle/);
    assert.match(frameCss, /\.wm-drag-handle\.components-button/);
    assert.match(frameCss, /\.wm-reorder-section\.wm-drop-before::before/);
    assert.match(frameCss, /@media\s*\(pointer:\s*coarse\)\s*\{[\s\S]*?\.wm-drag-handle\.components-button:not\(:focus-visible\)/);
});
