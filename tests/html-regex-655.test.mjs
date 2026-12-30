import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { WORDPRESS_ARCHIVE, extract } from './e2e/setup.mjs';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint-html-regex.php');
const baselinePath = join(rootDir, 'tests', 'support', 'html-regex-baseline.json');

function runLint(args = []) {
    return spawnSync('php', [lintScript, ...args], {
        cwd: rootDir,
        encoding: 'utf8',
    });
}

function withTempPhpFile(contents, fn) {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-html-regex-'));
    const file = join(dir, 'sample.php');
    writeFileSync(file, contents, 'utf8');
    try {
        return fn(file);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
}

function runPhp(script, args = []) {
    return spawnSync('php', ['-r', script, ...args], {
        cwd: rootDir,
        encoding: 'utf8',
    });
}

test('#655 HTML regex lint passes on includes after the Tag Processor replacements', () => {
    const result = runLint([]);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /HTML regex lint passed/);
});

test('#655 HTML regex lint fails when a new HTML tag regex is added and names WP_HTML_Tag_Processor', () => {
    withTempPhpFile(`<?php
function wp_mem_sample_html( string $html ): bool {
    return (bool) preg_match( '/<div\\b[^>]*>/i', $html );
}
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /WP_HTML_Tag_Processor/);
        assert.match(result.stderr, /preg_match/);
    });
});

test('#655 HTML regex lint still fails when the preg function is aliased or the pattern is concatenated', () => {
    withTempPhpFile(`<?php
use function preg_match as wp_mem_sample_match;
function wp_mem_sample_alias( string $html ): bool {
    return (bool) wp_mem_sample_match( '/<code\\b[^>]*>/', $html );
}
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /WP_HTML_Tag_Processor/);
    });
    withTempPhpFile(`<?php
function wp_mem_sample_concat( string $html ): bool {
    return (bool) preg_match( '/<' . 'figure\\b/', $html );
}
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /WP_HTML_Tag_Processor/);
    });
    withTempPhpFile(`<?php
function wp_mem_sample_variable( string $html ): bool {
    $pattern = '/<a\\b[^>]*>/i';
    return (bool) preg_match( $pattern, $html );
}
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /WP_HTML_Tag_Processor/);
    });
});

test('#655 HTML regex lint ignores URL, Markdown, named-group, and Gutenberg delimiter patterns', () => {
    withTempPhpFile(`<?php
function wp_mem_sample_safe( string $value ): bool {
    $url = (bool) preg_match( '/^https?:\\/\\/[^\\s]+$/', $value );
    $named = (bool) preg_match( '#^/wp/v2/users/(?:(?P<id>\\d+)|me)$#D', $value );
    $md = (bool) preg_match( '/^' . '\x60\x60\x60' . '/', $value );
    $block = false !== strpos( $value, '<!-- wp:' );
    return $url || $named || $md || $block;
}
`, (file) => {
        const result = runLint([file]);
        assert.equal(result.status, 0, result.stderr);
    });
});

