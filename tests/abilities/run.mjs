// Reuse the pinned WordPress/SQLite build and intercepted mail from frontend QA.
// Every suite starts from its own copy of the clean database and upload folder.
import { execFileSync } from 'node:child_process';
import { copyFileSync, mkdtempSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import setup, { extract } from '../e2e/setup.mjs';

const here = import.meta.dirname;
const adapter = process.argv.includes('--mcp');
const selected = process.argv.slice(2).filter(name => name !== '--mcp');
const suites = readdirSync(here).filter(file => file.endsWith('.php') && !['runner.php', 'adapter.php'].includes(file))
    .map(file => file.slice(0, -4));
for (const name of selected) {
    if (!suites.includes(name)) throw new Error('Unknown ability suite ' + name);
}

const clean = setup();
const root = process.env.WP_MEM_E2E_ROOT;
const features = new Set();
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
            "<?php require_once WP_PLUGIN_DIR . '/mcp-adapter/mcp-adapter.php';");
    }
    for (const name of selected.length ? selected : suites) {
        const state = mkdtempSync(join(root, 'ability-'));
        copyFileSync(join(root, 'site.sqlite'), join(state, 'site.sqlite'));
        execFileSync('php', ['-d', 'sendmail_path=/usr/bin/false', join(here, 'runner.php'), name], {
            cwd: root, env: { ...process.env, WP_MEM_E2E_STATE: state, WP_MEM_TEST_MCP: adapter ? '1' : '' }, stdio: 'inherit',
        });
        const report = JSON.parse(readFileSync(join(state, 'report.json'), 'utf8'));
        report.features.forEach(id => features.add(id));
        report.calls.forEach(slug => calls.add(slug));
        catalog = report.catalog;
        assertions += report.assertions;
        console.log('Passed ' + name + ' (' + report.assertions + ' assertions)');
    }
    if (!selected.length) {
        const roadmap = Array.from({ length: 73 }, (_, index) => index + 4);
        const tested = new Set([...calls].flatMap(slug => catalog[slug]));
        const missing = roadmap.filter(id => !features.has(id) || !tested.has(id));
        const uncalled = Object.keys(catalog).filter(slug => !calls.has(slug));
        if (missing.length || uncalled.length) {
            throw new Error('Missing feature exercises [' + missing + '] or uncalled abilities [' + uncalled + ']');
        }
    }
    console.log(assertions + ' assertions · ' + calls.size + ' abilities · ' + features.size + ' features');
} finally {
    clean();
}
