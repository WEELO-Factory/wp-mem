import { mkdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { spawn, type ChildProcess } from 'node:child_process';
import { DatabaseSync } from 'node:sqlite';
import { setTimeout as delay } from 'node:timers/promises';
import { github } from './github.ts';
import { checkModel, observer, team, type Model, type Person } from './models.ts';
import { runtime } from './runtime.ts';
import { assetBuild, workspace } from './browser.ts';
import { enrollment, openProfile } from './profile.ts';
import { people } from './calendar.ts';
import { scheduler, type Open } from './scheduler.ts';
import { visitSchema } from './visit.ts';
import { home, provision } from './credentials.ts';
import { publisher } from './journal-git.ts';

process.umask(0o077);
const [command, arg] = process.argv.slice(2);
function approvedPublicRepo() {
    try { return readFileSync(join(home, 'public-issue-repo'), 'utf8').trim(); }
    catch (error) {
        if ((error as NodeJS.ErrnoException).code === 'ENOENT') return undefined;
        throw error;
    }
}
const tracker = github(undefined, approvedPublicRepo());

const connect: Open = async (person, beforeWrite) => {
    const { context, page, expected } = await openProfile(person);
    try {
        const browser = await workspace(page, person, expected, beforeWrite);
        return { browser, build: await assetBuild(page), close: () => context.close() };
    } catch (error) {
        await context.close();
        throw error;
    }
};

async function doctor() {
    const models = new Set<Model>([...Object.values(team).map(p => p.model), observer]);
    const checks: [string, () => unknown][] = [
        ['Enrolled accounts', () => people.forEach(enrollment)],
        ...Array.from(models, (model): [string, () => unknown] => [model, () => checkModel(model)]),
        ['WEELO-Factory/wp-mem issues and blue-finch label (read)', () => {
            if (!tracker.list().canFile) console.log('Public issue filing off. New reports stay local for review.');
        }],
        ['WEELO-Factory project 1 · Backlog', tracker.board],
    ];
    let ready = true;
    for (const [label, check] of checks) {
        try {
            await check();
            console.log('OK', label);
        } catch (error) {
            ready = false;
            const key = error instanceof Error && error.message === 'Keychain item unavailable';
            console.error('FAIL', label, key ? 'dedicated API key unavailable' : 'check access');
        }
    }
    return ready;
}

async function serve(control: ReturnType<typeof scheduler>, publish: ReturnType<typeof publisher>) {
    const stop = new AbortController();
    process.once('SIGINT', () => stop.abort());
    process.once('SIGTERM', () => stop.abort());
    let awake: ChildProcess | undefined;
    try {
        while (!stop.signal.aborted) {
            const active = control.enabled();
            if (active && !awake) {
                awake = spawn('/usr/bin/caffeinate', ['-i', '-w', String(process.pid)], { stdio: 'ignore' });
                awake.on('exit', () => { awake = undefined; });
            }
            if (!active && awake) awake.kill();
            await control.tick();
            publish();
            await delay(60000, undefined, { signal: stop.signal }).catch(() => {});
        }
    } finally {
        awake?.kill();
    }
}

async function main() {
    if (command === 'doctor') {
        if (!await doctor()) process.exitCode = 1;
        return;
    }
    mkdirSync(home, { mode: 0o700, recursive: true });
    const db = new DatabaseSync(join(home, 'observer.sqlite'));
    const worker = runtime(db, tracker, undefined, () => control.enabled());
    const control: ReturnType<typeof scheduler> = scheduler(db, worker, connect);
    const publish = publisher(db, home, () => people.map(person => enrollment(person).login));
    const exportStatus = () => db.prepare('SELECT exported, failed FROM journal_export WHERE id=1').get();
    try {
        if (command === 'serve') return await serve(control, publish);
        if (command === 'journal') {
            const result = publish(true);
            if (!result) throw Error('Wait for the current visit to finish');
            console.log(JSON.stringify(result));
            return;
        }
        if (command === 'key') {
            if (process.stdin.isTTY || control.enabled()) throw Error('Pause and supply a private input file');
            provision(arg, readFileSync(0, 'utf8').trim());
            console.log('Dedicated Keychain item verified');
            return;
        }
        if (command === 'probe') {
            if (control.enabled()) throw Error('Pause before checking profiles');
            for (const person of people) {
                const session = await connect(person, () => { throw Error('Read-only probe'); });
                try {
                    const frame = await session.browser.capture(person, AbortSignal.timeout(20000));
                    if (!frame.png.length) throw Error('No viewport');
                    console.log('OK', person, team[person].zone, session.build);
                } finally { await session.close(); }
            }
            return;
        }
        if (command === 'pause') control.setEnabled(false);
        else if (command === 'report') {
            console.log(JSON.stringify({ ...control.report(), journalExport: exportStatus() }, null, 2));
            return;
        } else if (command === 'resume' || command === 'pilot' || command === 'week') {
            if (!await doctor()) { process.exitCode = 1; return; }
            if (command === 'pilot') control.beginPilot();
            else if (command === 'week') control.beginPilot(7);
            else control.setEnabled(true);
        } else if (command === 'release') control.release(arg);
        else if (command === 'once' && people.includes(arg as Person)) {
            const goal = visitSchema.shape.goal.parse(readFileSync(0, 'utf8'));
            control.request(arg as Person, goal);
        } else if (command === 'observe') {
            if (!control.enabled()) throw Error('Paused');
            worker.enqueue(JSON.parse(readFileSync(0, 'utf8')));
            control.retry();
        } else if (command === 'retry') control.retry();
        else if (command !== 'status') {
            console.error('Usage: blue-finch status | doctor | probe | pilot | week | journal | report | pause | resume | key PROVIDER < file | once PERSON < goal.txt | observe < visit.json | retry | release ID');
            process.exitCode = 2;
            return;
        }
        console.log(JSON.stringify({ ...control.status(), journalExport: exportStatus() }, null, 2));
    } finally { worker.close(); }
}

try { await main(); }
catch {
    // Driver exceptions can include page text, URLs, credentials or user input.
    console.error('Blue Finch command failed. Check status and doctor before retrying.');
    process.exitCode = 1;
}
