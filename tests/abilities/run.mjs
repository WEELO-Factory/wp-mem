// Reuse the pinned WordPress/SQLite build and intercepted mail from frontend QA.
// Every suite starts from its own copy of the clean database and upload folder.
import { execFileSync } from 'node:child_process';
import { copyFileSync, mkdtempSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import setup, { extract } from '../e2e/setup.mjs';
import { checkCoverage } from './coverage.mjs';

const here = import.meta.dirname;
const adapter = process.argv.includes('--mcp');
const writeIndex = process.argv.includes('--write-index');
const selected = process.argv.slice(2).filter(name => !['--mcp', '--write-index'].includes(name));
if (writeIndex && selected.length) throw new Error('The feature index needs a full run');
const suites = readdirSync(here).filter(file => file.endsWith('.php') && !['runner.php', 'adapter.php'].includes(file))
    .map(file => file.slice(0, -4));
for (const name of selected) {
    if (!suites.includes(name)) throw new Error('Unknown ability suite ' + name);
}

const clean = setup();
const root = process.env.WP_MEM_E2E_ROOT;
const evidence = new Map();
const calls = new Set();
let catalog;
let assertions = 0;
try {
    if (adapter) {
        // This extra transport is a test dependency, never bundled with wp-mem.
        const content = join(root, 'wordpress/wp-content');
        extract('https://github.com/WordPress/mcp-adapter/releases/download/v0.7.4/mcp-adapter.zip',
            'b545c691a04644d8e938a24d6995881ec9a7bf256a2078502f7f258cd9ef147f', join(content, 'plugins'));
        writeFileSync(join(content, 'mu-plugins/adapter.php'),
            String.raw`<?php
require_once WP_PLUGIN_DIR . '/mcp-adapter/mcp-adapter.php';
// Negative tests intentionally trigger hundreds of permission denials.
// Still check their responses, without writing session IDs to the CI log.
add_filter( 'mcp_adapter_default_server_config', static function ( $config ) {
    $config['error_handler'] = WP\MCP\Infrastructure\ErrorHandling\NullMcpErrorHandler::class;
    return $config;
} );
`);
    }
    for (const name of selected.length ? selected : suites) {
        const state = mkdtempSync(join(root, 'ability-'));
        copyFileSync(join(root, 'site.sqlite'), join(state, 'site.sqlite'));
        if (name === 'hosted-media') writeFileSync(join(state, 'wordpress.com'), '');
        execFileSync('php', ['-d', 'sendmail_path=/usr/bin/false', join(here, 'runner.php'), name], {
            cwd: root, env: { ...process.env, WP_MEM_E2E_STATE: state, WP_MEM_TEST_MCP: adapter ? '1' : '' }, stdio: 'inherit',
        });
        const report = JSON.parse(readFileSync(join(state, 'report.json'), 'utf8'));
        for (const id of report.features) {
            if (!report.calls.some(slug => report.catalog[slug].includes(id))) {
                throw new Error(name + ' claimed #' + id + ' without calling a corresponding ability');
            }
            if (!evidence.has(id)) evidence.set(id, new Set());
            evidence.get(id).add(name);
        }
        for (const slug of report.calls) {
            calls.add(slug);
        }
        catalog = report.catalog;
        assertions += report.assertions;
        console.log('Passed ' + name + ' (' + report.assertions + ' assertions)');
    }
    if (!selected.length) checkCoverage(catalog, evidence, calls, writeIndex);
    console.log(assertions + ' assertions · ' + calls.size + ' abilities · ' + evidence.size + ' features');
} finally {
    clean();
}
