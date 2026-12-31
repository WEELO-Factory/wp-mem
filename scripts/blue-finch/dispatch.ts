import type { Slot } from './calendar.ts';
import { companyTime, localTime, returnVisit, type Shift } from './company.ts';
import { people, type Person } from './models.ts';
import { urgency, type Priorities } from './work.ts';

const hour = 3600000;
const day = 24 * hour;
export type History = { actor: Person; started: number; state: string };

export function opportunities(start: number, time: number, slots: Shift[], history: History[], available: (p: Person) => boolean) {
    const current = companyTime(start,time);
    const latest = new Map<Person,number>();
    for (const row of history) {
        const at = companyTime(start,row.started);
        if (row.state === 'active' || current - at < hour) return [];
        latest.set(row.actor, Math.max(at,latest.get(row.actor) ?? start));
    }
    const due = slots.filter(s => s.at <= current && current - s.at < hour);
    return people.flatMap(actor => {
        if (!available(actor)) return [];
        const local = localTime(actor,current);
        const date = local.slice(0,10);
        const last = latest.get(actor);
        if (last !== undefined && localTime(actor,last).startsWith(date)) return [];
        const routine = due.find(s => s.actor === actor);
        const weekday = new Date(date + 'T12:00Z').getUTCDay();
        const h = Number(local.slice(11,13));
        if (!routine && (weekday === 0 || weekday === 6 || h < 9 || h >= 17)) return [];
        return [{ actor, routine, slot:routine ?? returnVisit(actor,start,current),
            waited: last === undefined ? current - start + day : current - last }];
    }).sort((a,b) => b.waited - a.waited);
}

export function choose(candidates: ReturnType<typeof opportunities>, work: Priorities | undefined,
    count: number): Slot | Shift | undefined {
    if (!work) return candidates.find(c => c.routine)?.routine;
    const exploration = count % 4 === 3 && candidates[0]?.waited >= 6 * day;
    const rank = (c: typeof candidates[number]) => {
        const reason = work.get(c.actor);
        const delay = Math.min(5,Math.floor(c.waited / (2 * day)));
        return (reason ? urgency[reason] : 0) + delay + (c.routine ? 1 : 0);
    };
    const next = exploration ? candidates[0] : candidates.toSorted((a,b) => rank(b) - rank(a))[0];
    return next?.slot;
}
