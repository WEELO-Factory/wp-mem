import { readFileSync } from 'node:fs';
import { groups, issueLink, niceToHave, summary } from './model.mjs';

const lists = rows => Object.entries(Object.groupBy(rows, row => row.list));
const isNiceToHave = name => Object.values(niceToHave).includes(name);
const scopes = rows => [
    ['All features', rows],
    ['Launch', rows.filter(r => r.launch)],
    ...lists(rows),
];
const chartLabels = {
    [niceToHave.core]: 'Nice to have · In core',
    [niceToHave.build]: 'Nice to have · To build',
};

const palette = [
    ['verified', 'Verified', '#1c9776'],
    ['review', 'Needs QA', '#536cda'],
    ['open', 'Open', '#d59628'],
    ['gap', 'Gap', '#d35552'],
    ['untracked', 'Untracked', '#bdc5d3'],
];

export function interactive(report) {
    const read = file => readFileSync(new URL(file, import.meta.url), 'utf8');
    const rows = report.rows.map(row => row.issues.length ? row : { ...row, create: issueLink(report.repo, row) });
    return read('dashboard.html')
        .replace('</script>', () => read('dashboard.js') + '</script>')
        .replace('/* REPORT */null', () => JSON.stringify({ ...report, rows }).replaceAll('<', '\\u003c'));
}

// GitHub renders a local SVG inline with the README, including in a private repository.
export function overview({ rows }) {
    const chart = scopes(rows).map(([name, set], index) => {
        const counts = summary(set);
        let x = 218;
        const bars = palette.map(([key, , color]) => {
            const width = 568 * counts[key] / counts.total;
            const rect = `<rect x="${x}" y="-14" width="${width}" height="16" fill="${color}"/>`;
            x += width;
            return rect;
        });
        return `<g transform="translate(0 ${88 + 43 * index})">
            <text x="26" font-weight="600">${(chartLabels[name] ?? name).replaceAll('&', '&amp;')}</text>
            ${bars.join('')}
            <text x="916" text-anchor="end">${counts.tracked} / ${counts.total}</text></g>`;
    });
    const height = 125 + 43 * chart.length;
    const key = palette.map(([, label, color], i) => `<g transform="translate(${26 + i * 182} ${height - 26})">
        <circle cy="-5" r="6" fill="${color}"/><text x="15">${label}</text></g>`);
    return `<svg xmlns="http://www.w3.org/2000/svg" width="944" height="${height}" viewBox="0 0 944 ${height}" role="img">
    <title>Notion parity by scope and number of features with linked issues</title>
    <style>text{font:17px -apple-system,BlinkMacSystemFont,Arial,sans-serif;fill:#253044} .bg{fill:#f6f8fa} .label{font-size:14px;letter-spacing:1px;font-weight:600;fill:#596578}
    @media(prefers-color-scheme:dark){text{fill:#f0f3f6}.bg{fill:#161b22}.label{fill:#abb4c1}}</style>
    <rect class="bg" width="944" height="${height}" rx="14"/>
    <text class="label" x="26" y="37">FEATURE SCOPE</text><text class="label" x="218" y="37">PARITY STATUS</text>
    <text class="label" text-anchor="end" x="916" y="37">TRACKED</text>
    ${chart.join('\n')}${key.join('\n')}</svg>\n`;
}

const clean = value => value.replace(/[|<>\[\]\\*_`]/g, c => '&#' + c.charCodeAt(0) + ';');

function table(repo, rows) {
    const output = [
        '| Notion | Feature | Status | WP core | Tests passed | QA checks | GitHub |',
        '| --- | --- | --- | --- | ---: | ---: | --- |',
    ];
    for (const row of rows) {
        const c = summary([row]);
        const tickets = row.issues.map(i => `[#${i.number}](${repo}/issues/${i.number})`).join(', ');
        const action = tickets || `[Create issue](${issueLink(repo, row)})`;
        const total = c.tests + c.failed + c.skipped;
        const flag = row.launch && row.group === groups[2] ? '**Launch** · ' : '';
        const note = row.group === groups[1] ? '<br>' + clean(row.baseline) : '';
        output.push(`| [${row.id}](${row.notion}) | ${flag}${clean(row.name)}${note} | ${row.stage} | [${row.core}](${row.docs}) | ${total ? c.tests + '/' + total : '—'} | ${c.checks ? c.checked + '/' + c.checks : '—'} | ${action} |`);
    }
    return output.join('\n');
}

export function github({ repo, sha, date, version, wordpress, rows, totals }) {
    const all = summary(rows);
    const launch = rows.filter(r => r.launch);
    const focus = summary(launch);
    const breakdown = scopes(rows).map(([name, set]) => {
        const s = summary(set);
        const label = isNiceToHave(name)
            ? `[${name}](#${name.toLowerCase().replaceAll(' ', '-')})` : name;
        return `| ${label} | ${s.total} | **${s.verified}** | ${s.review} | ${s.open} | ${s.gap} | ${s.untracked} |`;
    });
    const sections = lists(rows).map(([name, subset]) => {
        const parts = [...new Set(subset.map(row => row.area))].map(area => {
            const set = subset.filter(row => row.area === area);
            const c = summary(set);
            return `<details>
<summary><strong>${clean(area)}</strong> · ${c.verified}/${c.total} verified · ${c.tracked} tracked</summary>

${table(repo, set)}

</details>`;
        });
        const heading = isNiceToHave(name) ? name : `${name} · ${subset.length}`;
        return `## ${heading}\n\n${parts.join('\n\n')}`;
    });
    const gaps = rows.filter(r => r.stage === 'Gap');
    const pending = launch.filter(r => r.stage === 'Untracked');
    return `# wp-mem · Notion parity

[wp-mem ${version}](${repo}/tree/${sha}) · ${date} · [Refresh runs](${repo}/actions/workflows/parity.yml) · [History](${repo}/commits/parity/) · [Download interactive dashboard](${repo}/raw/refs/heads/parity/index.html)

**${all.verified} of ${all.total} verified** · ${all.tracked} features tracked · ${all.closed} issues completed · ${all.checked}/${all.checks} QA checks confirmed

![Parity status by scope, with exact counts in the following table](overview.svg)

| Scope | Features | Verified | Needs QA | Open | Gap | Untracked |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
${breakdown.join('\n')}

Launch combines must-haves and launch settings. It overlaps the other groups. **${focus.verified}/${focus.total} launch features verified.** [Browse launch settings](#launch-queue) · [Must-haves](#must-have--${rows.filter(r => r.group === groups[0]).length}) · [Full catalog](${repo}/blob/main/FEATURES.md)

**Test run** · ${totals.passed} passed · ${totals.failed} failed · ${totals.skipped} skipped. Of those, ${all.tests} passing tests link directly to catalog issues. [See the tests](${repo}/tree/${sha}/tests)

**Nice-to-haves** are split by what you can do in WordPress ${wordpress}. **Needs to be built** includes partial support and missing features. Expand an area to see what core provides and what remains.

A completed issue needs a passing test, completed QA checklist and \`parity:verified\` sign-off to count as verified. A failed linked test or \`parity:gap\` flags a gap. [How to update a feature](${repo}/blob/main/DEVELOPMENT.md#update-parity)

${gaps.length ? '## Known gaps\n\n' + table(repo, gaps) + '\n\n' : ''}## Launch queue

${pending.length ? `<details>
<summary><strong>${pending.length} launch features need an issue</strong></summary>

${table(repo, pending)}

</details>` : 'Every launch feature has an issue.'}

${sections.join('\n\n')}
`;
}
