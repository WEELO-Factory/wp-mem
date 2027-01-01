import type { DatabaseSync } from 'node:sqlite';
import { people, team, type Person } from './models.ts';
import { companyTime } from './company.ts';
import { safeText, visitSchema, type Visit } from './visit.ts';
import { workEvidence, type WorkEvidence } from './work.ts';

export const repo = 'https://github.com/WEELO-Factory/wp-mem';
export const branch = 'blue-finch/journal';
const iso = (ms: number | null) => ms ? new Date(ms).toISOString() : null;
const clock = (ms: number, timeZone: string) => new Intl.DateTimeFormat('sv-SE', {
    timeZone, dateStyle: 'short', timeStyle: 'medium',
}).format(ms);

type Detail = { title: string; observed: string; impact: string; evidence: { visit: string; step: number }[] };
type Observation = {
    disposition: string; number: number | null; title: string | null; body: string | null;
    stage: string | null; received: number | null; placed: number | null;
};
type Entry = {
    id: string; actor: Person; state: string; scheduled: string; attempted: number; started: number; finished: number | null;
    payload: string | null; reviewed: number | null; note: string | null; goal: string | null;
    checked: number | null; resolved: string | null; reviewedAt: number | null; details: string | null;
};
type Period = { id: number; started: number; ends: number };

function writeSummary(work: WorkEvidence | undefined, attempted: number, saved: boolean) {
    const checks = work?.writeChecks;
    const other = work?.otherWrites;
    const verified = checks?.readBack || work?.tasks.some(t => t.response || t.completed) || work?.delegated.length;
    const unconfirmed = 'Write attempted, confirmation not captured';
    const task = 'Task save verified by readback';
    if (other?.attempted) {
        const parts = [];
        if (verified) parts.push(task);
        else if (saved) parts.push('Save confirmed on screen');
        if (other.httpOk) parts.push('Server accepted ' + other.httpOk + ' other write' + (other.httpOk === 1 ? '' : 's'));
        if (other.attempted > other.httpOk || (checks && checks.attempted > checks.readBack)) parts.push(unconfirmed);
        return parts.join(' · ');
    }
    if (!verified) return saved ? 'Save confirmed on screen' : attempted ? unconfirmed : 'No content write attempted';
    if (!checks) return attempted ? task + ' · Any other writes remain unverified' : task;
    if (checks.attempted > checks.readBack) {
        return task + ' · ' + (saved ? 'Additional writes lack readback' : unconfirmed);
    }
    return task;
}

