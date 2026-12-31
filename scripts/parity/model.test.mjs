import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { catalog, groups, issueLink, linkIssues, niceToHave, summary } from './model.mjs';
import { github, overview } from './report.mjs';

const markdown = readFileSync(new URL('../../FEATURES.md', import.meta.url), 'utf8');
const features = catalog(markdown);
const [first, second] = [...features.values()];
const checklist = '## Verification\n\n- [x] Compare behavior.\n- [X] Reopen the page.\n\n## Unit tests\n- [ ] Unrelated task';
const closed = {
    number: 501, state: 'closed', state_reason: 'completed',
    labels: [{ name: 'parity:verified' }], body: first.notion + '\n' + checklist,
};
const green = { passed: 3, failed: 0, skipped: 0 };
const tests = new Map([[501, green]]);
function assess(change, scores = green) {
    return linkIssues(features, [{ ...closed, ...change }], new Map([[501, scores]]))[0];
}

test('the inventory agrees with the declared scope, launch markers and core counts', () => {
    const rows = [...features.values()];
    for (const [index, group] of groups.entries()) {
        const subset = rows.filter(r => r.group === group);
        const counts = ['Yes', 'Partial', 'No'].map(value => subset.filter(r => r.core === value).length);
        const expected = [...markdown.matchAll(/^\| (?:User-facing (?:must-haves|nice-to-haves)|Settings and administration) \| (\d+) \| (\d+) \| (\d+) \| (\d+) \|$/gm)][index];
        assert.deepEqual([...counts, subset.length], expected.slice(1).map(Number));
    }
    const admins = rows.filter(r => r.launch && r.group === groups[2]);
    assert.equal(admins.length, Number(markdown.match(/(\d+) controls the first release needs/)[1]));
    assert(!rows.some(r => r.group === groups[1] && r.launch));
});

test('rejects duplicate source keys, missing core references and silently dropped rows', () => {
    assert.throws(() => catalog(markdown.replace(second.notion, first.notion)), /Duplicate/);
    assert.throws(() => catalog(markdown.replace(/\[Partial\]\[wp-pages\]/, '[Partial][missing]')), /Invalid catalog row/);
    assert.throws(() => catalog(markdown.split('\n').filter(l => !l.includes(first.notion)).join('\n')), /count/);
});

test('#699 each nice-to-have belongs to exactly one list according to its core rating', () => {
    const rows = [...features.values()].filter(row => row.group === groups[1]);
    assert.equal(rows.length, 185);
    for (const row of rows) {
        assert.equal(row.list, row.core === 'Yes' ? niceToHave.core : niceToHave.build);
    }
    const counts = ['Yes', 'Partial', 'No'].map(rating => rows.filter(row => row.core === rating).length);
    assert.deepEqual(counts, [23, 32, 130]);
    for (const id of ['135', '219', '282']) {
        assert.equal(rows.find(row => row.id === id).list, niceToHave.core);
    }
    assert.throws(() => catalog(markdown.replace('[Yes][wp-contentblock]', '[Partial][wp-contentblock]')), /Wrong nice-to-have list/);
});

test('#699 the GitHub dashboard keeps the two lists separate within shared areas and independent of QA', () => {
    const missing = [...features.values()].find(row => row.id === '225');
    const rows = linkIssues(features, [{ ...closed, body: missing.notion + '\n' + checklist }], tests);
    const report = github({ rows, repo: 'https://github.com/example/plugin', wordpress: '7.2', totals: green });
    const sections = report.split(/^## /m);
    for (const list of Object.values(niceToHave)) {
        const section = sections.find(s => s.startsWith(list + '\n'));
        const ids = [...section.matchAll(/^\| \[(\d+)\]/gm)].map(match => match[1]);
        assert.deepEqual(ids, rows.filter(row => row.list === list).map(row => row.id));
        assert.ok(report.includes(`[${list}](#${list.toLowerCase().replaceAll(' ', '-')}) | ${ids.length} |`));
        assert.ok(section.includes('Document layout and reuse'));
    }
    assert.match(report, /^\| \[225\].*\| Verified \| \[No\]/m);
    assert.match(report, /^\| \[135\].*\| Untracked \| \[Yes\]/m);
    const svg = overview({ rows });
    assert.match(svg, /Nice to have · In core/);
    assert.match(svg, /Nice to have · To build/);
});

test('closure and green tests alone do not count as parity', () => {
    const issue = assess({ labels: [] });
    assert.equal(issue.stage, 'Needs QA');
    assert.equal(issue.issues[0].checked, 2);
    assert.equal(issue.issues[0].total, 2);
    assert.equal(assess({ body: first.notion }).stage, 'Needs QA');
    assert.equal(assess({ body: closed.body.replace('[x]', '[ ]') }).stage, 'Needs QA');
    assert.equal(assess({}, { ...green, passed: 0 }).stage, 'Needs QA');
    assert.equal(assess({}, { ...green, skipped: 1 }).stage, 'Needs QA');
    assert.equal(assess({ state_reason: null }).stage, 'Needs QA');
    assert.equal(assess({}).stage, 'Verified');
});

test('an accepted feature loses sign-off status on a regression or reopened issue', () => {
    assert.equal(assess({ state: 'open' }).stage, 'Open');
    assert.equal(assess({ labels: ['parity:verified', 'parity:gap'] }).stage, 'Gap');
    assert.equal(assess({}, { ...green, failed: 1 }).stage, 'Gap');
    assert.equal(assess({ body: closed.body.replace('Verification', 'Acceptance criteria') }).stage, 'Verified');
});

test('the Notion anchor decides the match even if displayed numbers or issue titles change', () => {
    const row = assess({ body: '[Notion 930](' + first.notion + ')\n' + checklist });
    assert.equal(row.stage, 'Verified');
    assert.equal(assess({ pull_request: {} }).stage, 'Untracked');
    assert.equal(assess({ state_reason: 'not_planned' }).stage, 'Untracked');
    assert.equal(assess({ state_reason: 'duplicate' }).stage, 'Untracked');
    assert.equal(assess({ body: 'Notion ' + first.id }).stage, 'Untracked');
});

test('multiple issues must all qualify and shared tests count once', () => {
    const shared = { ...closed, body: closed.body + '\n' + second.notion + '\n' + first.notion };
    const regression = { ...closed, number: 503, state: 'open', state_reason: null };
    const rows = linkIssues(features, [shared, regression], tests);
    assert.equal(rows[0].stage, 'Open');
    assert.equal(rows[1].stage, 'Verified');
    assert.equal(summary(rows).tracked, 2);
    assert.equal(summary(rows).tests, 3);
    assert.equal(summary(rows).checked, 4);
});

test('issue drafts round-trip, and the dashboard never includes free-form issue content', () => {
    const repo = 'https://github.com/example/plugin';
    const draft = new URL(issueLink(repo, first)).searchParams;
    const body = draft.get('body') + '\nprivate-notes-marker';
    const rows = linkIssues(features, [{ ...closed, state: 'open', body }], tests);
    assert.equal(rows[0].stage, 'Open');
    assert.equal(rows[0].issues[0].total, 2);
    assert(!JSON.stringify(rows).includes('private-notes-marker'));
    const output = github({ repo, rows, sha: 'abc', version: '1', wordpress: '7.2', date: 'test', totals: green });
    assert.match(output, /\/issues\/501/);
    assert(!output.includes('private-notes-marker'));
    assert(overview({ rows }).includes('Settings &amp; admin'));
});
