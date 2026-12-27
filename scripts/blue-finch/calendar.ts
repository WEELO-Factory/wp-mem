import { createHash } from 'node:crypto';
import { team, type Person } from './models.ts';

// The original pilots keep their own roster and real-time calendar.
export const original = ['jo', 'mina', 'leo', 'sam'] as const;
export type PilotPerson = typeof original[number];
const clocks = new Map(original.map(person => [person, new Intl.DateTimeFormat('sv-SE', {
    timeZone: team[person].zone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
})]));

const weekdays = { jo: [9, 11, 14, 17], mina: [9, 11, 14, 17], leo: [8, 11, 14, 17], sam: [10] };
const weekends = { jo: [10, 16], mina: [11, 16], leo: [9, 16], sam: [9, 14] };
const stories = [
    'A participant registered last month. Their confirmation promises seven days of replay access. A colleague heard fourteen. They will be away for ten days. Find an answer or get it resolved.',
    'A venue delivery moved from Friday to Monday. Only the workshop chairs are affected. Check the right booking and coordinate the change.',
    'A participant using a screen reader needs the slides before the workshop. Check our preparation process and make sure someone owns the request.',
    'Two people at the same organization want to swap a booking. Find our transfer policy and follow up on anything missing.',
    'A participant in New Zealand saw two different starting times. Check what is actually promised and follow up on discrepancies.',
    'An instructor needs captions for a recording before the next workshop. Confirm what is available and arrange any missing work.',
    'A returning customer has an old handbook with a different cancellation notice period. Check whether our current guidance settles the question.',
];
const routine = {
    jo: ['Check for replies and overdue promises to participants. Follow up on anything unresolved.',
        'Prepare answers for participants from the latest handbook. Check any conflicts against earlier commitments.',
        'Close the support shift. Leave a useful handoff for anything someone else needs to own.'],
    mina: ['Plan the upcoming workshops. Check your commitments and current team work. Resolve or delegate the most important gap.',
        'Review recent work for a decision that belongs in the internal handbook. Update the right entry if needed.',
        'Check what is still waiting on others. Make responsibilities and due dates clear for the coming sessions.',
        'Leave an internal decision or handoff where colleagues can find it tomorrow if one is needed.'],
    leo: ['Check what needs a participant-facing explanation. Review the underlying decision before drafting anything.',
        'Compare an older participant guide with current team decisions and prepare corrections as a private draft.',
        'Review outstanding guide work and prepare the next review copy, keeping internal procedures private.',
        'Check whether operations and support can find the latest copy. Leave any necessary handoff in the workspace.'],
    sam: ['Prepare to teach your next session using only material shared with you. Note what you still need.',
        'Return to your previous instructor brief. Check whether it still answers questions about your next workshop.'],
};

export const openingQuestion = stories[0];

// Give the team shared responsibilities, without telling them what the other
// people did. They need to find actual work in the workspace to learn that.
export function weeklyGoal(person: PilotPerson, goal: string, elapsed: number) {
    const phase = elapsed < 2 * 86400000 ? 0 : elapsed < 5 * 86400000 ? 1 : 2;
    const work = {
        leo: [
            'Make one reusable workshop knowledge base for the team if none exists. Put the instructor brief where Sam can find it. Include only instructor-safe information in shared records.',
            'Check the instructor brief against team decisions. Maintain a single current version and route any unresolved question to operations.',
            'Review the participant guide against the latest decisions. Keep the final copy internal and make clear what still needs sign-off.',
        ],
        mina: [
            'Review the team knowledge base and workshop preparation tasks. Set an owner and due date for a real gap. Keep participant details out of shared records.',
            'Resolve an open workshop decision, record it in the team knowledge base, and check who needs it next.',
            'Check readiness for the next workshop. Reconcile conflicting guidance and identify any work without an owner.',
        ],
        jo: [
            'Find the current team knowledge base. Check it before making promises and leave any gaps for the right colleague.',
            'Use previous commitments as well as the team handbook. Follow up on requests that still have no answer.',
            'Check which participant questions can now be closed and leave a concise handoff for anything still open.',
        ],
        sam: [
            'Look for the teaching brief in shared materials and note what is missing for the first session.',
            'Check the teaching brief again for practical arrangements and any changes since your last visit.',
            'Rehearse the upcoming session from the shared brief. Identify anything that would still prevent teaching.',
        ],
    };
    return 'For the upcoming workshop, ' + work[person][phase].replace(/^./, c => c.toLowerCase()) +
        ' ' + goal + ' Prioritize one useful outcome. Reuse existing work and avoid duplicate notes.';
}

export type Slot = { id: string; actor: Person; goal: string; local: string };
export function calendar(person: PilotPerson, time: number) {
    const [date, clock] = clocks.get(person)!.format(time).split(' ');
    const [h, min] = clock.split(':').map(Number);
    const midnight = new Date(date + 'T00:00:00Z');
    const weekend = [0, 6].includes(midnight.getUTCDay());
    const hours = (weekend ? weekends : weekdays)[person];
    const day = Math.floor(midnight.getTime() / 86400000);
    const next = new Date(Date.UTC(midnight.getUTCFullYear(), midnight.getUTCMonth() + 1, 8));
    const event = next.toISOString().slice(0, 10);
    const slots: (Slot & { minute: number })[] = [];
    // Sam visits near workshops, including weekends. Editors cover the weekday shifts.
    if (person !== 'sam' || weekend || [2, 4].includes(midnight.getUTCDay())) {
        hours.forEach((hour, i) => {
            const id = [person, date, i].join('-');
            const minute = 5 + createHash('sha256').update(id).digest()[0] % 41;
            const local = date + ' ' + String(hour).padStart(2, '0') + ':' + String(minute).padStart(2, '0');
            const goal = person === 'jo' && i === 0
                ? 'For the ' + event + ' workshop. ' + stories[day % stories.length]
                : routine[person][person === 'jo' ? i - 1 : i];
            slots.push({ id, actor: person, goal, local, minute: hour * 60 + minute });
        });
    }
    const now = h * 60 + min;
    const latest = slots.filter(s => s.minute <= now).at(-1);
    // Missed shifts yield at most one recent visit per person. Never replay a night of work.
    const due = latest && now - latest.minute < 60 && h < 18 ? latest : undefined;
    return { date, clock, due, slots };
}
