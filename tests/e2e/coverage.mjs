import { execFileSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { launchFeatures } from '../launch.mjs';

const e2eDir = dirname(fileURLToPath(import.meta.url));
const RAW_LOGIN_SELECTOR = /#user_(?:login|pass)\b/g;
const RAW_RESET_PASSWORD_SELECTOR = /#pass[12]\b/g;

function stripCommentsPreserveLines(source) {
    let inBlockComment = false;
    return source.split('\n').map((line) => {
        let out = '';
        let i = 0;
        let quote = null;
        while (i < line.length) {
            const ch = line[i];
            const next = line[i + 1];
            if (inBlockComment) {
                if (ch === '*' && next === '/') {
                    inBlockComment = false;
                    out += '  ';
                    i += 2;
                } else {
                    out += ' ';
                    i += 1;
                }
                continue;
            }
            if (quote) {
                out += ch;
                if (ch === '\\' && i + 1 < line.length) {
                    out += next;
                    i += 2;
                    continue;
                }
                if (ch === quote) quote = null;
                i += 1;
                continue;
            }
            if (ch === '/' && next === '*') {
                inBlockComment = true;
                out += '  ';
                i += 2;
                continue;
            }
            if (ch === '/' && next === '/' && (i === 0 || /\s/.test(line[i - 1]))) {
                break;
            }
            if (ch === '\'' || ch === '"' || ch === '`') {
                quote = ch;
            }
            out += ch;
            i += 1;
        }
        return out;
    });
}

// Reject direct WordPress login and password-reset field selectors in E2E specs
// so every spec waits for core's delayed wp_attempt_focus() and async
// user-profile.js password initialization through tests/e2e/fixtures.mjs.
export function findRawLoginFieldViolations(dir = e2eDir) {
    const violations = [];
    const files = readdirSync(dir)
        .filter((name) => name.endsWith('.spec.mjs'))
        .sort();
    for (const file of files) {
        const lines = stripCommentsPreserveLines(readFileSync(join(dir, file), 'utf8'));
        for (let index = 0; index < lines.length; index += 1) {
            for (const match of lines[index].matchAll(RAW_LOGIN_SELECTOR)) {
                violations.push(
                    `${file}:${index + 1}: direct ${match[0]} selector is forbidden in E2E specs; use fillFreshLogin() in tests/e2e/fixtures.mjs (or fillLostPassword() for lost-password forms)`
                );
            }
            for (const match of lines[index].matchAll(RAW_RESET_PASSWORD_SELECTOR)) {
                violations.push(
                    `${file}:${index + 1}: direct ${match[0]} selector is forbidden in E2E specs; use fillResetPassword() in tests/e2e/fixtures.mjs`
                );
            }
        }
    }
    return violations;
}

async function readStdin() {
    if (process.stdin.isTTY) return '';
    let data = '';
    for await (const chunk of process.stdin) {
        data += chunk;
    }
    return data.trim();
}

async function loadPlaywrightReport() {
    const piped = await readStdin();
    if (piped) return JSON.parse(piped);
    const playwrightBin = join(e2eDir, 'node_modules', '.bin', 'playwright');
    if (existsSync(playwrightBin)) {
        const output = execFileSync(playwrightBin, ['test', '--list', '--reporter=json'], {
            cwd: e2eDir,
            encoding: 'utf8',
        });
        return JSON.parse(output);
    }
    return null;
}

async function runCli() {
    const errors = findRawLoginFieldViolations(e2eDir);
    const report = await loadPlaywrightReport();

    if (!report) {
        if (errors.length) throw new Error(errors.join('\n'));
        console.log('E2E spec checks passed (Playwright not installed locally; skipped feature-slot check)');
        return;
    }

    // Inspect the cases Playwright actually discovers, including generated cases
    // and nested suites. A disabled or expected-to-fail case cannot satisfy a slot.
    const cases = new Map(Array.from({ length: 73 }, (_, i) => [i + 4, new Set()]));
    // Follow-up workflows have separate suites beyond the original issue range.
    for (const id of [452, 485, 493, 494, 495, 497, 499, 535, 553, 614, 615, 637, 660, 661, 662, 663, 664, 665, 699, 706, 749, 753, 755, 756, 763, 765, 768]) cases.set(id, new Set());
    for (let id = 723; id <= 745; id++) cases.set(id, new Set());
    for (const { issue, active } of launchFeatures()) {
        if (active) cases.set(issue, new Set());
    }
    errors.push(...report.errors.map(error => error.message));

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
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    await runCli();
}
