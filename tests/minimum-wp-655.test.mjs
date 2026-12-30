import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const checker = join(rootDir, 'tests', 'support', 'minimum-wp-655.php');

function runCheck(root) {
    return spawnSync('php', [checker, root], {
        cwd: rootDir,
        encoding: 'utf8',
    });
}

function withTempRepo(files, fn) {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-min-wp-'));
    try {
        for (const [name, contents] of Object.entries(files)) {
            const path = join(dir, name);
            mkdirSync(dirname(path), { recursive: true });
            writeFileSync(path, contents, 'utf8');
        }
        return fn(dir);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
}

const pluginHeader = `<?php
/**
 * Plugin Name: wp-mem
 * Requires at least: 6.9
 */
`;

const phpcsCurrent = '<ruleset><config name="minimum_wp_version" value="6.9"/></ruleset>\n';

test('#655 minimum WordPress versions stay aligned with the plugin header', () => {
    const result = runCheck(rootDir);
    assert.equal(result.status, 0, result.stderr || result.stdout);
    assert.match(result.stdout, /Minimum WordPress version check passed/);
});

test('#655 minimum WordPress check reads Requires at least from the plugin header tokens', () => {
    withTempRepo(
        {
            'wp-mem.php': pluginHeader,
            'phpcs.xml.dist': phpcsCurrent,
        },
        (dir) => {
            const result = runCheck(dir);
            assert.equal(result.status, 0, result.stderr || result.stdout);
        },
    );
});

test('#655 minimum WordPress check fails when phpcs minimum_wp_version is lower', () => {
    withTempRepo(
        {
            'wp-mem.php': pluginHeader,
            'phpcs.xml.dist': '<ruleset><config name="minimum_wp_version" value="6.2"/></ruleset>\n',
        },
        (dir) => {
            const result = runCheck(dir);
            assert.notEqual(result.status, 0, result.stdout);
            assert.match(result.stderr, /phpcs\.xml\.dist/);
            assert.match(result.stderr, /6\.2/);
        },
    );
});

test('#655 minimum WordPress check fails when readme.txt Requires at least is lower', () => {
    withTempRepo(
        {
            'wp-mem.php': pluginHeader,
            'phpcs.xml.dist': phpcsCurrent,
            'readme.txt': 'Requires at least: 6.2\n',
        },
        (dir) => {
            const result = runCheck(dir);
            assert.notEqual(result.status, 0, result.stdout);
            assert.match(result.stderr, /readme\.txt/);
        },
    );
});

test('#655 minimum WordPress check fails when a Playground --wp flag is below the header', () => {
    withTempRepo(
        {
            'wp-mem.php': pluginHeader,
            'phpcs.xml.dist': phpcsCurrent,
            'docs/wp-admin.md': 'Repeat with `--wp=6.2` for the minimum supported version.\n',
        },
        (dir) => {
            const result = runCheck(dir);
            assert.notEqual(result.status, 0, result.stdout);
            assert.match(result.stderr, /6\.2/);
        },
    );
});

test('#655 minimum WordPress check fails on version_compare below the header after renaming $wp_version', () => {
    withTempRepo(
        {
            'wp-mem.php': pluginHeader,
            'phpcs.xml.dist': phpcsCurrent,
            'includes/sample.php': `<?php
function wp_mem_sample_old(): bool {
    global $wp_version;
    $installed = $wp_version;
    return version_compare( $installed, '6.2', '<' );
}
`,
        },
        (dir) => {
            const result = runCheck(dir);
            assert.notEqual(result.status, 0, result.stdout);
            assert.match(result.stderr, /version_compare/);
            assert.match(result.stderr, /6\.2/);
        },
    );
});

test('#655 minimum WordPress check fails when version_compare is aliased', () => {
    withTempRepo(
        {
            'wp-mem.php': pluginHeader,
            'phpcs.xml.dist': phpcsCurrent,
            'includes/sample.php': `<?php
use function version_compare as wp_mem_sample_compare;
function wp_mem_sample_alias(): bool {
    global $wp_version;
    return wp_mem_sample_compare( $wp_version, '6.8', '<' );
}
`,
        },
        (dir) => {
            const result = runCheck(dir);
            assert.notEqual(result.status, 0, result.stdout);
            assert.match(result.stderr, /6\.8/);
        },
    );
});

test('#655 minimum WordPress check ignores docs/qa historical tables and model names', () => {
    withTempRepo(
        {
            'wp-mem.php': pluginHeader,
            'phpcs.xml.dist': phpcsCurrent,
            'docs/qa/record.md': 'Historical run used --wp=6.2 and GPT-6.2.\n',
            'docs/continuous-dogfooding.md': 'GPT-6.2 Sol\n',
        },
        (dir) => {
            const result = runCheck(dir);
            assert.equal(result.status, 0, result.stderr || result.stdout);
        },
    );
});
