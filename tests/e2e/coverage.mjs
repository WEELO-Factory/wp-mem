import { readFileSync } from 'node:fs';
import { launchFeatures } from '../launch.mjs';

// Inspect the cases Playwright actually discovers, including generated cases
// and nested suites. A disabled or expected-to-fail case cannot satisfy a slot.
const report = JSON.parse(readFileSync(0, 'utf8'));
const cases = new Map(Array.from({ length: 73 }, (_, i) => [i + 4, new Set()]));
// Workspace appearance is a standalone feature outside the Notion catalog.
cases.set(452, new Set());
for (const { issue, active } of launchFeatures()) {
    if (active) cases.set(issue, new Set());
}
const errors = report.errors.map(error => error.message);

function visit(suite) {
    for (const spec of suite.specs ?? []) {
        const id = Number(spec.title.match(/^#(\d+) /)?.[1]);
        const titles = cases.get(id);
        if (!titles) errors.push('Unknown feature in ' + spec.title);
        else if (spec.tests.some(test => test.expectedStatus !== 'passed')) errors.push('Disabled case ' + spec.title);
        else if (titles.has(spec.title)) errors.push('Duplicate case ' + spec.title);
        else titles.add(spec.title);
    }
    for (const child of suite.suites ?? []) visit(child);
}
visit(report);

let count = 0;
for (const [id, titles] of cases) {
    count += titles.size;
    if (titles.size < 2 || titles.size > 5) errors.push(`#${id} has ${titles.size} tests, expected 2–5`);
}
if (errors.length) throw new Error(errors.join('\n'));
console.log(`${count} browser tests across ${cases.size} features`);
