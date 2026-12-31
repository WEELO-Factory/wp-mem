import { existsSync, statSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { pathToFileURL } from 'node:url';
import type { Model } from './models.ts';
import { companyDays } from './company.ts';

// Integer microdollars. Short-context, standard-tier requests with no paid tools.
// Reserve the most expensive enabled input rate, including possible cache writes.
// https://developers.openai.com/api/docs/pricing/
// https://platform.claude.com/docs/en/about-claude/pricing
const prices = {
    'gpt-6.2-sol': { input: 2.5, output: 10 },
    'claude-opus-5-5': { input: 8, output: 20 },
    'gpt-6.3-astra': { input: 10, output: 40 },
};
const limit = 5_000_000;
const day = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Vienna', dateStyle: 'short' });
export class BudgetPaused extends Error {}

export type BudgetState = ReturnType<ReturnType<typeof budget>['status']>;
const minimumVisit = 0.60;
const finalVisitAndReview = 1.40;

export function spendingRoom(time: number, state: BudgetState) {
    const pilot = state.pilot;
    if (!pilot || state.paused || state.remaining < minimumVisit ||
        pilot.limit - pilot.spent - pilot.held < finalVisitAndReview ||
        time + 15 * 60000 >= Date.parse(pilot.ends)) return;
    const midnight = (utc: number) => {
        const date = new Date(utc).toISOString().slice(0,10);
        const hours = day.format(utc - 7200000) === date ? 2 : 1;
        return utc - hours * 3600000;
    };
    const date = Date.parse(state.date + 'T00:00:00Z');
    const start = Math.max(midnight(date), Date.parse(pilot.started));
    const end = Math.min(midnight(date + 86400000), Date.parse(pilot.ends));
    if (time < start || time >= end || day.format(time) !== state.date) return;
    const used = state.spent + state.held;
    return (used + state.remaining) * (time - start) / (end - start) - used;
}

type Pilot = { id: number; started: number; ends: number; baseline: number; exhausted: number };
export function pilotWindow(db: DatabaseSync) {
    return db.prepare('SELECT * FROM pilot ORDER BY id DESC LIMIT 1').get() as Pilot | undefined;
}

// A normal read-only open can recreate the WAL and its index after a clean
// shutdown. Only use immutable mode on a standalone file. A live connection
// needs SQLite's locking and WAL reader to see the last committed roster.
export function inspectPilot(file: string) {
    const before = statSync(file, { bigint: true, throwIfNoEntry: false });
    if (!before) return;
    const wal = existsSync(file + '-wal');
    if (wal !== existsSync(file + '-shm') || existsSync(file + '-journal')) {
        throw Error('Incomplete ledger or pending recovery');
    }
    const location = wal ? file : pathToFileURL(file).href + '?immutable=1';
    using db = new DatabaseSync(location, { readOnly: true });
    const initialized = db.prepare("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='pilot'").get();
    const pilot = initialized ? pilotWindow(db) : undefined;
    if (!wal && (existsSync(file + '-wal') || statSync(file, { bigint: true }).ctimeNs !== before.ctimeNs)) {
        throw Error('Ledger changed during preflight');
    }
    return pilot;
}

// Called in the same transaction that enables the scheduler. Reopening the CLI
// or restarting launchd never extends an existing window or clears its spending.
export type Duration = 1 | 7 | typeof companyDays;
export function startPilot(db: DatabaseSync, started: number, days: Duration = 1) {
    const previous = pilotWindow(db);
    const expected = days === 1 ? 0 : days === 7 ? 1 : days === companyDays ? 2 : -1;
    if ((previous?.id ?? 0) !== expected || (previous && previous.ends > started)) {
        throw Error('Pilot already configured or previous trial incomplete');
    }
    db.prepare('INSERT INTO pilot(started,ends,baseline) SELECT ?,?,coalesce(max(id),0) FROM costs')
        .run(started, started + days * 86400000);
}

type Usage = { input_tokens: number; output_tokens: number; cache_creation_input_tokens?: number; cache_read_input_tokens?: number };

function estimate(model: Model, input: number, output: number) {
    return Math.ceil(input * prices[model].input + output * prices[model].output);
}

function charge(model: Model, usage: Usage) {
    const { input_tokens: input, output_tokens: output, cache_creation_input_tokens: written = 0, cache_read_input_tokens: read = 0 } = usage;
    if (![input, output, written, read].every(n => Number.isSafeInteger(n) && n >= 0) || input === 0) {
        throw Error('Usage unavailable. Keeping full reservation');
    }
    // OpenAI's input count includes its cache breakdown. Claude reports cache tokens
    // separately. Ignore read discounts, and charge possible OpenAI writes at full price.
    if (model === 'claude-opus-5-5') return 4 * (input + read) + 8 * written + 20 * output;
    return estimate(model, input, output);
}

export function budget(db: DatabaseSync, now = Date.now) {
    db.exec(
        'CREATE TABLE IF NOT EXISTS costs(id INTEGER PRIMARY KEY, day TEXT, model TEXT, reserved INTEGER, actual INTEGER);' +
        'CREATE TABLE IF NOT EXISTS pilot(id INTEGER PRIMARY KEY, started INTEGER, ends INTEGER, baseline INTEGER, exhausted INTEGER DEFAULT 0);' +
        'CREATE TABLE IF NOT EXISTS receipts(cost INTEGER PRIMARY KEY, input INTEGER, output INTEGER, cacheRead INTEGER, cacheWritten INTEGER);' +
        'CREATE TABLE IF NOT EXISTS rejections(cost INTEGER PRIMARY KEY, status INTEGER NOT NULL);' +
        'CREATE INDEX IF NOT EXISTS costs_day ON costs(day);' +
        'CREATE TABLE IF NOT EXISTS pauses(day TEXT PRIMARY KEY);'
    );
    function status() {
        const time = now();
        const date = day.format(time);
        const row = db.prepare('SELECT coalesce(sum(actual),0) AS spent, ' +
            'coalesce(sum(CASE WHEN actual IS NULL THEN reserved ELSE 0 END),0) AS held FROM costs WHERE day=?').get(date)!;
        const spent = Number(row.spent), held = Number(row.held);
        const window = pilotWindow(db);
        const totals = window && db.prepare('SELECT coalesce(sum(actual),0) AS spent, ' +
            'coalesce(sum(CASE WHEN actual IS NULL THEN reserved ELSE 0 END),0) AS held FROM costs WHERE id>?')
            .get(window.baseline);
        const ceiling = limit * (window?.id === 3 ? companyDays : window?.id === 2 ? 7 : 1);
        const available = ceiling - Number(totals?.spent ?? 0) - Number(totals?.held ?? 0);
        const pilot = window && {
            id: window.id, limit: ceiling / 1e6,
            started: new Date(window.started).toISOString(), ends: new Date(window.ends).toISOString(),
            spent: Number(totals?.spent) / 1e6, held: Number(totals?.held) / 1e6,
            expired: time >= window.ends, exhausted: !!window.exhausted || available <= 0,
        };
        return {
            date, currency: 'USD', limit: limit / 1e6, spent: spent / 1e6, held: held / 1e6,
            remaining: Math.max(0, Math.min(available, limit - spent - held)) / 1e6, pilot,
            paused: !!(pilot?.expired || pilot?.exhausted) || spent + held >= limit ||
                !!db.prepare('SELECT 1 FROM pauses WHERE day=?').get(date),
        };
    }

    function reserve(model: Model, textBytes: number, image: boolean, output: number) {
        // One token per UTF-8 byte is conservative for text. Bound the fixed 1180x840
        // viewport separately and include schema, framing and tokenizer overhead.
        const input = textBytes + 4096 + (image ? 16384 : 0);
        if (!Number.isSafeInteger(input) || input < 4096 || input > 200000 ||
            !Number.isSafeInteger(output) || output <= 0) throw Error('Request outside supported billing bounds');
        const amount = estimate(model, input, output);
        let id: number | bigint | undefined;
        db.exec('BEGIN IMMEDIATE');
        try {
            const state = status();
            if (!state.paused && amount <= Math.round(state.remaining * 1e6)) {
                id = db.prepare('INSERT INTO costs(day,model,reserved) VALUES(?,?,?)').run(state.date, model, amount).lastInsertRowid;
            } else if (state.pilot && !state.pilot.expired && amount >
                Math.round((state.pilot.limit - state.pilot.spent - state.pilot.held) * 1e6)) {
                db.prepare('UPDATE pilot SET exhausted=1 WHERE id=?').run(state.pilot.id);
            } else if (!state.pilot?.expired && !state.pilot?.exhausted) {
                db.prepare('INSERT OR IGNORE INTO pauses VALUES(?)').run(state.date);
            }
            db.exec('COMMIT');
        } catch (error) {
            db.exec('ROLLBACK');
            throw error;
        }
        if (!id) throw new BudgetPaused('Budget or pilot limit reached');
        const receipt = id;
        function settle(usage: Usage) {
            const actual = charge(model, usage);
            db.prepare('UPDATE costs SET actual=? WHERE id=? AND actual IS NULL').run(actual, receipt);
            db.prepare('INSERT OR IGNORE INTO receipts VALUES(?,?,?,?,?)').run(receipt, usage.input_tokens,
                usage.output_tokens, usage.cache_read_input_tokens ?? 0, usage.cache_creation_input_tokens ?? 0);
            if (actual > amount) {
                db.exec('UPDATE pilot SET exhausted=1 WHERE id=(SELECT max(id) FROM pilot)');
                db.prepare('INSERT OR IGNORE INTO pauses VALUES(?)').run(day.format(now()));
                throw new BudgetPaused('Unexpected usage exceeded the reserved amount');
            }
        }
        // Only explicit request rejections are free. Network errors, timeouts,
        // unexpected bodies and server failures retain the reservation.
        settle.reject = (status: number) => {
            if (![400, 401, 403, 404, 422, 429].includes(status)) return;
            db.prepare('INSERT OR IGNORE INTO rejections VALUES(?,?)').run(receipt, status);
            db.prepare('UPDATE costs SET actual=0 WHERE id=? AND actual IS NULL').run(receipt);
        };
        return settle;
    }
    return { status, reserve };
}
