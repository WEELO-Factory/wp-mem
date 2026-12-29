import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { extname, join, relative } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const pluginFile = join(repoRoot, 'wp-mem.php');
const includesDir = join(repoRoot, 'includes');

const CANONICAL_REPO = 'WEELO-Factory/wp-mem';
const STALE_REPO = ['p3ob7o', 'wp-mem'].join('/');
const STALE_REPO_RE = new RegExp(STALE_REPO.replace('/', '\\/'), 'i');

const SKIPPED_DIRS = new Set([
    '.git',
    '.cache',
    'node_modules',
    'playwright-report',
    'test-results',
]);

const BINARY_EXTENSIONS = new Set([
    '.bin',
    '.gif',
    '.gz',
    '.ico',
    '.jpeg',
    '.jpg',
    '.mp4',
    '.otf',
    '.pdf',
    '.png',
    '.sqlite',
    '.sqlite-shm',
    '.sqlite-wal',
    '.tar',
    '.ttf',
    '.webm',
    '.webp',
    '.woff',
    '.woff2',
    '.zip',
]);

const HARDCODED_FALLBACK_PATTERNS = [
    {
        label: 'manual WP_MEM_VERSION fallback check (use wp_mem_version() instead)',
        regex: /defined\s*\(\s*['"]WP_MEM_VERSION['"]\s*\)/,
    },
    {
        label: 'hardcoded semver literal (use wp_mem_version() instead)',
        regex: /['"]\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?['"]/,
    },
];

/**
 * @param {string} dir
 * @param {(file: string) => boolean} [filter]
 * @returns {string[]}
 */
function walkFiles(dir, filter = () => true) {
    const results = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        if (entry.isDirectory()) {
            if (SKIPPED_DIRS.has(entry.name)) continue;
            results.push(...walkFiles(join(dir, entry.name), filter));
            continue;
        }
        if (!entry.isFile()) continue;
        const fullPath = join(dir, entry.name);
        if (filter(fullPath)) {
            results.push(fullPath);
        }
    }
    return results.sort();
}

export function assertPluginVersionConsistency(source) {
    const headerMatch = source.match(/^\s*\*\s*Version:\s*(\S+)/m);
    assert.ok(headerMatch, 'wp-mem.php plugin header must declare a Version: value.');

    const constantMatch = source.match(/define\(\s*'WP_MEM_VERSION'\s*,\s*'([^']+)'\s*\)/);
    assert.ok(constantMatch, 'wp-mem.php must define WP_MEM_VERSION.');

    const headerVersion = headerMatch[1];
    const constantVersion = constantMatch[1];
    assert.equal(
        headerVersion,
        constantVersion,
        `wp-mem.php plugin header Version (${headerVersion}) must match WP_MEM_VERSION (${constantVersion}).`
    );

    return headerVersion;
}

export function findHardcodedVersionFallbacks(entries) {
    const findings = [];
    for (const { path, content } of entries) {
        const lines = content.split(/\r?\n/);
        for (let i = 0; i < lines.length; i++) {
            const line = lines[i];
            for (const { label, regex } of HARDCODED_FALLBACK_PATTERNS) {
                if (regex.test(line)) {
                    findings.push(`${path}:${i + 1}: ${label} -> ${line.trim()}`);
                    break;
                }
            }
        }
    }
    return findings;
}

export function assertNoHardcodedVersionFallbacks(entries) {
    const findings = findHardcodedVersionFallbacks(entries);
    assert.equal(
        findings.length,
        0,
        `Hardcoded version fallbacks are forbidden under includes/; call wp_mem_version() from wp-mem.php instead:\n${findings.join('\n')}`
    );
}

export function findStaleRepositoryReferences(entries) {
    const findings = [];
    for (const { path, content } of entries) {
        const lines = content.split(/\r?\n/);
        for (let i = 0; i < lines.length; i++) {
            if (STALE_REPO_RE.test(lines[i])) {
                findings.push(`${path}:${i + 1}: ${lines[i].trim()}`);
            }
        }
    }
    return findings;
}

export function assertNoStaleRepositoryReferences(entries) {
    const findings = findStaleRepositoryReferences(entries);
    assert.equal(
        findings.length,
        0,
        `Stale repository URLs/references found; replace them with ${CANONICAL_REPO}:\n${findings.join('\n')}`
    );
}

test('wp-mem.php header Version matches WP_MEM_VERSION and wp_mem_version() returns it', () => {
    const source = readFileSync(pluginFile, 'utf8');
    const expectedVersion = assertPluginVersionConsistency(source);

    const runtime = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', dirname($argv[1]) . '/');
                require $argv[1];
                echo json_encode([
                    'constant' => WP_MEM_VERSION,
                    'helper'   => wp_mem_version(),
                ], JSON_THROW_ON_ERROR);
                `,
                pluginFile,
            ],
            { encoding: 'utf8' }
        )
    );
    assert.equal(runtime.constant, expectedVersion);
    assert.equal(runtime.helper, expectedVersion);

    const overridden = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            define('WP_MEM_VERSION', '9.9.9-test');
            require $argv[1];
            echo wp_mem_version();
            `,
            pluginFile,
        ],
        { encoding: 'utf8' }
    );
    assert.equal(overridden, '9.9.9-test');

    assert.throws(
        () =>
            assertPluginVersionConsistency(
                "<?php\n/**\n * Version: 0.0.16\n */\ndefine( 'WP_MEM_VERSION', '0.0.15' );\n"
            ),
        /must match WP_MEM_VERSION/
    );
});

test('no includes/*.php file hardcodes a semver version fallback', () => {
    const phpFiles = walkFiles(includesDir, (file) => file.endsWith('.php')).map((file) => ({
        path: relative(repoRoot, file),
        content: readFileSync(file, 'utf8'),
    }));

    assert.ok(phpFiles.length > 0, 'Expected PHP files under includes/.');
    assertNoHardcodedVersionFallbacks(phpFiles);

    assert.throws(
        () =>
            assertNoHardcodedVersionFallbacks([
                {
                    path: 'includes/example.php',
                    content: "$version = defined( 'WP_MEM_VERSION' ) ? WP_MEM_VERSION : '0.0.0';\n",
                },
            ]),
        /wp_mem_version\(\)/
    );

    assert.throws(
        () =>
            assertNoHardcodedVersionFallbacks([
                {
                    path: 'includes/example.php',
                    content: "$version = file_exists( $path ) ? (string) filemtime( $path ) : '1.0.0';\n",
                },
            ]),
        /wp_mem_version\(\)/
    );
});

test('no active source, script or doc file contains stale repository URLs', () => {
    const textFiles = walkFiles(
        repoRoot,
        (file) => !BINARY_EXTENSIONS.has(extname(file).toLowerCase())
    ).map((file) => ({
        path: relative(repoRoot, file),
        content: readFileSync(file, 'utf8'),
    }));

    assert.ok(textFiles.length > 0, 'Expected repository files to scan.');
    assertNoStaleRepositoryReferences(textFiles);

    assert.throws(
        () =>
            assertNoStaleRepositoryReferences([
                {
                    path: 'docs/example.md',
                    content: `See https://github.com/${STALE_REPO}/issues/468\n`,
                },
            ]),
        new RegExp(CANONICAL_REPO.replace('/', '\\/'))
    );
});
