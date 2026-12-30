import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { WORDPRESS_ARCHIVE, extract } from './e2e/setup.mjs';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint-core-alignment.php');
const transferPhp = join(rootDir, 'includes', 'transfer.php');
const databasesPhp = join(rootDir, 'includes', 'databases.php');
const blocksPhp = join(rootDir, 'includes', 'abilities', 'blocks.php');
const feature5Php = join(rootDir, 'includes', 'features', '5.php');
const serializeShim = join(rootDir, 'tests', 'support', 'core-serialize-block.php');

const fixtureMarkdown = [
    '# Mixed Spec',
    '',
    'Keep snake_case_identifier and foo__bar__baz literal with [**Bold Link**](https://example.org/docs), ***bold italic***, **bold *inner* text**, and ~~strike~~.',
    '',
    '- Parent bullet',
    '  - Nested bullet',
    '    1. Deep ordered item',
    '',
    '- [ ] Open task',
    '- [x] Done **task** with snake_case_item',
    '',
    '| Name | Rule |',
    '| :--- | ---: |',
    '| Alpha | a \\| b |',
    '',
    '<div>raw block</div>',
].join('\n');

const fixtureBlocks = [
    '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Mixed Spec</h1><!-- /wp:heading -->',
    '',
    '<!-- wp:paragraph --><p>Keep snake_case_identifier and foo__bar__baz literal with <a href="https://example.org/docs"><strong>Bold Link</strong></a>, <em><strong>bold italic</strong></em>, <strong>bold <em>inner</em> text</strong>, and <s>strike</s>.</p><!-- /wp:paragraph -->',
    '',
    '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Parent bullet<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Nested bullet<!-- wp:list {"ordered":true} --><ol class="wp-block-list"><!-- wp:list-item --><li>Deep ordered item</li><!-- /wp:list-item --></ol><!-- /wp:list --></li><!-- /wp:list-item --></ul><!-- /wp:list --></li><!-- /wp:list-item --></ul><!-- /wp:list -->',
    '',
    '<!-- wp:wp-mem/checklist {"items":[{"id":"t1","text":"Open task","checked":false},{"id":"t2","text":"Done \\u003cstrong\\u003etask\\u003c/strong\\u003e with snake_case_item","checked":true}]} /-->',
    '',
    '<!-- wp:table --><figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr><th class="has-text-align-left" data-align="left">Name</th><th class="has-text-align-right" data-align="right">Rule</th></tr></thead><tbody><tr><td class="has-text-align-left" data-align="left">Alpha</td><td class="has-text-align-right" data-align="right">a | b</td></tr></tbody></table></figure><!-- /wp:table -->',
    '',
    '<!-- wp:paragraph --><p>&lt;div&gt;raw block&lt;/div&gt;</p><!-- /wp:paragraph -->',
].join('\n');

function runLint(args = []) {
    return spawnSync('php', [lintScript, ...args], {
        cwd: rootDir,
        encoding: 'utf8',
    });
}

function withTempPhpFile(contents, fn) {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-core-alignment-'));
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

test('#656 core alignment lint passes on includes after the duplicate CPT and serializer cleanup', () => {
    const result = runLint([]);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /Core alignment lint passed/);
});

test('#656 core alignment lint fails when the same register_post_type slug is declared twice', () => {
    withTempPhpFile(`<?php
register_post_type( 'wp_mem_db', array() );
register_post_type( 'wp_mem_' . 'db', array() );
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /register_post_type\( 'wp_mem_db' \) is registered more than once/);
        assert.match(result.stderr, /single register_post_type\(\) definition/);
    });
});

test('#656 core alignment lint fails when a post type slug is not a compile-time string', () => {
    withTempPhpFile(`<?php
function wp_mem_sample_register( string $slug ): void {
    register_post_type( $slug, array() );
}
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /compile-time string/);
    });
});

