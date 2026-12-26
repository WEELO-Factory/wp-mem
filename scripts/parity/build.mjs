import { execFileSync } from 'node:child_process';
import { appendFileSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { run } from 'node:test';
import { catalog, issueLink, linkIssues, summary } from './model.mjs';
import { github, overview } from './report.mjs';

const read = file => readFileSync(file, 'utf8');
const repository = process.env.GITHUB_REPOSITORY || 'WEELO-Factory/wp-mem';
const repo = 'https://github.com/' + repository;
const output = process.argv[2] || '.git/parity';
const sha = execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim();
const markdown = read('FEATURES.md');
const features = catalog(markdown);

// In CI, only the step that downloads issue data needs access to GitHub.
const pages = process.argv[3] ? read(process.argv[3]) : execFileSync('gh', [
    'api', '--paginate', '--slurp', 'repos/' + repository + '/issues?state=all&per_page=100&sort=created&direction=asc',
], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
const issues = JSON.parse(pages).flat();

// Run the actual roadmap suite. Counting declarations would miss failures and skipped tests.
const tests = new Map();
const totals = { passed: 0, failed: 0, skipped: 0 };
const files = readdirSync('tests').filter(f => f.endsWith('.test.mjs')).map(f => join('tests', f));
if (!files.length) throw new Error('No roadmap test files found');
for await (const { type, data } of run({ files })) {
    if (type !== 'test:pass' && type !== 'test:fail') continue;
    const result = data.skip || data.todo ? 'skipped' : type === 'test:pass' ? 'passed' : 'failed';
    totals[result]++;
    const number = Number(data.name.match(/^#(\d+)\s/)?.[1]);
    if (result === 'failed') console.error('Failed:', data.name, data.details?.error?.message);
    if (!number) continue;
    if (!tests.has(number)) tests.set(number, { passed: 0, failed: 0, skipped: 0 });
    tests.get(number)[result]++;
}
const rows = linkIssues(features, issues, tests);
const report = {
    repo, sha, date: new Date().toISOString().slice(0, 16).replace('T', ' ') + ' UTC',
    version: read('wp-mem.php').match(/Version:\s+(\S+)/)[1],
    wordpress: markdown.match(/against \[WordPress ([\d.]+)\]/)[1],
    totals, rows,
};
// Only publish catalog text and the small set of issue fields used by the dashboard.
const interactive = { ...report, rows: rows.map(row => row.issues.length ? row : { ...row, create: issueLink(repo, row) }) };
const html = read('scripts/parity/dashboard.html')
    .replace('</script>', () => read('scripts/parity/dashboard.js') + '</script>')
    .replace('/* REPORT */null', () => JSON.stringify(interactive).replaceAll('<', '\\u003c'));
mkdirSync(output, { recursive: true });
writeFileSync(join(output, 'index.html'), html);
writeFileSync(join(output, 'overview.svg'), overview(report));
writeFileSync(join(output, 'README.md'), github(report));
const stats = summary(rows);
console.log('Dashboard written to', output, stats, { suite: totals });
if (process.env.GITHUB_OUTPUT) {
    const snapshot = `${stats.verified}/${stats.total} verified, ${stats.review} awaiting QA, ${stats.gap} gaps, ${stats.open} open`;
    appendFileSync(process.env.GITHUB_OUTPUT, 'snapshot=' + snapshot + '\n');
}
