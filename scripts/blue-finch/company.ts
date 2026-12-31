import type { Slot } from './calendar.ts';
import { type Person, team, people } from './models.ts';
import { address, type Letter } from './mail.ts';

const hour = 3600000;
const day = 24 * hour;
export const companyDays = 9;
export const speed = 10;

// Translate from a persisted epoch, never from a previous tick. Pause, sleep and
// restarts do not create time, replay old shifts or extend the spending window.
export function companyTime(start: number, real: number) {
    return start + (real - start) * speed;
}

const work: Record<Person, string> = {
    alex: 'Pick a trade-off between revenue, accessibility and instructor workload. Ask a manager for evidence and leave a decision someone can act on.',
    mina: 'Reconcile delivery and booking commitments. Delegate a concrete problem with an owner and deadline, or follow up on a missed one.',
    noor: 'Review the next two programmes. Negotiate scope with operations and hand off any corrections to the teaching team.',
    jo: 'Resolve a participant question. Work around missing guidance, chase a decision or leave the best supported reply you can.',
    bea: 'Reconcile bookings, waitlists and refund promises. Keep a usable record when a booking moves between workshops.',
    kai: 'Work from the venue plan and the latest headcount. Arrange materials or challenge a delivery that cannot work.',
    omar: 'Check the room, capacity and dates with the venue. Protect the other workshop when a supplier changes the plan.',
    leo: 'Turn decisions into participant guidance. Reuse an existing draft when practical and keep all copies internal.',
    remy: 'Maintain the handbook. Compare old and current advice, keep a reason for changes and make the right answer findable.',
    inez: 'Inspect the latest teaching and travel arrangements for access barriers. Get one concrete improvement into the plan.',
    tess: 'Revise the teaching plan or briefing materials for the next instructor. Reuse past work but question old instructions.',
    sam: 'Prepare to teach from accessible material. Follow an old lead, check what changed and remember any missing detail. You have read-only access.',
};

export const directory = people.map(id => {
    const p = team[id];
    return { name: p.name, job: p.job, manager: p.reportsTo && team[p.reportsTo].name, address: address(id) };
});
const local = new Map(people.map(id => [id, new Intl.DateTimeFormat('sv-SE', {
    timeZone: team[id].zone, dateStyle: 'short', timeStyle: 'short',
})]));
export function localTime(person: Person, time: number) {
    return local.get(person)!.format(time);
}
export type Shift = Slot & { at: number; cycle: number; workshop: string };
const series = ['Lantern', 'Tidepool', 'Ridgeline'];

function workshopFor(start: number, cycle: number) {
    const date = new Date(start + (cycle * 6 + 12) * day).toISOString().slice(0,10);
    return series[cycle % series.length] + ' on ' + date;
}

export function returnVisit(actor: Person, start: number, current: number): Slot {
    const local = localTime(actor,current);
    const workshop = workshopFor(start,Math.floor((current - start) / (6 * day)));
    return { actor, local, id: actor + '-work-' + local.slice(0,10),
        goal: 'Check team blockers while preparing ' + workshop + '. ' + work[actor] };
}

// A 24-hour block can omit a local hour at a clock change. Use the closest
// working hour in that block, preserving a full hour for the last shift too.
function dutyStart(actor: Person, base: number, target: number) {
    let best = base;
    let distance = Infinity;
    for (let at = base; at < base + day; at += hour) {
        const diff = Math.abs(+localTime(actor, at).slice(11, 13) - target);
        if (diff < distance) {
            distance = diff;
            best = at;
        }
        if (!diff) break;
    }
    return best;
}

// Two duty shifts per company day. Rotate colleagues and order in each six-day
// block so that a late decision sometimes has to wait for the next shift.
export function schedule(start: number): Shift[] {
    const slots: Shift[] = [];
    for (let cycle = 0; cycle < companyDays * speed / 6; cycle++) {
        const first = start + cycle * 6 * day;
        const workshop = workshopFor(start,cycle);
        for (const [i, actor] of people.entries()) {
            const index = (i < 6 ? i + cycle : 11 - i + 2 * cycle) % 6;
            const base = first + index * day;
            // Seek the duty hour in the person's own IANA zone, including DST.
            const target = 9 + (i * 3 + cycle * 5) % 7;
            const at = dutyStart(actor, base, target);
            const localStamp = localTime(actor, at);
            const goal = 'Prepare ' + workshop + ' while previous workshops are still running. ' + work[actor];
            slots.push({ id: actor + '-company-' + (cycle + 1), actor, local: localStamp, goal, at, cycle, workshop });
        }
    }
    return slots.sort((a,b) => a.at - b.at);
}

// Only the mailbox receives the facts. The employee starts with their normal
// responsibilities and has to discover changes, conflicting dates and replies.
const surprises = [
    ['participant', 'Replay access', 'I booked under last month’s terms. Can I watch ten days after the session? The guide says seven days.'],
    ['venue', 'Room change', 'We moved the practical class upstairs. The lift will be out of service. Can we move the start instead?'],
    ['supplier', 'Short delivery', 'We can supply only half the chairs. Can we use the ones held for the other workshop?'],
    ['participant', 'Two confirmations', 'I moved my seat to another date and now have two confirmations. Which should I keep?'],
    ['venue', 'Capacity correction', 'The room fits 18 with worktables, not 30. Please confirm the final numbers by Friday.'],
    ['supplier', 'Late captions', 'The captions will arrive a day after the workshop. Can we deliver a transcript today instead?'],
    ['participant', 'Conflicting times', 'The old guide and my confirmation differ by an hour. Which time applies in Sydney?'],
    ['venue', 'Cancellation', 'Our booking clerk cancelled the wrong room. Please send the agreed seating layout again.'],
    ['supplier', 'Invoice dispute', 'The two workshops have almost identical names on the order. Have we billed you twice?'],
] as const;

export function deliveryFor(slot: Shift): Letter | undefined {
    const group = ['jo','omar','mina'].indexOf(slot.actor);
    if (group === -1) return;
    // Vary the surprise independently of the workshop name when it recurs.
    const variant = (slot.cycle + Math.floor(slot.cycle / series.length) + group) % 3;
    const [guest, subject, body] = surprises[group + 3 * variant];
    const { workshop } = slot;
    return {
        title: workshop + ' · ' + subject,
        fields: { subject, from: guest + '@guest.invalid', to: address(slot.actor),
            body: slot.local.slice(0, 10) + ' — ' + workshop + '. ' + body },
    };
}