// Use the validated account map only for removing identifiers. Never copy a
// credential, an exception message, a raw capture or an unapproved finding.
export function journalData(db: DatabaseSync, logins: string[] = []) {
    const accounts = new RegExp('\\b(?:' + people.join('|') + ')[0-9a-f]{8,}\\b', 'gi');
    const redact = (s: string) => {
        if (!safeText(s) || /\b(?:api[ _-]?key|password|authorization|access[ _-]?token|cookie|secret|nonce|session[ _-]?id)\s*(?:is|=|:)|\b[0-9a-f]{24,}\b|\b[\w-]{25,}\.[\w.-]+/iu.test(s)) {
            return '[redacted]';
        }
        let text = s.replace(accounts, '[account]');
        for (const login of logins) {
            if (login) text = text.replaceAll(new RegExp(login.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi'), '[account]');
        }
        return text;
    };
    const periods = db.prepare('SELECT id,started,ends FROM pilot ORDER BY id').all() as Period[];
    const delivery = periods.some(p => p.id === 3) ? db.prepare('SELECT record FROM deliveries WHERE visit=?') : undefined;
    const rows = db.prepare(
        'SELECT s.*,v.payload,v.reviewed,j.note,c.goal,c.checked,c.resolved,r.reviewed AS reviewedAt,r.details ' +
        'FROM shifts s LEFT JOIN visits v ON v.id=s.id LEFT JOIN journal j ON j.visit=s.id ' +
        'LEFT JOIN shift_context c ON c.visit=s.id LEFT JOIN review_log r ON r.visit=s.id ORDER BY s.started,s.rowid'
    ).all() as Entry[];
    const observations = db.prepare(
        'SELECT o.disposition,coalesce(o.number,j.number) AS number,j.title,j.body,j.stage,f.received,f.placed ' +
        'FROM observations o LEFT JOIN jobs j ON j.key=o.key AND (o.number IS NULL OR o.number=j.number) ' +
        'LEFT JOIN filing_log f ON f.key=j.key WHERE o.visit=? ORDER BY o.rowid'
    );
    // Only re-use titles whose save was acknowledged during a team visit.
    const titles = new Map<string, string>();
    const visits = rows.map(row => {
        const person = team[row.actor];
        const visit: Visit | null = row.payload ? JSON.parse(row.payload) : null;
        const work = workEvidence.safeParse(visit?.work).data;
        const objective = visitSchema.shape.objective.safeParse(visit?.objective).data;
        const requestedOutcome = visitSchema.shape.requestedOutcome.safeParse(visit?.requestedOutcome).data;
        const period = periods.find(p => row.started >= p.started && row.started < p.ends);
        const details: (Detail | null)[] = JSON.parse(row.details ?? '[]');
        const findings = (observations.all(row.id) as Observation[]).map((o, index) => {
            if (o.disposition === 'private') return { disposition: o.disposition, title: 'Private or unsupported observation. Details withheld.' };
            const d = details[index];
            const original = o.disposition === 'queued' ? o.body : null;
            const section = (name: string) => original?.split('**' + name + '**\n\n')[1]?.split('\n\n')[0] ?? '';
            const number = o.number && Number.isSafeInteger(o.number) && o.number > 0 ? o.number : null;
            const citations = d?.evidence ?? Array.from((original ?? '').matchAll(/ \/ ([a-z0-9_-]+) \/ step (\d+)/gi),
                m => ({ visit: m[1], step: Number(m[2]) }));
            return {
                disposition: o.disposition, title: redact(d?.title ?? o.title ?? 'Related observation'),
                observed: redact(d?.observed ?? section('Observed')), impact: redact(d?.impact ?? section('Impact')),
                number, url: number ? repo + '/issues/' + number : null,
                stage: o.stage, received: iso(o.received), placed: iso(o.placed), citations,
            };
        });
        const opened = new Map<string, string>();
        let saved = false;
        const steps = (visit?.evidence ?? []).map((s, i) => {
            if (s.startsWith('Automation stopped')) return redact(s);
            if (i % 2) {
                if (/^(Clicked |Filled |Selected an option in |Repeated action skipped|Deferral reconsidered|Control unavailable|Date unavailable|Entered text in the focused field|Pressed |Waited |Scrolled )/.test(s)) return redact(s);
                return 'Workspace action';
            }
            const title = s.match(/Saved “([^”]+)”/)?.[1];
            if (title) {
                saved = true;
                if (redact(title) !== '[redacted]') titles.set(title, row.id);
            }
            const heading = s.split(' · ')[0];
            const source = titles.get(heading);
            if (source && source !== row.id && s.includes(' · Edit · ')) opened.set(heading, source);
            const summary = [source || /^(Home|Search workspace|Inbox|Databases|Quick capture|Discussion|Discuss|Workspace|New database|New record|Help|Search|Database|read|edit)$/i.test(heading)
                ? redact(heading) : 'Workspace'];
            if (s.includes(' · Draft · ')) summary.push('Draft');
            if (title) summary.push('Saved “' + redact(title) + '”');
            for (const hint of ['No matching results', 'No databases yet', 'No updates yet', 'No comments yet',
                'No results', 'No records', 'No discussions yet', 'Save failed', 'Access denied']) {
                if (s.toLowerCase().includes(hint.toLowerCase())) summary.push(hint);
            }
            return summary.join(' · ');
        });
        const receipt = delivery?.get(row.id);
        const role = row.actor === 'mina' && period?.id !== 3 ? 'workshop operations' : person.job;
        return {
            id: row.id, pilot: period?.id ?? null, actor: row.actor, person: person.name, role, model: person.model,
            ...(work ? { work } : {}),
            ...(objective ? { objective } : {}),
            ...(requestedOutcome ? { requestedOutcome } : {}),
            ...(period?.id === 3 ? { companyLocal: clock(companyTime(period.started, row.started), person.zone) } : {}),
            ...(receipt ? { incoming: receipt.record ? 'Simulated mail delivered' : 'Delivery unconfirmed' } : {}),
            scheduled: row.id.startsWith(row.actor + '-') ? 'Scheduled' : 'Manual follow-up',
            started: iso(row.started)!, finished: iso(row.finished), vienna: clock(row.started, 'Europe/Vienna'),
            local: clock(row.started, person.zone), zone: person.zone, build: visit?.build ?? null,
            goal: redact(visit?.goal ?? row.goal ?? 'Goal unavailable'), state: row.state, outcome: visit?.outcome ?? null,
            note: row.note ? redact(row.note) : null, reviewed: !!row.reviewed, reviewedAt: iso(row.reviewedAt),
            resolution: row.resolved, checked: iso(row.checked), write: writeSummary(work, row.attempted, saved),
            opened: Array.from(opened, ([title, source]) => ({ title: redact(title), source })),
            findings, steps,
        };
    });
    return { periods: periods.map(p => ({ id: p.id, started: iso(p.started)!, ends: iso(p.ends)! })), visits };
}
export type Journal = ReturnType<typeof journalData>;
export type JournalVisit = Journal['visits'][number];
export type JournalFinding = JournalVisit['findings'][number];
