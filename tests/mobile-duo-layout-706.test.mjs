import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import {
    SIDEBAR_DRAWER_BREAKPOINT,
    SIDEBAR_DRAWER_LANDSCAPE_MAX_HEIGHT,
    SIDEBAR_DRAWER_LANDSCAPE_MAX_WIDTH,
    SIDEBAR_DRAWER_MEDIA_QUERY,
    computeSafeAreaTrim,
    isSidebarDrawerViewport,
} from '../src/admin/responsive.mjs';

const frameCss = readFileSync(new URL('../assets/admin/frame.css', import.meta.url), 'utf8');
const workspaceJsx = readFileSync(new URL('../src/admin/workspace.jsx', import.meta.url), 'utf8');
const databasesJsx = readFileSync(new URL('../src/admin/databases.jsx', import.meta.url), 'utf8');
const dataviewsJsx = readFileSync(new URL('../scripts/dataviews/workspace.jsx', import.meta.url), 'utf8');

test('#706 isSidebarDrawerViewport keeps persistent sidebar on open Duo viewports and drawer on closed or short landscape phones', () => {
    assert.equal(SIDEBAR_DRAWER_BREAKPOINT, 600);
    assert.equal(SIDEBAR_DRAWER_LANDSCAPE_MAX_WIDTH, 900);
    assert.equal(SIDEBAR_DRAWER_LANDSCAPE_MAX_HEIGHT, 500);
    assert.equal(
        SIDEBAR_DRAWER_MEDIA_QUERY,
        '(max-width: 600px), (max-width: 900px) and (max-height: 500px)',
    );

    for (const [width, height, label] of [
        [375, 667, 'iPhone SE portrait'],
        [382, 678, 'iPhone Duo closed Safari'],
        [402, 874, 'iPhone 18 Pro portrait'],
        [440, 956, 'iPhone 18 Pro Max portrait'],
        [466, 678, 'iPhone Duo closed full'],
        [667, 375, 'iPhone SE landscape'],
        [874, 402, 'iPhone 18 Pro landscape'],
    ]) {
        assert.equal(isSidebarDrawerViewport(width, height), true, `Expected drawer mode on ${label}`);
    }

    for (const [width, height, label] of [
        [626, 890, 'iPhone Duo open portrait (narrow)'],
        [669, 951, 'iPhone Duo open portrait'],
        [867, 669, 'iPhone Duo open landscape Safari'],
        [890, 626, 'iPhone Duo open landscape'],
        [951, 669, 'iPhone Duo open full'],
        [956, 440, 'iPhone 18 Pro Max landscape'],
        [1024, 768, 'iPad landscape'],
        [1280, 800, 'Desktop'],
    ]) {
        assert.equal(isSidebarDrawerViewport(width, height), false, `Expected persistent sidebar on ${label}`);
    }

    assert.equal(isSidebarDrawerViewport(0, 678), false);
    assert.equal(isSidebarDrawerViewport(Number.NaN, 678), false);
    assert.equal(isSidebarDrawerViewport(800, 0), false);
});

test('#706 computeSafeAreaTrim cancels double-counted inline safe areas on side-rail viewports while preserving edge-to-edge clearance', () => {
    assert.deepEqual(
        computeSafeAreaTrim({ vwWidth: 466, rootLeft: 0, rootWidth: 382, rawLeft: 0, rawRight: 84 }),
        { left: 0, right: 84 },
        'Closed Duo Safari trims already-inset right rail',
    );
    assert.deepEqual(
        computeSafeAreaTrim({ vwWidth: 951, rootLeft: 0, rootWidth: 867, rawLeft: 0, rawRight: 84 }),
        { left: 0, right: 84 },
        'Open Duo Safari trims already-inset right rail',
    );
    assert.deepEqual(
        computeSafeAreaTrim({ vwWidth: 466, rootLeft: 0, rootWidth: 382, rawLeft: 84, rawRight: 0 }),
        { left: 84, right: 0 },
        'Rotated Duo trims already-inset left rail',
    );
    assert.deepEqual(
        computeSafeAreaTrim({ vwWidth: 466, rootLeft: 84, rootWidth: 382, rawLeft: 84, rawRight: 0 }),
        { left: 84, right: 0 },
        'Shifted root left offset trims matching left safe area',
    );
    assert.deepEqual(
        computeSafeAreaTrim({ vwWidth: 874, rootLeft: 0, rootWidth: 874, rawLeft: 59, rawRight: 59 }),
        { left: 0, right: 0 },
        'Edge-to-edge landscape iPhone preserves full left and right safe areas',
    );
    assert.deepEqual(
        computeSafeAreaTrim({ vwWidth: 466, rootLeft: 0, rootWidth: 466, rawLeft: 0, rawRight: 84 }),
        { left: 0, right: 0 },
        'Edge-to-edge standalone Duo PWA preserves hardware right safe area',
    );
    assert.deepEqual(
        computeSafeAreaTrim({ vwWidth: 1280, rootLeft: 0, rootWidth: 1280, rawLeft: 0, rawRight: 0 }),
        { left: 0, right: 0 },
        'Desktop has zero trim',
    );
    assert.deepEqual(computeSafeAreaTrim({}), { left: 0, right: 0 });
});

