export const groups = ['Must-have', 'Nice-to-have', 'Settings & admin'];
export const niceToHave = {
    core: 'Nice to have - Already in WordPress core',
    build: 'Nice to have - Needs to be built',
};
export const stages = ['Verified', 'Needs QA', 'Open', 'Gap', 'Untracked'];

// The Notion URL fragment is the durable key. Catalog numbers are for display only.
const source = /https:\/\/www\.notion\.com\/product\/all-features#feature-([\w-]+)/g;

export function catalog(markdown) {
    const references = new Map(Array.from(markdown.matchAll(/^\[([^\]]+)\]: (https:\/\/\S+)$/gm), m => [m[1], m[2]]));
    const features = new Map();
    const ids = new Set();
    let group, list, area, expected, seen;
    function finishArea() {
        if (area && expected !== seen) throw new Error('Check feature count for ' + area);
    }
    for (const line of markdown.split(/\r?\n/)) {
        const heading = line.match(/^## (\d+)\. /);
        if (heading) {
            finishArea();
            area = null;
            group = groups[Number(heading[1]) - 1];
            list = group;
            continue;
        }
        if (group === groups[1] && line.startsWith('### ')) {
            finishArea();
            area = null;
            list = line.slice(4);
            continue;
        }
        const section = line.match(group === groups[1] ? /^#### (.+) \((\d+)\)$/ : /^### (.+) \((\d+)\)$/);
        if (section) {
            finishArea();
            area = section[1];
            expected = Number(section[2]);
            seen = 0;
            continue;
        }
        if (!line.startsWith('| [')) continue;
        const cells = line.split('|').slice(1, -1).map(s => s.trim());
        const id = cells[0]?.match(/^\[(\d+)\]\(/)?.[1];
        const link = [...(cells[0] || '').matchAll(source)][0];
        if (!id && !link) continue;
        const core = cells[2]?.match(/^\[(Yes|Partial|No)\]\[([^\]]+)\]$/);
        const docs = references.get(core?.[2]);
        if (!id || !link || !docs || !group || !area || cells.length !== 5 || !cells[1]) {
            throw new Error('Invalid catalog row: ' + line);
        }
        if (group === groups[1] && list !== (core[1] === 'Yes' ? niceToHave.core : niceToHave.build)) {
            throw new Error('Wrong nice-to-have list for ' + id);
        }
        if (ids.has(id) || features.has(link[1])) throw new Error('Duplicate Notion feature ' + id);
        seen++;
        ids.add(id);
        features.set(link[1], {
            id, name: cells[1], group, list, area, notion: link[0], core: core[1], docs,
            baseline: cells[3], reason: cells[4].replace(/^\*\*Launch\*\* · /, ''),
            launch: group === groups[0] || cells[4].startsWith('**Launch**'),
        });
    }
    finishArea();
    if (!features.size) throw new Error('Empty feature catalog');
    return features;
}

function checklist(body) {
    const sections = body.split(/^##\s+/m).slice(1);
    const checks = sections.filter(s => /^(Verification|Acceptance criteria)\s*$/im.test(s.split('\n')[0]))
        .flatMap(s => [...s.matchAll(/^\s*[-*] \[([ xX])\]/gm)].map(m => m[1] !== ' '));
    return { checked: checks.filter(Boolean).length, total: checks.length };
}

function stage(issues) {
    if (!issues.length) return 'Untracked';
    if (issues.some(i => i.gap || i.tests.failed)) return 'Gap';
    if (issues.some(i => i.open)) return 'Open';
    const verified = issues.every(i => i.completed && i.signed && i.total && i.checked === i.total
        && i.tests.passed > 0 && !i.tests.skipped);
    return verified ? 'Verified' : 'Needs QA';
}

export function linkIssues(features, issues, results) {
    const links = new Map();
    for (const issue of issues) {
        if (issue.pull_request || ['not_planned', 'duplicate'].includes(issue.state_reason)) continue;
        const body = issue.body || '';
        const keys = new Set([...body.matchAll(source)].map(m => m[1]));
        const labels = (issue.labels || []).map(label => label.name ?? label);
        for (const key of keys) {
            if (!features.has(key)) continue;
            if (!links.has(key)) links.set(key, new Map());
            links.get(key).set(issue.number, {
                number: issue.number,
                open: issue.state === 'open',
                completed: issue.state === 'closed' && issue.state_reason === 'completed',
                gap: labels.includes('parity:gap'),
                signed: labels.includes('parity:verified'),
                ...checklist(body),
                tests: results.get(issue.number) ?? { passed: 0, failed: 0, skipped: 0 },
            });
        }
    }
    return [...features].map(([key, feature]) => {
        const linked = [...(links.get(key)?.values() ?? [])].sort((a, b) => a.number - b.number);
        return { ...feature, issues: linked, stage: stage(linked) };
    });
}

export function summary(rows) {
    const issues = [...new Map(rows.flatMap(r => r.issues.map(i => [i.number, i]))).values()];
    const count = status => rows.filter(r => r.stage === status).length;
    return {
        total: rows.length, tracked: rows.length - count('Untracked'),
        verified: count('Verified'), review: count('Needs QA'), open: count('Open'), gap: count('Gap'),
        untracked: count('Untracked'), closed: issues.filter(i => i.completed).length,
        tests: issues.reduce((sum, i) => sum + i.tests.passed, 0),
        failed: issues.reduce((sum, i) => sum + i.tests.failed, 0),
        skipped: issues.reduce((sum, i) => sum + i.tests.skipped, 0),
        checks: issues.reduce((sum, i) => sum + i.total, 0),
        checked: issues.reduce((sum, i) => sum + i.checked, 0),
    };
}

export function issueLink(repo, row) {
    const verb = { Yes: 'Verify', Partial: 'Extend', No: 'Add' }[row.core];
    const params = new URLSearchParams({
        title: verb + ' ' + row.name,
        body: '[Notion ' + row.id + ' — ' + row.name + '](' + row.notion + ')\n\n' + row.reason
            + '\n\n## Acceptance criteria\n\n- [ ] ' + row.name
            + '\n- [ ] Compare with Notion and record any differences in a comment.',
    });
    return repo + '/issues/new?' + params;
}