test('#655 HTML regex baseline is per-file and cannot hide a new includes hit', () => {
    const baseline = JSON.parse(readFileSync(baselinePath, 'utf8'));
    assert.equal(typeof baseline, 'object');
    for (const [file, count] of Object.entries(baseline)) {
        assert.match(file, /^includes\//);
        assert.equal(Number.isInteger(count) && count > 0, true, file);
        assert.equal(file.includes('abilities/blocks.php'), false);
        assert.equal(file.includes('abilities/content.php'), false);
        assert.equal(file.includes('document.php'), false);
        assert.equal(file.includes('features/25.php'), false);
        assert.equal(file.endsWith('media.php'), false);
    }
});

test('#655 Tag Processor helpers keep well-formed block HTML extraction byte-identical', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-655-html-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const result = runPhp(
            `
                define('ABSPATH', $argv[1] . '/');
                $wp = $argv[1] . '/wordpress/wp-includes';
                require $wp . '/class-wp-token-map.php';
                require $wp . '/html-api/class-wp-html-span.php';
                require $wp . '/html-api/class-wp-html-attribute-token.php';
                require $wp . '/html-api/class-wp-html-tag-processor.php';
                require $wp . '/html-api/class-wp-html-unsupported-exception.php';
                require $wp . '/html-api/class-wp-html-token.php';
                require $wp . '/html-api/class-wp-html-processor-state.php';
                require $wp . '/html-api/class-wp-html-open-elements.php';
                require $wp . '/html-api/class-wp-html-active-formatting-elements.php';
                require $wp . '/html-api/class-wp-html-stack-event.php';
                require $wp . '/html-api/class-wp-html-text-replacement.php';
                require $wp . '/html-api/html5-named-character-references.php';
                require $wp . '/html-api/class-wp-html-decoder.php';
                require $wp . '/html-api/class-wp-html-doctype-info.php';
                require $wp . '/html-api/class-wp-html-processor.php';
                function wp_strip_all_tags($string, $remove_breaks = false) {
                    $string = preg_replace('@<(script|style)[^>]*?>.*?</\\\\1>@si', '', (string) $string);
                    $string = strip_tags($string);
                    if ($remove_breaks) {
                        $string = preg_replace('/[\\r\\n\\t ]+/', ' ', $string);
                    }
                    return trim($string);
                }
                function wp_kses($html, $allowed, $protocols = array()) { return $html; }
                function add_filter() {}
                function remove_filter() {}
                function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
                function absint($value) { return abs((int) $value); }
                function __($text) { return $text; }
                class WP_Error {
                    public function __construct(...$args) {}
                }
                function is_wp_error($value) { return $value instanceof WP_Error; }
                function wp_mem_mcp_register() {}
                function wp_mem_mcp_string($description = '', $enum = array()) { return array('type' => 'string'); }
                function wp_mem_mcp_id($description = '') { return array('type' => 'integer'); }
                function wp_mem_mcp_list($item) { return array('type' => 'array'); }
                function wp_mem_mcp_object($properties = array()) { return array('type' => 'object', 'properties' => $properties); }
                function wp_mem_feature_5_allowed_inline_html() {
                    return array('strong'=>array(), 'em'=>array(), 'br'=>array());
                }
                require $argv[2] . '/includes/shared.php';
                require $argv[2] . '/includes/abilities/blocks.php';
                $code = wp_mem_mcp_blocks_extract_code_text(array('innerHTML' => '<pre class="wp-block-code"><code>hello<br>world</code></pre>'));
                $heading = wp_mem_mcp_blocks_structured_attrs(array('blockName'=>'core/heading','innerHTML'=>'<h3 class="x">Hi</h3>','attrs'=>array('level'=>2)));
                $details = wp_mem_mcp_blocks_structured_attrs(array('blockName'=>'core/details','innerHTML'=>'<details class="wp-block-details" open="open"><summary class="x">Title</summary></details>','attrs'=>array()));
                $quote = wp_mem_mcp_blocks_extract_citation_html(array('blockName'=>'core/quote','innerHTML'=>'<blockquote><p>Q</p><cite>Ada <em>L</em></cite></blockquote>'));
                $list = wp_mem_mcp_blocks_extract_list_entries(array('blockName'=>'core/list','attrs'=>array(),'innerHTML'=>'<ul>','innerBlocks'=>array(array('blockName'=>'core/list-item','innerHTML'=>'<li>Alpha <em>B</em></li>','innerBlocks'=>array()))));
                $rich = wp_mem_mcp_blocks_extract_rich_inner_html(array('blockName'=>'core/paragraph','innerHTML'=>'<p>Hello <strong>x</strong></p>'));
                $quoted = wp_mem_mcp_blocks_extract_code_text(array('innerHTML'=>'<code title="x > y">keep</code>'));
                echo json_encode(array(
                    'code' => $code,
                    'heading' => $heading,
                    'details' => $details,
                    'quote' => $quote,
                    'list' => $list,
                    'rich' => $rich,
                    'quoted' => $quoted,
                    'figcaption' => wp_mem_html_inner_text('<figure><img src="a.jpg"><figcaption>Cap <em>x</em></figcaption></figure>', 'figcaption'),
                    'open' => wp_mem_html_details_is_open('<details class="x" open><summary>T</summary></details>'),
                ), JSON_THROW_ON_ERROR);
            `,
            [dir, rootDir],
        );
        assert.equal(result.status, 0, result.stderr);
        const out = JSON.parse(result.stdout);
        assert.equal(out.code, 'hello\nworld');
        assert.deepEqual(out.heading, { level: 3 });
        assert.deepEqual(out.details, { summary: 'Title', open: true });
        assert.equal(out.quote, 'Ada <em>L</em>');
        assert.deepEqual(out.list, [{ text: 'Alpha <em>B</em>', depth: 0, listOrdered: false }]);
        assert.equal(out.rich, 'Hello <strong>x</strong>');
        assert.equal(out.quoted, 'keep');
        assert.equal(out.figcaption, 'Cap x');
        assert.equal(out.open, true);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

function runSecurityProbe(dir) {
    return runPhp(
        `
            define('ABSPATH', $argv[1] . '/');
            define('WPINC', 'wp-includes');
            $wp = $argv[1] . '/wordpress/wp-includes';
            require $wp . '/compat.php';
            require $wp . '/class-wp-token-map.php';
            require $wp . '/html-api/class-wp-html-span.php';
            require $wp . '/html-api/class-wp-html-attribute-token.php';
            require $wp . '/html-api/class-wp-html-tag-processor.php';
            require $wp . '/html-api/class-wp-html-unsupported-exception.php';
            require $wp . '/html-api/class-wp-html-token.php';
            require $wp . '/html-api/class-wp-html-processor-state.php';
            require $wp . '/html-api/class-wp-html-open-elements.php';
            require $wp . '/html-api/class-wp-html-active-formatting-elements.php';
            require $wp . '/html-api/class-wp-html-stack-event.php';
            require $wp . '/html-api/class-wp-html-text-replacement.php';
            require $wp . '/html-api/html5-named-character-references.php';
            require $wp . '/html-api/class-wp-html-decoder.php';
            require $wp . '/html-api/class-wp-html-doctype-info.php';
            require $wp . '/html-api/class-wp-html-processor.php';
            function apply_filters($tag, $value) { return $value; }
            function did_action($tag) { return 1; }
            function __($text) { return $text; }
            function wp_allowed_protocols() { return array('http', 'https', 'mailto', 'tel'); }
            require $wp . '/kses.php';
            require $argv[2] . '/includes/html.php';
            $cases = array(
                'entity_tab' => '<a href="jav&#x09;ascript:alert(1)">x</a>',
                'raw_tab' => "<a href=\\"jav\\tascript:alert(1)\\">x</a>",
                'newline' => "<a href=\\"java\\nscript:alert(1)\\">x</a>",
                'mixed_js' => '<a href="JavaScript:alert(1)">x</a>',
                'mixed_vb' => '<a href="VBScript:alert(1)">x</a>',
                'mixed_data' => '<img src="DATA:text/html,x">',
                'onclick' => '<p onclick="alert(1)">x</p>',
                'safe' => '<a href="https://example.org/docs">x</a>',
            );
            $out = array();
            foreach ($cases as $name => $html) {
                $out[$name] = wp_mem_html_has_unsafe_url_attribute($html) || wp_mem_html_has_event_handler_attribute($html);
            }
            echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        [dir, rootDir],
    );
}

test('#655 disallowed markup rejects entity-encoded tab-split javascript URLs', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-655-sec-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const result = runSecurityProbe(dir);
        assert.equal(result.status, 0, result.stderr);
        assert.equal(JSON.parse(result.stdout).entity_tab, true);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('#655 disallowed markup rejects tab-split and newline-split javascript URLs', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-655-sec-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const result = runSecurityProbe(dir);
        assert.equal(result.status, 0, result.stderr);
        const out = JSON.parse(result.stdout);
        assert.equal(out.raw_tab, true);
        assert.equal(out.newline, true);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('#655 disallowed markup rejects mixed-case javascript vbscript and data URLs', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-655-sec-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const result = runSecurityProbe(dir);
        assert.equal(result.status, 0, result.stderr);
        const out = JSON.parse(result.stdout);
        assert.equal(out.mixed_js, true);
        assert.equal(out.mixed_vb, true);
        assert.equal(out.mixed_data, true);
        assert.equal(out.safe, false);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('#655 disallowed markup rejects onclick handlers', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-655-sec-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const result = runSecurityProbe(dir);
        assert.equal(result.status, 0, result.stderr);
        assert.equal(JSON.parse(result.stdout).onclick, true);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('#655 includes/html.php defines only helpers that something calls', () => {
    const source = readFileSync(join(rootDir, 'includes', 'html.php'), 'utf8');
    const defined = [...source.matchAll(/^function (wp_mem_html_[a-z0-9_]+)\(/gm)].map((match) => match[1]);
    assert.ok(defined.length > 0);
    const files = [];
    const walk = (directory) => {
        for (const entry of readdirSync(directory, { withFileTypes: true })) {
            const full = join(directory, entry.name);
            if (entry.isDirectory()) {
                walk(full);
            } else if (entry.isFile() && full.endsWith('.php')) {
                files.push(full);
            }
        }
    };
    walk(join(rootDir, 'includes'));
    const unused = [];
    for (const name of defined) {
        const call = new RegExp(`\\b${name}\\s*\\(`);
        const callers = files.filter((file) => {
            const text = readFileSync(file, 'utf8');
            const withoutDef = text.replace(new RegExp(`function ${name}\\s*\\(`), '');
            return call.test(withoutDef);
        });
        if (callers.length === 0) {
            unused.push(name);
        }
    }
    assert.deepEqual(unused, []);
    assert.equal(source.includes('DOMDocument'), false);
    assert.equal(source.includes('class_exists'), false);
    assert.equal(source.includes('wp_mem_html_can_tokenize'), false);
});

test('#655 HTML helpers keep the original markup when the processor aborts', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-655-abort-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const result = runPhp(
            `
                define('ABSPATH', $argv[1] . '/');
                $wp = $argv[1] . '/wordpress/wp-includes';
                require $wp . '/compat.php';
                require $wp . '/utf8.php';
                require $wp . '/formatting.php';
                require $wp . '/class-wp-token-map.php';
                require $wp . '/html-api/class-wp-html-span.php';
                require $wp . '/html-api/class-wp-html-attribute-token.php';
                require $wp . '/html-api/class-wp-html-tag-processor.php';
                require $wp . '/html-api/class-wp-html-unsupported-exception.php';
                require $wp . '/html-api/class-wp-html-token.php';
                require $wp . '/html-api/class-wp-html-processor-state.php';
                require $wp . '/html-api/class-wp-html-open-elements.php';
                require $wp . '/html-api/class-wp-html-active-formatting-elements.php';
                require $wp . '/html-api/class-wp-html-stack-event.php';
                require $wp . '/html-api/class-wp-html-text-replacement.php';
                require $wp . '/html-api/html5-named-character-references.php';
                require $wp . '/html-api/class-wp-html-decoder.php';
                require $wp . '/html-api/class-wp-html-doctype-info.php';
                require $wp . '/html-api/class-wp-html-processor.php';
                require $argv[2] . '/includes/html.php';
                $table = '<table>hello</table>';
                $form = '<form><div>x</form>y';
                $open = '<div>keep<plaintext>drop</div>';
                echo json_encode(array(
                    'br' => wp_mem_html_br_to_newlines($table),
                    'insert' => wp_mem_html_insert_after_first_tag($form, 'div', 'SLOT'),
                    'replace_inner' => wp_mem_html_replace_first_inner_html($open, 'div', 'NEW'),
                    'replace_el' => wp_mem_html_replace_first_element($open, 'div', 'NEW'),
                    'remove' => wp_mem_html_remove_empty_elements('<div></div><plaintext>x', 'div'),
                    'inner' => wp_mem_html_inner_html($open, 'div'),
                    'match' => wp_mem_html_first_matching_element($open, 'div', static function () { return true; }),
                    'collect' => wp_mem_html_collect_tag_inners('<blockquote><p>one</p><p>two<plaintext>drop</p></blockquote>', 'p'),
                    'summary' => wp_mem_html_inner_text('<summary>Title<script>alert(1)</script></summary>', 'summary'),
                    'caption' => wp_mem_html_inner_text('<figcaption>Cap<style>p{}</style></figcaption>', 'figcaption'),
                ), JSON_THROW_ON_ERROR);
            `,
            [dir, rootDir],
        );
        assert.equal(result.status, 0, result.stderr);
        const out = JSON.parse(result.stdout);
        assert.equal(out.br, '<table>hello</table>');
        assert.equal(out.insert, '<form><div>x</form>y');
        assert.equal(out.replace_inner, '<div>keep<plaintext>drop</div>');
        assert.equal(out.replace_el, '<div>keep<plaintext>drop</div>');
        assert.equal(out.remove, '<div></div><plaintext>x');
        assert.equal(out.inner, null);
        assert.equal(out.match, null);
        assert.deepEqual(out.collect, []);
        assert.equal(out.summary, 'Title');
        assert.equal(out.caption, 'Cap');
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});
