import type { DatabaseSync } from 'node:sqlite';
import { randomUUID } from 'node:crypto';
import { pilotWindow, spendingRoom, startPilot, type Duration } from './budget.ts';
import { calendar, openingQuestion, original, weeklyGoal, type Slot } from './calendar.ts';
import { companyTime, deliveryFor, localTime, schedule, type Shift } from './company.ts';
import type { Delivery } from './mail.ts';
import { team, people, type Person } from './models.ts';
import { choose, opportunities, type History } from './dispatch.ts';
import type { Priorities } from './work.ts';
import { ProfileError } from './profile.ts';
import type { Browser } from './visit.ts';
import type { runtime } from './runtime.ts';

export type Open = (person: Person, beforeWrite: () => void, company?: { delivery?: Delivery }) => Promise<{
    browser: Browser; build: string; close(): Promise<void>;
}>;
const minute = 60000;
const routineAdvance = 0.15;
const handoffAdvance = 0.60;

export function scheduler(db: DatabaseSync, worker: ReturnType<typeof runtime>, open: Open, now = Date.now,
    checkWork?: (person: Person) => Promise<Priorities>) {
    db.exec(
        'CREATE TABLE IF NOT EXISTS control(id INTEGER PRIMARY KEY, enabled INTEGER DEFAULT 0, ' +
            'heartbeat INTEGER, retry INTEGER DEFAULT 0, reportingError INTEGER DEFAULT 0);' +
        'INSERT OR IGNORE INTO control(id) VALUES(1);' +
        'CREATE TABLE IF NOT EXISTS requests(actor TEXT PRIMARY KEY, id TEXT, goal TEXT, queued INTEGER);' +
        'CREATE TABLE IF NOT EXISTS shift_context(visit TEXT PRIMARY KEY, goal TEXT, resolved TEXT, checked INTEGER);' +
        'CREATE TABLE IF NOT EXISTS deliveries(visit TEXT PRIMARY KEY, record INTEGER);' +
        'CREATE TABLE IF NOT EXISTS shifts(id TEXT PRIMARY KEY, actor TEXT, scheduled TEXT, state TEXT, ' +
            'attempted INTEGER DEFAULT 0, started INTEGER, finished INTEGER, lease INTEGER);' +
        'CREATE INDEX IF NOT EXISTS shifts_state ON shifts(state);'
    );
    const expired = () => now() >= (pilotWindow(db)?.ends ?? Infinity);
    const enabled = () => !expired() && db.prepare('SELECT enabled FROM control WHERE id=1').get()?.enabled === 1;
    function setEnabled(active: boolean) {
        if (active && expired()) throw Error('Pilot finished');
        db.prepare('UPDATE control SET enabled=? WHERE id=1').run(Number(active));
    }

    let plan: { start: number; slots: Shift[] } | undefined;
    function companyPlan(start: number) {
        if (plan?.start !== start) plan = { start, slots: schedule(start) };
        return plan.slots;
    }

    function beginPilot(days: Duration = 1) {
        db.exec('BEGIN IMMEDIATE');
        try {
            if (enabled() || db.prepare("SELECT 1 FROM shifts WHERE state='active'").get() ||
                db.prepare('SELECT 1 FROM requests').get() || worker.status().unreviewed.length) {
                throw Error('Pilot already configured or work still pending');
            }
            const time = now();
            startPilot(db, time, days);
            // Bring forward one upcoming visit during local working hours so we
            // can check the service immediately without duplicating that shift.
            const calendars = original.map(person => calendar(person, time));
            if (days === 1 && !calendars.some(c => c.due)) {
                const next = calendars.flatMap(c => {
                    const [hour, minutes] = c.clock.split(':').map(Number);
                    return c.slots.filter(s => hour >= 9 && s.minute > hour * 60 + minutes &&
                        s.minute <= hour * 60 + minutes + 60);
                })[0];
                if (next) db.prepare('INSERT INTO requests VALUES(?,?,?,?)')
                    .run(next.actor, next.id, next.goal, time);
            }
            setEnabled(true);
            db.exec('COMMIT');
        } catch (error) {
            db.exec('ROLLBACK');
            throw error;
        }
    }
    const known = (id: string) => db.prepare('SELECT payload FROM visits WHERE id=?').get(id);
    function closeShift(id: string, fallback: string) {
        const saved = known(id);
        const snapshot = saved ? JSON.parse(String(saved.payload)) : null;
        const state = snapshot?.outcome ?? fallback;
        // Never repeat uncertain writes. Hold just the affected profile for inspection.
        db.prepare("UPDATE shifts SET state=CASE WHEN (attempted=1 OR EXISTS " +
            "(SELECT 1 FROM deliveries WHERE visit=shifts.id AND record IS NULL)) AND ?='interrupted' THEN 'uncertain' ELSE ? END," +
            " finished=?, lease=NULL WHERE id=? AND state='active'").run(state, state, now(), id);
    }
    function claim(slot: Slot) {
        db.exec('BEGIN IMMEDIATE');
        try {
            const count = db.prepare("SELECT count(*) AS n FROM shifts WHERE state='active'").get()!;
            const held = db.prepare("SELECT 1 FROM shifts WHERE actor=? AND state IN ('active','uncertain','login')").get(slot.actor);
            const accepted = enabled() && !held && Number(count.n) < 2 && !known(slot.id) &&
                db.prepare("INSERT OR IGNORE INTO shifts(id,actor,scheduled,state,started,lease) VALUES(?,?,?,'active',?,?)")
                    .run(slot.id, slot.actor, slot.local, now(), now() + 15 * minute).changes;
            if (accepted) {
                db.prepare('INSERT INTO shift_context(visit,goal) VALUES(?,?)').run(slot.id, slot.goal);
                db.prepare('DELETE FROM requests WHERE id=?').run(slot.id);
            }
            db.exec('COMMIT');
            return !!accepted;
        } catch (error) {
            db.exec('ROLLBACK');
            throw error;
        }
    }

    function deferReports() {
        db.prepare('UPDATE control SET retry=?, reportingError=1 WHERE id=1').run(now() + 15 * minute);
    }
    async function perform(slot: Slot | Shift, companyClock?: () => number) {
        if (worker.status().budget.paused || !worker.canVisit(slot.actor) || !claim(slot)) return;
        const check = () => {
            if (!enabled() || !db.prepare("SELECT 1 FROM shifts WHERE id=? AND state='active' AND lease>?").get(slot.id, now())) {
                throw Error('Paused or expired visit');
            }
        };
        let session: Awaited<ReturnType<Open>> | undefined;
        let fallback = 'interrupted';
        try {
            const letter = 'cycle' in slot ? deliveryFor(slot) : undefined;
            const delivery = letter && {
                letter,
                begin() {
                    // This receipt is separate from employee saves. A missing
                    // acknowledgement holds the profile instead of retrying.
                    if (!enabled() || !db.prepare(
                        "INSERT INTO deliveries(visit) SELECT id FROM shifts WHERE id=? AND state='active' AND lease>? " +
                        'AND EXISTS(SELECT 1 FROM control WHERE id=1 AND enabled=1)'
                    ).run(slot.id, now()).changes) throw Error('Paused or expired visit');
                },
                saved(id: number) {
                    db.prepare('UPDATE deliveries SET record=? WHERE visit=? AND record IS NULL').run(id, slot.id);
                },
            };
            session = await open(slot.actor, () => {
                if (!enabled() || !db.prepare(
                    "UPDATE shifts SET attempted=1 WHERE id=? AND state='active' AND lease>? " +
                    'AND EXISTS(SELECT 1 FROM control WHERE id=1 AND enabled=1)'
                ).run(slot.id, now()).changes) {
                    throw Error('Paused or expired visit');
                }
            }, companyClock ? { delivery } : undefined);
            const { browser, build } = session;
            const journal = worker.journal(slot.actor);
            await worker.visit({ id: slot.id, actor: slot.actor, goal: slot.goal, journal, build }, {
                async capture(...args) { check(); return browser.capture(...args); },
                async perform(...args) { check(); return browser.perform(...args); },
            }, companyClock);
        } catch (error) {
            if (error instanceof ProfileError) fallback = 'login';
            if (known(slot.id)) deferReports();
        } finally {
            await session?.close().catch(() => {});
            closeShift(slot.id, fallback);
        }
    }

    const waiting = db.prepare(
        "SELECT DISTINCT json_extract(d.value,'$.to') AS actor FROM shifts s JOIN visits v ON v.id=s.id " +
        "JOIN json_each(v.payload,'$.work.delegated') d WHERE s.started>=? AND json_extract(v.payload,'$.work.available')=1 " +
        "AND NOT EXISTS(SELECT 1 FROM shifts r WHERE r.actor=json_extract(d.value,'$.to') AND r.started>=s.started)"
    );
    let checkingWork = false;
    let nextIdleCheck = 0;
    async function companyShift(start: number, clock: () => number) {
        const slots = companyPlan(start);
        const manual = db.prepare('SELECT actor,id,goal FROM requests ORDER BY queued').all();
        const held = db.prepare("SELECT 1 FROM shifts WHERE actor=? AND state IN ('active','uncertain','login')");
        const available = (actor: Person) => !held.get(actor) && worker.canVisit(actor);
        for (const row of manual) {
            const actor = row.actor as Person;
            if (available(actor)) {
                return perform({ actor, id:String(row.id), local:localTime(actor,clock()), goal:String(row.goal) },clock);
            }
        }
        function plan() {
            const time = now();
            const state = worker.status();
            const room = spendingRoom(time,state.budget);
            if (room === undefined || room < -handoffAdvance || !enabled() || state.unreviewed.length) return;
            const history = db.prepare('SELECT actor,started,state FROM shifts WHERE started>=?').all(start) as History[];
            const all = opportunities(start,time,slots,history,available);
            const early = room < -routineAdvance;
            const pending = early ? new Set(waiting.all(start).map(row => row.actor)) : undefined;
            const options = pending ? all.filter(c => pending.has(c.actor)) : all;
            if (options.length) return { options, early, count:history.length };
        }
        if (checkingWork) return;
        const initial = plan();
        if (!initial) return;
        let work: Priorities | undefined;
        if (checkWork) {
            const rotationDue = !initial.early && initial.options.some(c => c.routine);
            if (now() < nextIdleCheck && !rotationDue) return;
            nextIdleCheck = now() + 6 * minute;
            checkingWork = true;
            try { work = await checkWork(initial.options[0].actor); }
            catch { work = undefined; }
            finally { checkingWork = false; }
        }
        const fresh = plan();
        if (!fresh) return;
        const options = fresh.early ? fresh.options.filter(c => work?.get(c.actor) === 'handoff') : fresh.options;
        const slot = choose(options,work,fresh.count);
        if (slot) await perform(slot,clock);
    }

    async function tick() {
        const time = now();
        if (expired()) setEnabled(false);
        db.prepare('UPDATE control SET heartbeat=? WHERE id=1').run(time);
        for (const row of db.prepare("SELECT id FROM shifts WHERE state='active' AND lease<=?").all(time)) {
            closeShift(String(row.id), 'interrupted');
        }
        if (!enabled()) return;
        const { retry, reportingError } = db.prepare('SELECT retry, reportingError FROM control WHERE id=1').get()!;
        const state = worker.status();
        if (state.budget.paused) return;
        if (Number(retry) <= time && (reportingError || state.unreviewed.length ||
            state.reports.some(r => ['ready', 'creating', 'created', 'placing'].includes(String(r.stage))))) {
            try {
                await worker.drain();
                db.exec('UPDATE control SET retry=0, reportingError=0 WHERE id=1');
            } catch { deferReports(); }
        }
        const run = pilotWindow(db);
        if (run?.id === 3) {
            const clock = () => companyTime(run.started, now());
            return companyShift(run.started,clock);
        }
        const due = original.flatMap(person => {
            const planned = calendar(person, time);
            const manual = db.prepare('SELECT id,goal FROM requests WHERE actor=?').get(person);
            if (manual) return [{ actor: person, id: String(manual.id), local: planned.date + ' ' + planned.clock,
                goal: String(manual.goal), minute: 0 }];
            if (!planned.due) return [];
            if (run?.id === 2) {
                return [{ ...planned.due, goal: weeklyGoal(person, planned.due.goal, time - run.started) }];
            }
            if (person === 'jo' && !db.prepare("SELECT 1 FROM journal WHERE actor='jo'").get() &&
                !db.prepare("SELECT 1 FROM shifts WHERE actor='jo' AND state='completed'").get()) {
                return [{ ...planned.due, goal: openingQuestion }];
            }
            return [planned.due];
        });
        await Promise.all(due.map(s => perform(s)));
    }

    function status() {
        const c = db.prepare('SELECT * FROM control WHERE id=1').get()!;
        const timestamp = (n: unknown) => n ? new Date(Number(n)).toISOString() : null;
        const last = db.prepare("SELECT max(finished) AS time FROM shifts WHERE state='completed'").get()!;
        const busy = db.prepare("SELECT 1 FROM shifts WHERE state='active' AND lease>?").get(now());
        const run = pilotWindow(db);
        const virtual = run?.id === 3 ? companyTime(run.started, Math.min(now(), run.ends)) : null;
        return {
            enabled: enabled(), heartbeat: timestamp(c.heartbeat), reportingRetry: timestamp(c.retry),
            heartbeatOverdue: !busy && (!c.heartbeat || now() - Number(c.heartbeat) > 3 * minute),
            lastCompleted: timestamp(last.time),
            queued: db.prepare('SELECT actor,id FROM requests').all(),
            heldProfiles: db.prepare("SELECT actor, id, state FROM shifts WHERE state IN ('uncertain','login')").all(),
            recent: db.prepare('SELECT id,state,started,finished FROM shifts ORDER BY started DESC LIMIT 10').all()
                .map(r => ({ id: r.id, state: r.state, started: timestamp(r.started), finished: timestamp(r.finished) })),
            companyTime: timestamp(virtual),
            today: virtual && run ? people.map(person => ({
                person, zone: team[person].zone,
                visits: companyPlan(run.started).filter(s => s.actor === person &&
                    s.local.slice(0, 10) === localTime(person, virtual).slice(0, 10)).map(s => s.local),
            })) : original.map(person => ({
                person, zone: team[person].zone, visits: calendar(person, now()).slots.map(slot => slot.local),
            })),
            ...worker.status(),
        };
    }

    function release(id: string) {
        // Operator has checked the old save or repaired login. Only future visits can run.
        db.prepare("UPDATE shift_context SET resolved=(SELECT state FROM shifts WHERE id=?),checked=? " +
            "WHERE visit=? AND EXISTS(SELECT 1 FROM shifts WHERE id=? AND state IN ('uncertain','login'))")
            .run(id, now(), id, id);
        if (!db.prepare("UPDATE shifts SET state='checked' WHERE id=? AND state IN ('uncertain','login')").run(id).changes) {
            throw Error('No matching hold');
        }
    }
    function request(actor: Person, goal: string) {
        if (!enabled()) throw Error('Paused');
        if (pilotWindow(db)?.id !== 3 && !original.some(p => p === actor)) throw Error('Outside pilot roster');
        db.prepare('INSERT INTO requests VALUES(?,?,?,?)').run(actor, randomUUID(), goal, now());
    }
    function retry() {
        worker.retryCredit();
        db.exec('UPDATE control SET retry=0, reportingError=1 WHERE id=1');
    }
    function report() {
        const run = pilotWindow(db);
        if (!run) throw Error('No pilot configured');
        return {
            ...status(),
            reports: db.prepare("SELECT j.number,j.stage FROM jobs j JOIN observations o ON o.key=j.key " +
                "JOIN shifts s ON o.visit=s.id WHERE o.disposition='queued' AND s.started>=? AND s.started<? ORDER BY j.rowid")
                .all(run.started, run.ends),
            attention: db.prepare("SELECT o.visit,o.disposition,o.number FROM observations o JOIN shifts s ON o.visit=s.id " +
                "WHERE o.disposition IN ('private','regression-review') AND s.started>=? AND s.started<?")
                .all(run.started, run.ends),
            costs: db.prepare('SELECT day,model,count(*) AS calls, count(receipts.cost) AS settled, count(rejections.cost) AS rejected, ' +
                'coalesce(sum(actual),0)/1e6 AS estimatedUSD, ' +
                'coalesce(sum(CASE WHEN actual IS NULL THEN reserved ELSE 0 END),0)/1e6 AS heldUSD, ' +
                'sum(input) AS inputTokens,sum(output) AS outputTokens FROM costs LEFT JOIN receipts ON receipts.cost=id ' +
                'LEFT JOIN rejections ON rejections.cost=id ' +
                'WHERE id>? GROUP BY day,model ORDER BY day,model').all(run.baseline),
            visits: db.prepare('SELECT s.id,s.actor,s.scheduled,s.started,s.finished,s.state,s.attempted AS writeAttempted, ' +
                '(SELECT record FROM deliveries WHERE visit=s.id) AS deliveredRecord, ' +
                'v.reviewed,json_extract(v.payload,\'$.build\') AS build,json_array_length(v.payload,\'$.evidence\') AS steps ' +
                'FROM shifts s LEFT JOIN visits v ON s.id=v.id WHERE s.started>=? AND s.started<? ORDER BY s.started')
                .all(run.started, run.ends),
            findings: db.prepare('SELECT o.visit,o.disposition,coalesce(o.number,j.number) AS number,j.stage FROM observations o ' +
                'JOIN shifts s ON o.visit=s.id LEFT JOIN jobs j ON o.key=j.key WHERE s.started>=? AND s.started<?')
                .all(run.started, run.ends),
        };
    }
    return { enabled, setEnabled, beginPilot, tick, status, report, release, request, retry };
}