test('#706 stylesheet and workspace wire start-edge slide-in drawer, centered modal safe-area symmetry, and database view polish', () => {
    assert.match(workspaceJsx, /SIDEBAR_DRAWER_MEDIA_QUERY/);
    assert.match(workspaceJsx, /computeSafeAreaTrim/);
    assert.match(workspaceJsx, /--wm-safe-trim-left/);
    assert.match(workspaceJsx, /--wm-safe-trim-right/);

    assert.match(frameCss, /@keyframes\s+wm-sidebar-drawer-in\s*\{[\s\S]*?translateX\(-100%\)/);
    assert.match(frameCss, /@keyframes\s+wm-sidebar-drawer-in-rtl\s*\{[\s\S]*?translateX\(100%\)/);
    assert.match(frameCss, /\.components-modal__screen-overlay\.is-animating-out\s+\.wm-sidebar-modal\.components-modal__frame\s*\{[^}]*animation-name:\s*components-modal__disappear-animation,\s*wm-sidebar-drawer-out;/);
    assert.match(frameCss, /\[dir="rtl"\]\s+\.components-modal__screen-overlay\.is-animating-out\s+\.wm-sidebar-modal\.components-modal__frame\s*\{[^}]*animation-name:\s*components-modal__disappear-animation,\s*wm-sidebar-drawer-out-rtl;/);
    assert.match(frameCss, /\.components-modal__screen-overlay:has\(>\s*\.wm-sidebar-modal\)\s*\{[^}]*justify-content:\s*flex-start;/);
    assert.match(frameCss, /\.wm-sidebar-modal\.components-modal__frame\s*\{[^}]*height:\s*100%;[^}]*animation-name:\s*wm-sidebar-drawer-in;/s);
    assert.match(frameCss, /@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{[\s\S]*?\.wm-sidebar-modal\.components-modal__frame[\s\S]*?animation:\s*none;/);
    assert.match(frameCss, /@media\s*\(min-width:\s*600px\)\s*\{[\s\S]*?\.components-modal__frame:not\(\.is-full-screen\):not\(\.wm-sidebar-modal\)\s*\{[^}]*padding-inline-start:\s*0;[^}]*padding-inline-end:\s*0;/s);

    assert.match(frameCss, /#wm-content\s+\.wm-database\s*\{[^}]*container-type:\s*inline-size;[^}]*container-name:\s*wm-database;/s);
    assert.match(frameCss, /@container\s+wm-database\s*\(max-width:\s*780px\)/);
    assert.match(frameCss, /@container\s+wm-database\s*\(max-width:\s*640px\)/);
    assert.match(frameCss, /@container\s+wm-database\s*\(max-width:\s*560px\)/);
    assert.match(frameCss, /\.wm-gallery-preview\.components-button\.is-link/);
    assert.match(dataviewsJsx, /className="wm-gallery-preview"/);
    assert.match(dataviewsJsx, /className="wm-db-custom-actions"/);
    assert.match(databasesJsx, /className="wm-calendar-nav"\s+expanded=\{false\}/);
    assert.match(databasesJsx, /data-today=\{day\.iso === todayIso \? 'true' : undefined\}/);
});
