import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { copyFileSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, symlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { PNG_BYTES, VIDEO_BYTES } from '../e2e/media.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));
const runner = process.env.RUNNER_TEMP;
const marker = createHash('sha256').update('noncredential QA control for wp-mem').digest('hex').slice(0, 36);
const match = 'sample_api_key = "' + marker + '"\n';

// Use the same scanner and repository rules as the workflow, in an isolated Git history.
function fixture(fakeScanner) {
    const dir = mkdtempSync(join(runner, 'scan-test-'));
    const cwd = join(dir, 'repo');
    const bin = join(dir, 'bin');
    mkdirSync(cwd);
    mkdirSync(bin);
    const env = {
        PATH: bin + ':' + process.env.PATH,
        ORIGINAL_PATH: process.env.PATH,
        HOME: dir,
        RUNNER_TEMP: dir,
        GIT_CONFIG_NOSYSTEM: '1',
        GIT_CONFIG_GLOBAL: '/dev/null',
    };
    if (fakeScanner) {
        writeFileSync(join(dir, 'gitleaks'), fakeScanner, { mode: 0o700 });
    } else {
        symlinkSync(join(runner, 'gitleaks'), join(dir, 'gitleaks'));
    }
    const git = (...args) => execFileSync('git', args, { cwd, env, encoding: 'utf8', stdio: 'pipe' }).trim();
    const write = (file, data) => writeFileSync(join(cwd, file), data);
    function commit(title) {
        git('add', '.');
        git('commit', '-qm', title);
        return git('rev-parse', 'HEAD');
    }
    function scan(base, expected, extra = {}) {
        const result = spawnSync('bash', [join(root, 'scripts/scan-secrets.sh')], {
            cwd, env: { ...env, BASE_SHA: base, ...extra }, encoding: 'utf8', timeout: 15000,
        });
        assert.ok(!(result.stdout + result.stderr).includes(marker), 'scan printed private data');
        assert.equal(result.status, expected, base ? 'incremental scan' : 'full scan');
        if (expected === 0) assert.equal(result.stdout, '');
        if (expected === 2) {
            assert.equal(result.stdout, '');
            assert.match(result.stderr, /scan error/i);
        }
        return result.stdout.trim().split('\n').filter(Boolean).map(line => JSON.parse(line));
    }
    git('init', '-q', '-b', 'main');
    git('config', 'user.name', 'Test');
    git('config', 'user.email', 'test@example.invalid');
    copyFileSync(join(root, '.gitleaks.toml'), join(cwd, '.gitleaks.toml'));
    const base = commit('Clean base');
    return { dir, bin, base, git, write, commit, scan };
}

test('#523 text coverage survives Git attributes, later removal and a merge resolution', () => {
    const { base, git, write, commit, scan } = fixture();
    write('image.png', PNG_BYTES);
    write('clip.webm', VIDEO_BYTES);
    write('sample.txt', 'Ordinary text\n');
    const clean = commit('Clean text and binary');
    scan('', 0);
    scan(base, 0);

    write('sample.txt', match);
    const first = commit('Synthetic match');
    const expected = { commit: first.slice(0, 12), file: 'sample.txt', line: 1, rule: 'generic-api-key' };
    assert.deepEqual(scan(clean, 1), [expected]);
    write('.gitattributes', 'sample.txt -diff\n');
    commit('Classify unchanged text as binary');
    assert.deepEqual(scan(clean, 1), [expected]);
    write('.gitattributes', 'sample.txt binary\n');
    write('sample.txt', 'Ordinary text again\n');
    const restored = commit('Remove the match in a later commit');
    for (const range of [clean, '', '0'.repeat(40)]) {
        assert.deepEqual(scan(range, 1), [expected]);
    }

    git('switch', '-qc', 'topic');
    write('topic.txt', 'Topic\n');
    commit('Clean side branch');
    git('switch', '-q', 'main');
    git('merge', '--no-ff', '--no-commit', 'topic');
    write('sample.txt', match);
    const merge = commit('Synthetic match only in merge resolution');
    const merged = { ...expected, commit: merge.slice(0, 12) };
    assert.deepEqual(scan(restored, 1), [merged]);
    assert.deepEqual(scan('', 1).sort(byCommit), [expected, merged].sort(byCommit));

    function byCommit(a, b) { return a.commit.localeCompare(b.commit); }
});

test('#524 a failed history read is a scan error even with partial output or no diagnostic', () => {
    const { bin, base, dir, write, commit, scan } = fixture();
    write('first.txt', 'Clean\n');
    commit('First change');
    write('last.txt', match);
    commit('Second change');
    writeFileSync(join(bin, 'git'), [
        '#!/bin/sh',
        'export PATH="$ORIGINAL_PATH"',
        'if [ "$3" = log ]; then',
        '  if [ "$PARTIAL" = yes ]; then git "$@" --max-count=1 && echo partial >> "$HOME/reads"; fi',
        '  if [ "$DIAGNOSTIC" = yes ]; then echo "fatal: $PRIVATE_TEXT" >&2; fi',
        '  exit 128',
        'fi',
        'exec git "$@"',
    ].join('\n'), { mode: 0o700 });
    for (const range of [base, '']) {
        for (const partial of ['yes', 'no']) {
            for (const diagnostic of ['yes', 'no']) {
                scan(range, 2, { PARTIAL: partial, DIAGNOSTIC: diagnostic, PRIVATE_TEXT: marker });
            }
        }
    }
    assert.equal(readFileSync(join(dir, 'reads'), 'utf8'), 'partial\n'.repeat(4));
});

test('#523 scan options and #524 scanner status and report validation', () => {
    const { base, scan, dir } = fixture([
        '#!/bin/sh',
        'case "$2" in',
        '  --log-opts=*--full-history*--diff-merges=first-parent*--text*--no-textconv*--no-ext-diff*) ;;',
        '  *) exit 99 ;;',
        'esac',
        'if [ "$NO_HISTORY" != yes ]; then git -C . log -p -U0 HEAD >/dev/null; fi',
        'echo "$PRIVATE_TEXT" >&2',
        'printf "%s" "$REPORT"',
        'exit "$STATUS"',
    ].join('\n'));
    const finding = { Commit: base, File: 'target.txt', StartLine: 3, RuleID: 'example', Secret: marker };
    const report = JSON.stringify([finding]);
    const fake = (input, status, expected, extra) =>
        scan('', expected, { REPORT: input, STATUS: String(status), PRIVATE_TEXT: marker, ...extra });
    fake('[]', 0, 0);
    assert.deepEqual(fake(report, 10, 1), [
        { commit: base.slice(0, 12), file: 'target.txt', line: 3, rule: 'example' },
    ]);
    fake('[]', 0, 2, { NO_HISTORY: 'yes' });
    fake('[]', 1, 2);
    fake('[]', 10, 2);
    fake(report, 0, 2);
    for (const bad of ['', ' ', '{', 'null', '{}', '[] []', report + marker]) {
        fake(bad, 0, 2);
    }
    for (const bad of ['[{}]', '[null]', report.slice(0, -1) + ',{}]']) {
        fake(bad, 10, 2);
    }
    // The test double emits the marker only via its report and stderr.
    for (const entry of readdirSync(dir, { recursive: true, withFileTypes: true })) {
        if (entry.isFile()) {
            const data = readFileSync(join(entry.parentPath, entry.name));
            assert.ok(!data.includes(marker), 'scan retained private output');
        }
    }
});