test('#656 core alignment lint fails on interpolated Gutenberg block delimiters and names serialize_block', () => {
    withTempPhpFile(`<?php
function wp_mem_sample_serialize( string $name, string $content ): string {
    return "<!-- wp:{$name} -->{$content}<!-- /wp:{$name} -->";
}
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /serialize_block\(\)/);
        assert.match(result.stderr, /interpolating block delimiters/);
    });
});

test('#656 core alignment lint fails when delimiter fragments are concatenated and allows complete static markup', () => {
    withTempPhpFile(`<?php
function wp_mem_sample_concat( string $name ): string {
    return '<!-- wp:' . $name . ' /-->';
}
`, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /serialize_block\(\)/);
        assert.match(result.stderr, /delimiter fragments/);
    });
    withTempPhpFile(`<?php
function wp_mem_sample_static( string $html ): string {
    return '<!-- wp:paragraph -->' . $html . '<!-- /wp:paragraph -->';
}
function wp_mem_sample_detect( string $content ): bool {
    return false !== strpos( $content, '<!-- wp:' );
}
`, (file) => {
        const result = runLint([file]);
        assert.equal(result.status, 0, result.stderr);
    });
});

test('#656 wp_mem_db is registered only in includes/databases.php and transfer.php calls serialize_block', () => {
    const transfer = readFileSync(transferPhp, 'utf8');
    const databases = readFileSync(databasesPhp, 'utf8');
    const blocks = readFileSync(blocksPhp, 'utf8');
    assert.equal(transfer.includes('register_post_type'), false);
    assert.equal(transfer.includes('wp_mem_transfer_maybe_register_db_type'), false);
    assert.match(databases, /register_post_type\(\s*'wp_mem_db'/);
    assert.match(transfer, /return serialize_block\( \$block \);/);
    assert.equal(transfer.includes('<!-- wp:{$'), false);
    assert.equal(transfer.includes("'strong' => array()"), false);
    assert.equal(blocks.includes("'strong' => array()"), false);
    assert.match(transfer, /return wp_mem_feature_5_allowed_inline_html\(\);/);
    assert.match(blocks, /return wp_mem_feature_5_allowed_inline_html\(\);/);
});

test('#656 serialize_block output stays byte-identical to WordPress core for existing transfer fixtures', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-656-serialize-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const wordpressBlocks = join(dir, 'wordpress', 'wp-includes', 'blocks.php');
        const result = runPhp(
            `
                define('ABSPATH', $argv[1] . '/');
                function add_action() {}
                function __($text) { return (string) $text; }
                function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
                function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
                function esc_url($url, $protocols = null) { return (string) $url; }
                function wp_kses_post($html) { return (string) $html; }
                function wp_parse_url($url, $component = -1) { return parse_url((string) $url, $component); }
                function wp_json_encode($data, $flags = 0, $depth = 512) { return json_encode($data, $flags, $depth); }
                require $argv[2];
                require $argv[3];
                require $argv[4];
                $converted = wp_mem_transfer_markdown_to_blocks($argv[5]);
                $samples = array(
                    'paragraph' => array('blockName'=>'core/paragraph','attrs'=>array(),'innerBlocks'=>array(),'innerHTML'=>'<p>Hello</p>','innerContent'=>array('<p>Hello</p>')),
                    'heading' => array('blockName'=>'core/heading','attrs'=>array('level'=>2),'innerBlocks'=>array(),'innerHTML'=>'<h2>Hi</h2>','innerContent'=>array('<h2>Hi</h2>')),
                    'checklist' => array('blockName'=>'wp-mem/checklist','attrs'=>array('items'=>array(array('id'=>'t1','text'=>'Open','checked'=>false))),'innerBlocks'=>array(),'innerHTML'=>'','innerContent'=>array()),
                    'empty_para' => array('blockName'=>'core/paragraph','attrs'=>array(),'innerBlocks'=>array(),'innerHTML'=>'','innerContent'=>array()),
                );
                $serialized = array();
                foreach ($samples as $name => $block) {
                    $serialized[$name] = wp_mem_transfer_serialize_block($block);
                    if ($serialized[$name] !== serialize_block($block)) {
                        fwrite(STDERR, $name . " diverged from serialize_block\\n");
                        exit(1);
                    }
                }
                $shim = array();
                echo json_encode(array(
                    'blocks' => $converted['blocks'],
                    'samples' => $serialized,
                    'allowlist' => wp_mem_feature_5_allowed_inline_html(),
                    'transferAllowlist' => wp_mem_transfer_allowed_inline_html(),
                ), JSON_THROW_ON_ERROR);
            `,
            [rootDir, wordpressBlocks, transferPhp, feature5Php, fixtureMarkdown],
        );
        assert.equal(result.status, 0, result.stderr);
        const out = JSON.parse(result.stdout);
        assert.equal(out.blocks, fixtureBlocks);
        assert.equal(out.samples.paragraph, '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->');
        assert.equal(out.samples.heading, '<!-- wp:heading {"level":2} --><h2>Hi</h2><!-- /wp:heading -->');
        assert.equal(out.samples.checklist, '<!-- wp:wp-mem/checklist {"items":[{"id":"t1","text":"Open","checked":false}]} /-->');
        assert.equal(out.samples.empty_para, '<!-- wp:paragraph /-->');
        assert.deepEqual(out.transferAllowlist, out.allowlist);
        assert.equal(Object.hasOwn(out.allowlist, 'cite'), true);

        const shim = runPhp(
            `
                define('ABSPATH', $argv[1] . '/');
                function wp_json_encode($data, $flags = 0, $depth = 512) { return json_encode($data, $flags, $depth); }
                require $argv[2];
                $block = array('blockName'=>'core/heading','attrs'=>array('level'=>2),'innerBlocks'=>array(),'innerHTML'=>'<h2>Hi</h2>','innerContent'=>array('<h2>Hi</h2>'));
                echo serialize_block($block);
            `,
            [rootDir, serializeShim],
        );
        assert.equal(shim.status, 0, shim.stderr);
        assert.equal(shim.stdout, out.samples.heading);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});
