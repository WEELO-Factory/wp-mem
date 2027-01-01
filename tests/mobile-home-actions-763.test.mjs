import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const frameCss = readFileSync(new URL('../assets/admin/frame.css', import.meta.url), 'utf8');
const workspaceJsx = readFileSync(new URL('../src/admin/workspace.jsx', import.meta.url), 'utf8');

test('#763 Home renders wm-home-screen container, wm-home-actions row, and accessible shortenable Search button', () => {
    assert.match(workspaceJsx, /className="wm-screen wm-home-screen"/);
    assert.match(workspaceJsx, /className="wm-home-actions"/);
    assert.match(workspaceJsx, /className="has-text wm-home-search-action"/);
    assert.match(workspaceJsx, /aria-label=\{searchLabels\.workspace\}/);
    assert.match(workspaceJsx, /className="wm-home-action-suffix"/);
});

test('#763 frame.css keeps three Home action buttons on one row inside narrow containers and shortens Search label', () => {
    assert.match(
        frameCss,
        /#wm-content\s+\.wm-screen\.wm-home-screen\s*\{[^}]*container-type:\s*inline-size;[^}]*container-name:\s*wm-home;/s,
    );
    assert.match(
        frameCss,
        /@container\s+wm-home\s*\(max-width:\s*480px\)\s*\{[\s\S]*?#wm-content\s+\.wm-home-actions:has\(>\s*:nth-child\(3\)\)\s*\{[^}]*flex-wrap:\s*nowrap;/s,
    );
    assert.match(
        frameCss,
        /@container\s+wm-home\s*\(max-width:\s*480px\)\s*\{[\s\S]*?#wm-content\s+\.wm-home-actions:has\(>\s*:nth-child\(3\)\)\s+\.wm-home-action-suffix\s*\{\s*display:\s*none;\s*\}/s,
    );
});
