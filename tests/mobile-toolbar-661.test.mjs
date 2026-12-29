import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    COMPACT_BREAKPOINT,
    compactActionLabel,
    isCompactWidth,
    shouldCloseCompactOptions,
} from '../src/admin/responsive.mjs';

const frameCss = readFileSync(fileURLToPath(new URL('../assets/admin/frame.css', import.meta.url)), 'utf8');
const workspaceSource = readFileSync(fileURLToPath(new URL('../src/admin/workspace.jsx', import.meta.url)), 'utf8');
const transferSource = readFileSync(fileURLToPath(new URL('../src/admin/transfer.jsx', import.meta.url)), 'utf8');
const documentSource = readFileSync(fileURLToPath(new URL('../src/admin/document.jsx', import.meta.url)), 'utf8');

test('#661 compactActionLabel exposes visible text only on compact viewports', () => {
    assert.equal(compactActionLabel(true, 'Pin to favorites'), 'Pin to favorites');
    assert.equal(compactActionLabel(true, 'Find in page'), 'Find in page');
    assert.equal(compactActionLabel(true, 'Open native editor'), 'Open native editor');
    assert.equal(compactActionLabel(true, 'Export and history'), 'Export and history');
    assert.equal(compactActionLabel(true, 'Export'), 'Export');
    assert.equal(compactActionLabel(false, 'Pin to favorites'), undefined);
    assert.equal(compactActionLabel(false, 'Export and history'), undefined);
    assert.equal(compactActionLabel(true, ''), undefined);
});

test('#661 shouldCloseCompactOptions closes for direct buttons and links but preserves submenu toggles', () => {
    const makeNode = (tag, attrs = {}) => ({
        tag,
        hasAttribute: (name) => Object.hasOwn(attrs, name),
        closest(selector) {
            if (selector.includes(tag)) return this;
            return null;
        },
    });

    assert.equal(shouldCloseCompactOptions(makeNode('button')), true);
    assert.equal(shouldCloseCompactOptions(makeNode('a')), true);
    assert.equal(shouldCloseCompactOptions(makeNode('button', { 'aria-haspopup': 'true' })), false);
    assert.equal(shouldCloseCompactOptions(makeNode('span')), false);
    assert.equal(shouldCloseCompactOptions(null), false);
});

test('#661 isCompactWidth classifies target mobile and landscape viewports below desktop breakpoint', () => {
    assert.equal(COMPACT_BREAKPOINT, 900);
    for (const width of [375, 402, 440, 466, 626, 874, 900]) {
        assert.equal(isCompactWidth(width), true, `Expected ${width}px to be compact`);
    }
    for (const width of [901, 1024, 1280, 1440]) {
        assert.equal(isCompactWidth(width), false, `Expected ${width}px to be desktop`);
    }
});

test('#661 frame.css defines compact single-row breadcrumbs, scrollable full-width page actions, and responsive Find bar', () => {
    assert.match(frameCss, /#wm-breadcrumbs\.wm-breadcrumbs--compact\s*\{[^}]*flex-wrap:\s*nowrap/s);
    assert.match(frameCss, /#wm-breadcrumbs\.wm-breadcrumbs--compact\s*\{[^}]*overflow-x:\s*auto/s);
    assert.match(frameCss, /\.wm-page-actions--compact\s*\{[^}]*max-height:\s*calc\(100dvh - 80px\)/s);
    assert.match(frameCss, /\.wm-page-actions--compact\s*\{[^}]*overflow-y:\s*auto/s);
    assert.match(frameCss, /\.wm-page-actions--compact\s+\.components-button\s*\{[^}]*width:\s*100%/s);
    assert.match(frameCss, /\.wm-page-actions--compact\s+\.components-button\s*\{[^}]*justify-content:\s*flex-start/s);
    assert.match(frameCss, /\.wm-page-actions--compact\s+\.components-button\s*\{[^}]*white-space:\s*nowrap/s);
    assert.match(frameCss, /\.wm-page-actions--compact\s+\.components-button\s*\{[^}]*min-height:\s*36px/s);
    assert.match(frameCss, /#wm-content\s+\.wm-find\s+\.components-search-control\s*\{[^}]*flex:\s*1 1 140px/s);
    assert.match(frameCss, /#wm-content\s+\.wm-find\s+\[role="status"\]\s*\{[^}]*white-space:\s*nowrap/s);
    assert.match(frameCss, /#wm-content\s+\.wm-find\s*>\s*\.components-button\s*\{[^}]*min-width:\s*36px/s);
    assert.match(frameCss, /#wm-content\s+\.wm-find\s*>\s*\.components-button\s*\{[^}]*min-height:\s*36px/s);
});

test('#661 workspace, transfer, and document wire compact labels and popover dismissal on action, dialog, and route change', () => {
    assert.match(workspaceSource, /<TransferActions\s+onAction=\{onAction\}\s*\/>/);
    assert.match(workspaceSource, /if \(dialog\) closeOptionsRef\.current\?\.\(\)/);
    assert.match(workspaceSource, /\[route\.generation\]/);
    assert.match(workspaceSource, /className=\{compact \? 'wm-breadcrumbs--compact' : undefined\}/);
    assert.match(transferSource, /text=\{compactActionLabel\(compact, label\)\}/);
    assert.match(transferSource, /if \(onAction\)/);
    assert.match(documentSource, /compactActionLabel\(compact, 'Find in page'\)/);
    assert.match(documentSource, /compactActionLabel\(compact, 'Open native editor'\)/);
});
