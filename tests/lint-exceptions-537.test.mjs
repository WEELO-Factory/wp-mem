import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

import { sanitizeContrastReturnHash, resolveContrastReturnUrl } from '../src/content/18.mjs';
import { importNotionZip } from '../src/portability/70.mjs';

const treePhp = fileURLToPath(new URL('../includes/tree.php', import.meta.url));
const mediaPhp = fileURLToPath(new URL('../includes/media.php', import.meta.url));
const wikiPhp = fileURLToPath(new URL('../includes/features/38.php', import.meta.url));

function runPhp(code, payload = {}) {
    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', '/');
            function absint($v) { return abs((int) $v); }
            function apply_filters($name, $value) { return $value; }
            function add_action() {}
            function add_filter() {}
            $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            ${code}
            `,
        ],
        { input: JSON.stringify(payload), encoding: 'utf8' }
    );
    return JSON.parse(out);
}

test('#537 unused grant keys do not classify an owner draft as shared', () => {
    const result = runPhp(
        `
        $meta = $input['meta'];
        function get_post_meta($id, $key, $single = false) {
            global $meta;
            return $meta[$key] ?? '';
        }
        require $input['tree'];
        $post = (object) ['ID' => 24, 'post_author' => 7, 'post_status' => 'draft', 'post_type' => 'page'];
        echo json_encode([
            'legacyGrants' => wp_mem_tree_page_has_other_grants($post, 7),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            tree: treePhp,
            meta: {
                _wp_mem_grants: [{ user_id: 9, level: 'edit' }],
                _wp_mem_shares: [{ userId: 9, level: 'view' }],
            },
        }
    );
    assert.equal(result.legacyGrants, false);
});

test('#537 canonical sharing grants still classify an owner draft as shared', () => {
    const result = runPhp(
        `
        $meta = $input['meta'];
        function get_post_meta($id, $key, $single = false) {
            global $meta;
            return $meta[$key] ?? '';
        }
        require $input['tree'];
        $post = (object) ['ID' => 24, 'post_author' => 7, 'post_status' => 'draft', 'post_type' => 'page'];
        echo json_encode([
            'canonical' => wp_mem_tree_page_has_other_grants($post, 7),
            'selfOnly' => (function () use ($post) {
                global $meta;
                $meta['_wp_mem_sharing_grants'] = [['user_id' => 7, 'level' => 'edit']];
                return wp_mem_tree_page_has_other_grants($post, 7);
            })(),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            tree: treePhp,
            meta: {
                _wp_mem_sharing_grants: [{ user_id: 9, level: 'edit' }],
            },
        }
    );
    assert.equal(result.canonical, true);
    assert.equal(result.selfOnly, false);
});

test('#537 contrast return hashes and referers still reject ASCII controls without a control-character regex', () => {
    assert.equal(sanitizeContrastReturnHash('#/read/42'), '#/read/42');
    assert.equal(sanitizeContrastReturnHash('#/read/42\n'), '');
    assert.equal(sanitizeContrastReturnHash('#/read/42\u007F'), '');
    assert.equal(
        resolveContrastReturnUrl({
            referer: 'https://example.test/work\nspace',
            fallbackUrl: 'https://example.test/',
            origin: 'https://example.test',
        }),
        'https://example.test/'
    );
});

test('#537 archive import still rejects control characters in entry paths', () => {
    const result = importNotionZip({
        entries: [{ path: 'Folder/\u0001note.md', content: '# Note\n' }],
    });
    assert.equal(result.pages.length, 0);
    assert.match(result.warnings.map((warning) => warning.reason).join('\n'), /control characters/i);
});

test('#537 media delivery reads registered query vars instead of raw $_GET', () => {
    const source = readFileSync(mediaPhp, 'utf8');
    assert.match(source, /function wp_mem_media_register_query_vars/);
    assert.match(source, /add_filter\(\s*'query_vars',\s*'wp_mem_media_register_query_vars'/);
    assert.doesNotMatch(source, /\$_GET\[\s*WP_MEM_MEDIA_QUERY_VAR\s*\]/);
});

test('#537 wiki admin notices travel through a user transient rather than redirect query flags', () => {
    const source = readFileSync(wikiPhp, 'utf8');
    assert.match(source, /store_admin_notice/);
    assert.match(source, /consume_admin_notice/);
    assert.doesNotMatch(source, /\$_GET\['wp_mem_wiki_updated'\]/);
    assert.doesNotMatch(source, /_wp_mem_grants/);
});
