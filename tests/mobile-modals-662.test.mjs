import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const frameCss = readFileSync(join(repoRoot, 'assets', 'admin', 'frame.css'), 'utf8');
const workspaceJsx = readFileSync(join(repoRoot, 'src', 'admin', 'workspace.jsx'), 'utf8');

function extractMediaBlock(css, mediaHeader) {
    const blocks = [];
    let cursor = 0;
    while (true) {
        const start = css.indexOf(mediaHeader, cursor);
        if (start === -1) break;
        const openBrace = css.indexOf('{', start);
        assert.notEqual(openBrace, -1);
        let depth = 0;
        let end = -1;
        for (let i = openBrace; i < css.length; i += 1) {
            if (css[i] === '{') depth += 1;
            else if (css[i] === '}') {
                depth -= 1;
                if (depth === 0) {
                    end = i;
                    break;
                }
            }
        }
        assert.notEqual(end, -1, `Unterminated media query ${mediaHeader}`);
        blocks.push(css.slice(openBrace + 1, end));
        cursor = end + 1;
    }
    assert.ok(blocks.length > 0, `Expected media query ${mediaHeader}`);
    return blocks.join('\n');
}

test('#662 frame stylesheet prevents iOS Safari auto-zoom on coarse pointers and <= 900px viewports', () => {
    const block = extractMediaBlock(frameCss, '@media (pointer: coarse), (max-width: 900px)');
    assert.match(block, /\.wp-mem-ready\s+:is\(#wp-mem-root,\s*\.components-modal__frame,\s*\.components-popover\)/);
    assert.match(block, /input:not\(\[type="checkbox"\],\s*\[type="radio"\],\s*\[type="range"\],\s*\[type="submit"\],\s*\[type="button"\],\s*\[type="file"\],\s*\[type="hidden"\]\)/);
    assert.match(block, /\bselect,/);
    assert.match(block, /\btextarea,/);
    for (const cls of [
        '.components-text-control__input',
        '.components-select-control__input',
        '.components-textarea-control__input',
        '.components-search-control__input',
        '.components-input-control__input',
    ]) {
        assert.ok(block.includes(cls), `Expected ${cls} in mobile input font-size selector`);
    }
    assert.match(block, /font-size:\s*max\(16px,\s*1em\);/);
});

test('#662 AccountMenu, AppearanceMenu, and PersonalInfo popovers enable flip and shift (with resize disabled so shift works) and constrain scroll height', () => {
    const accountMatch = workspaceJsx.match(/function AccountMenu[\s\S]*?popoverProps=\{\{([^}]+)\}\}/);
    assert.ok(accountMatch, 'Expected AccountMenu popoverProps');
    for (const prop of ['flip: true', 'resize: false', 'shift: true']) {
        assert.ok(accountMatch[1].includes(prop), `Expected AccountMenu popoverProps to include ${prop}`);
    }

    const appearanceMatch = workspaceJsx.match(/function AppearanceMenu[\s\S]*?popoverProps=\{\{([^}]+)\}\}/);
    assert.ok(appearanceMatch, 'Expected AppearanceMenu popoverProps');
    for (const prop of ['flip: true', 'resize: false', 'shift: true']) {
        assert.ok(appearanceMatch[1].includes(prop), `Expected AppearanceMenu popoverProps to include ${prop}`);
    }

    const personalMatch = workspaceJsx.match(/function PersonalInfo[\s\S]*?popoverProps=\{\{([^}]+)\}\}/);
    assert.ok(personalMatch, 'Expected PersonalInfo popoverProps');
    for (const prop of ['flip: true', 'resize: false', 'shift: true']) {
        assert.ok(personalMatch[1].includes(prop), `Expected PersonalInfo popoverProps to include ${prop}`);
    }

    const modalPopoverRule = frameCss.match(/\.wm-sidebar-modal\s+\.components-popover__content\s*\{([^}]+)\}/);
    assert.ok(modalPopoverRule, 'Expected .wm-sidebar-modal .components-popover__content rule');
    assert.match(modalPopoverRule[1], /max-height:\s*calc\(100dvh\s*-\s*88px\);/);
    assert.match(modalPopoverRule[1], /overflow-y:\s*auto;/);
    assert.match(modalPopoverRule[1], /overscroll-behavior:\s*contain;/);
});

test('#662 short landscape modal rules use full usable height and smooth scrolling', () => {
    const block = extractMediaBlock(frameCss, '@media (max-height: 500px)');
    assert.match(block, /\.wp-mem-ready\s+\.components-modal__frame:not\(\.is-full-screen\):not\(\.wm-sidebar-modal\)\s*\{[^}]*max-height:\s*calc\(100dvh\s*-\s*max\(16px,\s*env\(safe-area-inset-top,\s*0px\)\)\s*-\s*env\(safe-area-inset-bottom,\s*0px\)\);[^}]*margin-block-start:\s*env\(safe-area-inset-top,\s*0px\);/);
    assert.match(block, /\.wp-mem-ready\s+\.components-modal__frame:not\(\.wm-sidebar-modal\)\s+\.components-modal__header\s*\{[^}]*height:\s*52px;/);
    assert.match(block, /\.wp-mem-ready\s+\.components-modal__frame:not\(\.wm-sidebar-modal\)\s+\.components-modal__content\s*\{[^}]*margin-top:\s*52px;[^}]*overflow-y:\s*auto;[^}]*overscroll-behavior:\s*contain;/);
    assert.match(block, /\.wp-mem-ready\s+\.wm-sidebar-modal\.components-modal__frame\s*\{[^}]*max-height:\s*100%;[^}]*height:\s*100%;/);
    assert.match(block, /\.wm-sidebar-modal\s+#wm-sidebar\s+\.wm-site\s*\{[^}]*min-height:\s*0;/);
    assert.match(block, /\.wm-sidebar-modal\s+\.wm-destinations\s*\{[^}]*min-height:\s*80px;/);
});

test('#662 mobile sidebar touch targets meet 36px minimum without altering desktop rules', () => {
    assert.match(
        frameCss,
        /\.wm-sidebar-modal\s+#wm-sidebar\s+:is\([\s\S]*?\[data-wm-action="tree-toggle"\][\s\S]*?\.wm-personal-info\s+button[\s\S]*?\.components-dropdown-menu__toggle[\s\S]*?\)\s*\{[^}]*min-width:\s*36px;[^}]*min-height:\s*36px;/,
    );
    const mobileBlock = extractMediaBlock(frameCss, '@media (pointer: coarse), (max-width: 900px)');
    assert.match(
        mobileBlock,
        /#wm-sidebar\s+:is\([\s\S]*?\[data-wm-action="tree-toggle"\][\s\S]*?\.wm-personal-info\s+button[\s\S]*?\.components-dropdown-menu__toggle[\s\S]*?\)\s*\{[^}]*min-width:\s*36px;[^}]*min-height:\s*36px;/,
    );
});
