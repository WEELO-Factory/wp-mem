import { createHash } from 'node:crypto';
import { isDeepStrictEqual } from 'node:util';
import { z } from 'zod';
import { address } from './mail.ts';
import { people, team, type Person } from './models.ts';

const id = z.int().positive();
const author = z.object({ id: z.int().nonnegative() });
export const rowSchema = z.object({
    id, dbId: id, title: z.string(), postStatus: z.string(), revision: id, lastEditor: author, creator: author,
    fields: z.record(z.string(), z.unknown()).or(z.tuple([]).transform((): Record<string, unknown> => ({}))),
});
export type Row = z.infer<typeof rowSchema>;

const ref = z.string().regex(/^BF-[a-f0-9]{10}$/);
const status = z.enum(['Open','Accepted','Blocked','In review','Done']);
const response = z.enum(['accepted','blocked','challenged']);
const assignment = z.strictObject({
    ref, discovery: z.enum(['unseen','found','missed','assisted']),
    status: status.or(z.literal('changed')),
    needsResponse: z.boolean(),
    linked: z.array(z.enum(people)).max(people.length),
    response: response.optional(),
    privateResponse: response.optional(),
    completed: z.literal(true).optional(),
    evidenceUpdated: z.literal(true).optional(),
});
export const workEvidence = z.strictObject({
    available: z.boolean(), mailChecked: z.boolean(), waiting: z.int().nonnegative(),
    replies: z.int().nonnegative().optional(),
    writeChecks: z.strictObject({ attempted: z.int().nonnegative(), readBack: z.int().nonnegative() }).optional(),
    otherWrites: z.strictObject({ attempted: z.int().nonnegative(), httpOk: z.int().nonnegative() }).optional(),
    tasks: z.array(assignment).max(1000),
    delegated: z.array(z.strictObject({ from: ref, task: ref, to: z.enum(people) })).max(25),
});
export type WorkEvidence = z.infer<typeof workEvidence>;
export type WorkFrame = { evidence: WorkEvidence; focus?: string; assist: boolean; saving?: boolean };
export type Screen = { record: number; heading: string; table: number; safe: boolean };

function reference(row: Row) {
    return 'BF-' + createHash('sha256').update(row.dbId + '/' + row.id).digest('hex').slice(0, 10);
}

export function pendingThreads(actor: Person, rows: Row[]) {
    const pending = new Set<string>();
    const me = address(actor);
    for (const {title, fields, postStatus} of [...rows].sort((a,b) => a.id - b.id)) {
        if (postStatus !== 'publish') continue;
        if (fields.to === me) pending.add(JSON.stringify([title,fields.from]));
        if (fields.from === me) pending.delete(JSON.stringify([title,fields.to]));
    }
    return pending;
}

export function pendingMail(actor: Person, rows: Row[]) {
    return pendingThreads(actor,rows).size;
}

type Assignment = z.infer<typeof assignment>;
const seen = (task: Assignment) => task.discovery === 'found' || task.discovery === 'assisted';
function delegatedEnough(task: Assignment, actor: Person) {
    if (actor === 'alex') return task.linked.includes('mina') && task.linked.includes('noor');
    return (actor !== 'mina' && actor !== 'noor') || task.linked.length > 0;
}

function resetResponse(task: Assignment, nextStatus: Assignment['status']) {
    task.status = nextStatus;
    task.needsResponse = true;
    delete task.response;
    delete task.privateResponse;
    delete task.completed;
    delete task.evidenceUpdated;
}

function answered(row: Row, user: number) {
    const f = row.fields;
    return row.lastEditor.id === user && (f.status === 'Accepted' ||
        ((f.status === 'Blocked' || f.status === 'In review') && typeof f.evidence === 'string' && !!f.evidence.trim()));
}

export const urgency = { followup:1, mail:2, assignment:3, blocker:4, handoff:5 };
export type Priorities = Map<Person, keyof typeof urgency>;

export function priorities(members: Map<number,Person>, tasks: Row[], mail: Row[]) {
    const result: Priorities = new Map();
    function offer(actor: Person, reason: keyof typeof urgency) {
        const previous = result.get(actor);
        if (!previous || urgency[reason] > urgency[previous]) result.set(actor, reason);
    }
    for (const actor of members.values()) {
        if (pendingMail(actor,mail)) offer(actor,'mail');
    }
    for (const row of tasks) {
        const { owner, status: state } = row.fields;
        if (row.postStatus !== 'publish' || state === 'Done' || typeof owner !== 'number') continue;
        const actor = members.get(owner);
        if (!actor) continue;
        const manager = team[actor].reportsTo;
        if (!answered(row,owner)) {
            const delegated = manager && members.get(row.lastEditor.id) === manager;
            offer(actor,delegated ? 'handoff' : 'assignment');
        } else if (state === 'Accepted') offer(actor,'followup');
        else if (manager) offer(manager,'blocker');
    }
    return result;
}

