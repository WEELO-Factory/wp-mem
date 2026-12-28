import { DatabaseSync } from 'node:sqlite';
import { github, type Board, type Ticket } from './github.ts';
import { budget } from './budget.ts';
import { modelClient, OpenAICreditError, team, usesOpenAI, type Ask, type Person } from './models.ts';
import { marker, observe, report, type Finding } from './observer.ts';
import { visitSchema, runVisit, type Visit, type Browser } from './visit.ts';

type Job = {
    key: string; title: string; body: string; stage: string;
    issue: string | null; number: number | null; item: string | null; initial: string | null;
};

const normalize = (title: string) => title.toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();

export function runtime(path: string | DatabaseSync, tracker = github(), client?: Ask, enabled = () => true, now = Date.now) {
    const db = typeof path === 'string' ? new DatabaseSync(path) : path;
    db.exec(
        'PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL;' +
        'CREATE TABLE IF NOT EXISTS openai_quota(id INTEGER PRIMARY KEY, retry INTEGER);' +
        'CREATE TABLE IF NOT EXISTS visits(id TEXT PRIMARY KEY, payload TEXT NOT NULL, reviewed INTEGER DEFAULT 0);' +
        'CREATE TABLE IF NOT EXISTS journal(visit TEXT PRIMARY KEY, actor TEXT, note TEXT);' +
        'CREATE TABLE IF NOT EXISTS observations(visit TEXT, disposition TEXT, key TEXT, number INTEGER);' +
        'CREATE TABLE IF NOT EXISTS review_log(visit TEXT PRIMARY KEY, reviewed INTEGER, details TEXT);' +
        'CREATE TABLE IF NOT EXISTS filing_log(key TEXT PRIMARY KEY, received INTEGER, placed INTEGER);' +
        'CREATE TABLE IF NOT EXISTS jobs(key TEXT PRIMARY KEY, title TEXT, body TEXT, stage TEXT, ' +
            'issue TEXT, number INTEGER, item TEXT, initial TEXT);'
    );

    const ledger = budget(db, now);
    const generate = client ?? modelClient(ledger);
    const creditRetry = () => Number(db.prepare('SELECT retry FROM openai_quota WHERE id=1').get()?.retry ?? 0);
    const retryCredit = () => db.exec('DELETE FROM openai_quota WHERE id=1');
    const canVisit = (actor: Person) => !usesOpenAI(team[actor].model) || creditRetry() <= now();
    const ask: Ask = async request => {
        if (!enabled()) throw Error('Paused');
        if (!usesOpenAI(request.model)) return generate(request);
        if (creditRetry() > now()) throw new OpenAICreditError('Waiting for OpenAI credit');
        try {
            const result = await generate(request);
            if (creditRetry()) retryCredit();
            return result;
        } catch (error) {
            if (error instanceof OpenAICreditError) {
                db.prepare('INSERT OR REPLACE INTO openai_quota VALUES(1,?)').run(now() + 30 * 60000);
            }
            throw error;
        }
    };

    function record(visit: Visit, prior: Visit[], finding: Finding, tickets: Ticket[]) {
        const note = db.prepare('INSERT INTO observations VALUES(?,?,?,?)');
        const draft = report(finding, visit, prior);
        if (!draft) return note.run(visit.id, 'private', null, null);
        const { key, title, body } = draft;
        const match = tickets.find(t => t.body.includes(marker(key)) ||
            normalize(t.title) === normalize(title) || t.number === finding.duplicateOf);
        if (match) return note.run(visit.id, match.state === 'CLOSED' ? 'regression-review' : 'repeat', key, match.number);
        const target = normalize(title);
        const pending = (db.prepare('SELECT key, title FROM jobs').all() as { key: string; title: string }[])
            .find(row => row.key === key || normalize(row.title) === target);
        if (pending) return note.run(visit.id, 'repeat', pending.key, null);
        db.prepare("INSERT INTO jobs(key,title,body,stage) VALUES(?,?,?,'ready')").run(key, title, body);
        note.run(visit.id, 'queued', key, null);
    }

    async function review(visit: Visit, tickets: Ticket[]) {
        const prior = db.prepare('SELECT payload FROM visits WHERE reviewed=1 AND rowid < ' +
            '(SELECT rowid FROM visits WHERE id=?) ORDER BY rowid DESC LIMIT 10').all(visit.id)
            .map(row => visitSchema.parse(JSON.parse(String(row.payload)))).reverse();
        const findings = await observe(visit, prior, tickets, ask);
        db.exec('BEGIN IMMEDIATE');
        try {
            const claim = db.prepare('UPDATE visits SET reviewed=1 WHERE id=? AND reviewed=0').run(visit.id);
            if (claim.changes) {
                const details = findings.map(f => {
                    record(visit, prior, f, tickets);
                    // Retain a repeat's own context even when no new issue is filed.
                    // Private and rejected output never enters the journal.
                    if (!report(f, visit, prior)) return null;
                    return { title: f.title, observed: f.observed, impact: f.impact, evidence: f.evidence };
                });
                db.prepare('INSERT INTO review_log VALUES(?,?,?)').run(visit.id, now(), JSON.stringify(details));
            }
            db.exec('COMMIT');
        } catch (error) {
            db.exec('ROLLBACK');
            throw error;
        }
    }

    function file(job: Job, repo: string, tickets: Ticket[]) {
        // A crash can happen between sending createIssue and recording its response.
        // On recovery only a matching receipt can advance this job. Never POST twice.
        let ticket = tickets.find(t => t.body.includes(marker(job.key)));
        if (!ticket && job.stage === 'creating') throw Error('Issue creation needs reconciliation');
        if (!ticket) {
            const duplicate = tickets.find(t => normalize(t.title) === normalize(job.title));
            if (duplicate) {
                db.prepare("UPDATE jobs SET stage='duplicate', number=? WHERE key=?").run(duplicate.number, job.key);
                return;
            }
            const sibling = (db.prepare('SELECT key, title, stage, number FROM jobs WHERE key<>?').all(job.key) as
                { key: string; title: string; stage: string; number: number | null }[])
                .find(row => normalize(row.title) === normalize(job.title) &&
                    (row.stage === 'creating' || row.number !== null));
            if (sibling) {
                if (sibling.number !== null) {
                    db.prepare("UPDATE jobs SET stage='duplicate', number=? WHERE key=?").run(sibling.number, job.key);
                    return;
                }
                throw Error('Issue creation needs reconciliation');
            }
            const claim = db.prepare("UPDATE jobs SET stage='creating' WHERE key=? AND stage='ready'").run(job.key);
            if (!claim.changes) return;
            ticket = tracker.create(repo, job.title, job.body);
            tickets.push(ticket);
        }
        db.prepare("UPDATE jobs SET stage=?, issue=?, number=? WHERE key=? AND stage IN ('ready','creating')")
            .run(ticket.state === 'OPEN' ? 'created' : 'closed', ticket.id, ticket.number, job.key);
        db.prepare('INSERT OR IGNORE INTO filing_log(key,received) VALUES(?,?)').run(job.key, now());
    }

    function place(job: Job, board: Board) {
        const issue = job.issue!;
        // Adding an existing project item returns its original ID.
        const item = job.item ?? tracker.add(board, issue);
        const current = tracker.status(board, item, issue);
        if (current !== board.backlog) {
            if (job.stage === 'placing' && current !== job.initial) {
                throw Error('Project status changed during recovery. Check manually');
            }
            db.prepare("UPDATE jobs SET stage='placing', item=?, initial=? WHERE key=?").run(item, current, job.key);
            tracker.setBacklog(board, item);
            if (tracker.status(board, item, issue) !== board.backlog) throw Error('Backlog readback failed');
        }
        db.prepare("UPDATE jobs SET stage='backlog', item=? WHERE key=?").run(item, job.key);
        db.prepare('UPDATE filing_log SET placed=? WHERE key=?').run(now(), job.key);
    }

    function status() {
        return {
            budget: ledger.status(),
            openaiCreditRetry: creditRetry() ? new Date(creditRetry()).toISOString() : null,
            unreviewed: db.prepare('SELECT id FROM visits WHERE reviewed=0').all().map(row => row.id),
            attention: db.prepare("SELECT visit, disposition, number FROM observations WHERE disposition IN ('private','regression-review')").all(),
            reports: db.prepare('SELECT number, stage FROM jobs ORDER BY rowid').all(),
        };
    }

    // One observer worker. Site work never has to be replayed to retry reporting.
    async function processQueue() {
        if (!enabled()) return;
        const pending = creditRetry() > now() ? [] :
            db.prepare('SELECT payload FROM visits WHERE reviewed=0 ORDER BY rowid').all();
        const toFile = db.prepare("SELECT * FROM jobs WHERE stage IN ('ready','creating')");
        const toPlace = db.prepare("SELECT * FROM jobs WHERE stage IN ('created','placing')");
        const errors: unknown[] = [];
        if (pending.length || toFile.get()) {
            const { repo, issues, canFile } = tracker.list();
            for (const row of pending) {
                if (!enabled() || ledger.status().paused) break;
                try { await review(visitSchema.parse(JSON.parse(String(row.payload))), issues); }
                catch (error) {
                    errors.push(error);
                    if (error instanceof OpenAICreditError) break;
                }
            }
            // Hold before claiming a mutation. Existing uncertain receipts still need reconciliation.
            if (!canFile) db.exec("UPDATE jobs SET stage='public-review' WHERE stage='ready'");
            for (const job of toFile.all() as Job[]) {
                if (!enabled()) return;
                try { file(job, repo, issues); }
                catch (error) { errors.push(error); }
            }
        }
        const remaining = toPlace.all() as Job[];
        if (remaining.length && enabled()) {
            const board = tracker.board();
            for (const job of remaining) {
                if (!enabled()) return;
                try { place(job, board); }
                catch (error) { errors.push(error); }
            }
        }
        if (errors.length) throw new AggregateError(errors, 'Reporting incomplete. Check status and retry');
    }

    let tail = Promise.resolve();
    function drain() {
        const run = tail.then(processQueue);
        tail = run.catch(() => {});
        return run;
    }

    function enqueue(input: Visit, note?: string) {
        const visit = visitSchema.parse(input);
        const payload = JSON.stringify(visit);
        const saved = db.prepare('INSERT OR IGNORE INTO visits(id,payload) VALUES(?,?)').run(visit.id, payload);
        if (db.prepare('SELECT payload FROM visits WHERE id=?').get(visit.id)?.payload !== payload) {
            throw Error('Visit id already used for different evidence');
        }
        if (saved.changes && note) db.prepare('INSERT INTO journal VALUES(?,?,?)').run(visit.id, visit.actor, note);
    }

    async function finish(input: Visit, note?: string) {
        enqueue(input, note);
        await drain();
    }

    const active = new Map<Person, string>();
    async function visit(brief: Parameters<typeof runVisit>[0], browser: Browser, companyClock?: () => number) {
        if (active.has(brief.actor) || active.size >= 2) throw Error('Profile or worker busy');
        if ([...active.values()].includes(brief.id) || db.prepare('SELECT 1 FROM visits WHERE id=?').get(brief.id)) {
            throw Error('Existing visit. Retry reporting without repeating browser actions');
        }
        active.set(brief.actor, brief.id);
        try {
            return await runVisit(brief, browser, finish, ask, companyClock);
        } finally {
            active.delete(brief.actor);
        }
    }
    function journal(person: Person) {
        return db.prepare('SELECT note FROM journal WHERE actor=? ORDER BY rowid DESC LIMIT 6')
            .all(person).reverse().map(row => String(row.note));
    }
    return { finish, enqueue, drain, status, close: () => db.close(), visit, journal, canVisit, retryCredit };
}
