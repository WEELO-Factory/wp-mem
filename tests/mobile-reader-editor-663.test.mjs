import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const documentPhp = fileURLToPath(new URL('../includes/document.php', import.meta.url));
const frameCssPath = fileURLToPath(new URL('../assets/admin/frame.css', import.meta.url));
const appearanceCssPath = fileURLToPath(new URL('../assets/admin/appearance.css', import.meta.url));

function readEmbedCssFromPhp() {
    const php = `
        define('ABSPATH', $argv[1] . '/');
        require $argv[2];
        echo wp_mem_document_embed_css();
    `;
    return execFileSync('php', ['-r', php, repoRoot, documentPhp], { encoding: 'utf8' });
}

test('#663 embedded editor CSS hides WordPress 7.2 back button and reclaims toolbar column', () => {
    const css = readEmbedCssFromPhp();
    const hiddenRule = css.match(/body\.wp-mem-embed #wpadminbar[\s\S]*?\{([^{}]*)\}/);
    assert.ok(hiddenRule, 'Expected embedded chrome hide rule');
    assert.match(hiddenRule[0], /body\.wp-mem-embed \.edit-post-fullscreen-mode-close/);
    assert.match(hiddenRule[0], /body\.wp-mem-embed \.edit-site-hub__back-button/);
    assert.match(hiddenRule[0], /body\.wp-mem-embed \.editor-header__back-button/);
    assert.match(hiddenRule[1], /display:\s*none\s*!important/);

    const toolbarRule = css.match(
        /body\.wp-mem-embed \.editor-header__back-button \+ \.editor-header__toolbar\s*\{([^{}]*)\}/,
    );
    assert.ok(toolbarRule, 'Expected toolbar grid-column rule when back button is hidden');
    assert.match(toolbarRule[1], /grid-column:\s*1\s*\/\s*3/);
});

test('#663 embedded editor CSS enforces 16px mobile inputs, safe-area inset, and landscape compactness', () => {
    const css = readEmbedCssFromPhp();

    const mobileInputsBlock = css.match(/@media\s*\(pointer:\s*coarse\),\s*\(max-width:\s*900px\)\s*\{([\s\S]*?)\n\}/);
    assert.ok(mobileInputsBlock, 'Expected mobile/touch media query in embedded editor CSS');
    for (const selector of [
        'input[type="text"]',
        'input[type="search"]',
        'input[type="email"]',
        'input[type="number"]',
        'input[type="date"]',
        'input[type="datetime-local"]',
        'input[type="url"]',
        'input[type="password"]',
        'select',
        'textarea',
    ]) {
        assert.ok(mobileInputsBlock[1].includes(selector), `Expected ${selector} in 16px mobile input rule`);
    }
    assert.match(mobileInputsBlock[1], /font-size:\s*max\(16px,\s*1em\)/);

    const safeAreaRule = css.match(
        /body\.wp-mem-embed \.interface-interface-skeleton__footer,\s*body\.wp-mem-embed \.interface-interface-skeleton__content\s*\{([^{}]*)\}/,
    );
    assert.ok(safeAreaRule, 'Expected safe-area rule on editor skeleton footer and content');
    assert.match(safeAreaRule[1], /padding-bottom:\s*env\(safe-area-inset-bottom,\s*0px\)/);

    const landscapeBlock = css.match(/@media\s*\(max-height:\s*500px\)\s*\{([\s\S]*?)\n\}/);
    assert.ok(landscapeBlock, 'Expected short-landscape media query in embedded editor CSS');
    assert.match(landscapeBlock[1], /\.interface-interface-skeleton\s*\{[^}]*overflow:\s*hidden/);
    assert.match(landscapeBlock[1], /\.editor-header\s*\{[^}]*height:\s*48px/);
});

test('#663 wp_mem_document_enqueue_embed_assets attaches wp_mem_document_embed_css inline style', () => {
    const php = `
        define('ABSPATH', $argv[1] . '/');
        define('WP_MEM_DIR', $argv[1] . '/');
        define('WP_MEM_URL', 'https://example.test/wp-content/plugins/wp-mem/');
        $inline_styles = array();
        function trailingslashit($s) { return rtrim((string) $s, '/') . '/'; }
        function wp_mem_version() { return '0.0.21'; }
        function is_admin() { return true; }
        function wp_doing_ajax() { return false; }
        function wp_doing_cron() { return false; }
        function is_network_admin() { return false; }
        function wp_unslash($v) { return $v; }
        function sanitize_key($v) { return strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string) $v)); }
        function absint($v) { return abs((int) $v); }
        function wp_register_style() {}
        function wp_enqueue_style() {}
        function wp_enqueue_script() {}
        function wp_add_inline_script() {}
        function wp_json_encode($v) { return json_encode($v); }
        function wp_add_inline_style($handle, $css) {
            global $inline_styles;
            $inline_styles[$handle] = $css;
        }
        $_GET['wp_mem_embed'] = '1';
        $_GET['post_type'] = 'page';
        $pagenow = 'post-new.php';
        require $argv[2];
        wp_mem_document_enqueue_embed_assets();
        echo json_encode(array(
            'matches' => ($inline_styles['wp-mem-document-embed'] ?? '') === wp_mem_document_embed_css(),
            'css' => $inline_styles['wp-mem-document-embed'] ?? '',
        ));
    `;
    const result = JSON.parse(execFileSync('php', ['-r', php, repoRoot, documentPhp], { encoding: 'utf8' }));
    assert.equal(result.matches, true);
    assert.match(result.css, /body\.wp-mem-embed \.editor-header__back-button/);
});

test('#663 frame and appearance CSS scroll reader tables horizontally without crushing words and polish mobile reader controls', () => {
    const frameCss = readFileSync(frameCssPath, 'utf8');
    const appearanceCss = readFileSync(appearanceCssPath, 'utf8');

    const blockTableRule = frameCss.match(/#wm-content \.wm-doc-body \.wp-block-table\s*\{([^{}]*)\}/);
    assert.ok(blockTableRule, 'Expected .wp-block-table scroll rule in frame.css');
    assert.match(blockTableRule[1], /overflow-x:\s*auto/);
    assert.match(blockTableRule[1], /-webkit-overflow-scrolling:\s*touch/);
    assert.match(blockTableRule[1], /max-width:\s*100%/);
    assert.equal(blockTableRule[1].includes('margin-inline: 0'), false);
    assert.match(
        frameCss,
        /:where\(#wm-content \.wm-doc-body \.wp-block-table:not\(\.aligncenter, \.alignleft, \.alignright\)\)\s*\{\s*margin-inline:\s*0;/,
    );

    const bareTableRule = frameCss.match(
        /#wm-content \.wm-doc-body table:not\(\.wp-block-table table, \[data-wp-mem-embed-db\] table, \.dataviews-view-table, \.widefat\)\s*\{([^{}]*)\}/,
    );
    assert.ok(bareTableRule, 'Expected bare table scroll rule excluding embedded databases in frame.css');
    assert.match(bareTableRule[1], /display:\s*block/);
    assert.match(bareTableRule[1], /overflow-x:\s*auto/);
    assert.match(bareTableRule[1], /max-width:\s*100%/);

    const cellWrapRule = frameCss.match(
        /#wm-content \.wm-doc-body table:not\(\[data-wp-mem-embed-db\] table, \.dataviews-view-table, \.widefat\) :is\(th, td\)\s*\{([^{}]*)\}/,
    );
    assert.ok(cellWrapRule, 'Expected table cell wrap rule excluding embedded databases in frame.css');
    assert.match(cellWrapRule[1], /overflow-wrap:\s*break-word/);
    assert.match(cellWrapRule[1], /word-break:\s*normal/);

    const mobileBlocks = [
        ...frameCss.matchAll(/@media\s*\(pointer:\s*coarse\),\s*\(max-width:\s*900px\)\s*\{([\s\S]*?)\n\}/g),
    ];
    assert.ok(mobileBlocks.length > 0, 'Expected mobile media block in frame.css');
    const mobileCss = mobileBlocks.map((m) => m[1]).join('\n');
    assert.match(mobileCss, /table\.has-fixed-layout\s*\{[^}]*table-layout:\s*auto/);
    assert.match(
        mobileCss,
        /table:not\(\[data-wp-mem-embed-db\] table, \.dataviews-view-table, \.widefat\) :is\(th, td\)\s*\{[^}]*min-width:\s*6\.5rem/,
    );
    assert.match(mobileCss, /\.wm-code-block__bar \.components-button\s*\{[^}]*min-height:\s*36px/);
    assert.match(mobileCss, /\.wm-wiki-bar\s*\{[^}]*max-width:\s*100%/);
    assert.match(mobileCss, /\.wm-initial-access-preview \.components-notice/);

    assert.match(
        appearanceCss,
        /\.wm-doc-body table:not\(\[data-wp-mem-embed-db\] table, \.dataviews-view-table, \.widefat\)/,
    );
});