export function needsReview(work: WorkEvidence, actor: Person) {
    return !work.available || (work.waiting > 0 && !work.mailChecked) ||
        work.tasks.some(t => !seen(t) || t.status === 'changed' ||
            (actor === 'sam' ? !t.privateResponse : t.needsResponse || !delegatedEnough(t, actor)));
}

export const objective = z.enum(['respond','delegate','reply','deliver','prepare','read','check']);
export type Objective = z.infer<typeof objective>;

function taskObjective(task: Assignment, actor: Person) {
    if (task.completed || task.status === 'changed') return;
    if (actor === 'sam') return 'read';
    if (task.needsResponse) return 'respond';
    if (task.status === 'Accepted' && !delegatedEnough(task,actor)) return 'delegate';
    return 'deliver';
}

export function visitObjective(work: WorkEvidence, actor: Person): Objective {
    if (!work.available) return 'check';
    if (actor === 'sam') return 'read';
    const tasks = work.tasks.map(t => taskObjective(t,actor));
    if (tasks.includes('respond')) return 'respond';
    if (tasks.includes('delegate')) return 'delegate';
    if (work.waiting > 0) return 'reply';
    if (tasks.includes('deliver')) return 'deliver';
    return 'prepare';
}

export function instructorNote(work: WorkEvidence, note: string) {
    for (const task of work.tasks) {
        if (!seen(task)) continue;
        const answer = new RegExp('(?:^|\\s)' + task.ref + ' (accepted|blocked|challenged)\\b', 'i').exec(note);
        if (answer) task.privateResponse = response.parse(answer[1].toLowerCase());
    }
}

export function workReview(user: number, members: Map<number,Person>, rows: Row[], waiting: number) {
    const actor = z.enum(people).parse(members.get(user));
    const before = new Map(rows.map(row => [row.id, row]));
    const mine = new Map<number,Assignment>();
    const delegated: WorkEvidence['delegated'] = [];
    let mailChecked = false;
    let reading = 0;
    const owned = (row: Row) => row.postStatus === 'publish' && row.fields.owner === user;
    const assigned = (row: Row) => owned(row) && row.fields.status !== 'Done';
    const sameCompletion = (task: Assignment, old: Row, current: Row) =>
        task.completed && owned(current) && current.fields.status === 'Done' && current.fields.evidence === old.fields.evidence;
    for (const row of rows) {
        if (!assigned(row)) continue;
        mine.set(row.id, { ref: reference(row), discovery: 'unseen', status: status.parse(row.fields.status || 'Open'),
            needsResponse: !answered(row,user), linked: [] });
    }

    function handoff(row: Row) {
        const f = row.fields;
        const to = typeof f.owner === 'number' && members.get(f.owner);
        if (row.postStatus !== 'publish' || !to || team[to].reportsTo !== actor ||
            (row.creator.id !== user && row.lastEditor.id !== user) ||
            !z.iso.date().safeParse(f.due_date).success || typeof f.outcome !== 'string') return;
        const [tag, ...words] = f.outcome.trim().split(/\s+/);
        const parent = [...mine.values()].find(p => p.ref === tag);
        if (parent && words.length) return { parent, to };
    }

    function refreshLinks() {
        for (const task of mine.values()) task.linked = [];
        for (const row of before.values()) {
            const link = handoff(row);
            if (link && !link.parent.linked.includes(link.to)) link.parent.linked.push(link.to);
        }
    }
    refreshLinks();

    function frame(screen: Screen, mailbox?: number): WorkFrame {
        if (mailbox && screen.table === mailbox && screen.heading === 'Email') mailChecked = true;
        const task = mine.get(screen.record);
        const row = before.get(screen.record);
        let focus: string | undefined;
        if (task && row && row.title === screen.heading && task.status !== 'changed') {
            if (!seen(task)) task.discovery = task.discovery === 'missed' ? 'assisted' : 'found';
            focus = task.ref;
        }
        reading = focus ? screen.record : 0;
        return { evidence: { available:true, waiting, mailChecked, tasks:[...mine.values()], delegated },
            focus, assist:screen.safe && !focus && !!missing() };
    }

    function missing() {
        let next: Row | undefined;
        let highest = 0;
        for (const [key, task] of mine) {
            if (!before.has(key)) continue;
            if (task.discovery === 'missed' || (actor !== 'sam' && seen(task) && task.needsResponse)) return;
            if (task.discovery !== 'unseen') continue;
            const candidate = pending(key);
            if (!candidate) continue;
            const step = taskObjective(task,actor);
            const priority = step === 'respond' ? 3 : step === 'delegate' ? 2 : 1;
            if (priority > highest) {
                next = candidate;
                highest = priority;
            }
        }
        return next;
    }

    function pending(key: number) {
        const task = mine.get(key);
        const row = before.get(key);
        if (task && (reading !== key || task.status === 'changed') && row && (assigned(row) || task.completed)) return row;
    }

    function validate(row: Row, current: Row) {
        const task = mine.get(row.id);
        if (!task || pending(row.id) !== row) return false;
        const complete = sameCompletion(task,row,current);
        if (current.dbId !== row.dbId || current.id !== row.id || current.revision < row.revision ||
            (!complete && !assigned(current))) {
            before.delete(row.id);
            resetResponse(task,'changed');
            return false;
        }
        if (current.revision > row.revision || task.status === 'changed') {
            before.set(row.id, current);
            if (!complete) resetResponse(task,status.parse(current.fields.status || 'Open'));
        }
        return true;
    }

    function missed(row: Row, current: Row) {
        if (missing() !== row || !validate(row,current)) return false;
        mine.get(row.id)!.discovery = 'missed';
        return true;
    }

    function changed(row: Row) {
        const old = before.get(row.id);
        if (!old || old.dbId !== row.dbId || old.revision >= row.revision) return;
        const task = mine.get(row.id);
        before.set(row.id, row);
        if (!task) return refreshLinks();
        if (sameCompletion(task,old,row)) return;
        if (!assigned(row)) before.delete(row.id);
        resetResponse(task,'changed');
    }

    function saved(row: Row, submitted?: { title?: string; fields?: Row['fields']; revision?: number }) {
        const old = before.get(row.id);
        if (row.lastEditor.id !== user ||
            (old ? row.dbId !== old.dbId || row.revision <= old.revision : row.creator.id !== user)) return;
        const t = mine.get(row.id);
        const f = row.fields;
        if (row.postStatus !== 'publish' || (t && f.owner !== user)) return changed(row);
        if (t) {
            if (!old) return;
            before.set(row.id, row);
            if (sameCompletion(t,old,row)) return;
            const consecutive = row.revision === old.revision + 1;
            if (!consecutive) resetResponse(t,status.parse(f.status || 'Open'));
            const unchanged = consecutive && seen(t) && row.title === old.title &&
                isDeepStrictEqual(submitted, { title:old.title, fields:{}, revision:old.revision }) &&
                isDeepStrictEqual(row.fields, old.fields);
            const explicit = submitted?.revision === row.revision - 1 && submitted.fields?.status === f.status;
            const reconfirmed = t.needsResponse && answered(row,user) && (explicit || unchanged);
            if ((!consecutive || t.status === 'changed') && !reconfirmed) return;
            if (f.status !== 'Accepted' || f.evidence !== old.fields.evidence) {
                delete t.evidenceUpdated;
                if (consecutive && seen(t) && t.status === 'Accepted' && !t.needsResponse && f.status === 'Accepted' &&
                    answered(old,user) && typeof f.evidence === 'string' && f.evidence.trim() &&
                    submitted?.revision === old.revision && submitted.fields?.evidence === f.evidence) t.evidenceUpdated = true;
            }
            if (!reconfirmed && f.status === old.fields.status &&
                (f.status === 'Accepted' || f.evidence === old.fields.evidence)) return;
            const accepted = t.status === 'Accepted' && !t.needsResponse;
            t.status = status.parse(f.status);
            delete t.completed;
            if (t.status !== 'Done') delete t.response;
            t.needsResponse = !answered(row,user);
            const reason = typeof f.evidence === 'string' && f.evidence.trim().length > 0;
            if (t.status === 'Accepted') t.response = 'accepted';
            if (t.status === 'Blocked' && reason) t.response = 'blocked';
            if (t.status === 'In review' && reason) t.response = 'challenged';
            if (t.status === 'Done' && seen(t) && accepted && answered(old,user) &&
                reason && delegatedEnough(t,actor)) {
                t.completed = true;
                t.needsResponse = false;
            }
            return;
        }
        before.set(row.id, row);
        refreshLinks();
        const link = handoff(row);
        if (!link || f.status !== 'Open' || (old && handoff(old)?.to === link.to && old.fields.outcome === f.outcome)) return;
        const { parent, to } = link;
        if (seen(parent) && parent.status === 'Accepted' && !parent.needsResponse &&
            !delegated.some(d => d.task === reference(row))) {
            delegated.push({ from:parent.ref, task:reference(row), to });
        }
    }
    return { frame, missing, missed, pending, validate, saved, changed };
}
