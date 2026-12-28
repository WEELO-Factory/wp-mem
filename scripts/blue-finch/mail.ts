import type { Page } from 'playwright';
import { z } from 'zod';
import { people, type Person } from './models.ts';
import { safeText } from './privacy.ts';
import { verify, type Account } from './profile.ts';

export const address = (person: Person) => person + '@bfw.invalid';
const senders = new Set(['participant@guest.invalid', 'venue@guest.invalid', 'supplier@guest.invalid']);
const addresses = new Set([...people.map(address), ...senders]);
export const isAddress = (text: string) => addresses.has(text);

const text = z.string().trim().min(1).max(900).refine(safeText);
const fields = z.strictObject({
    subject: text, from: z.string().refine(isAddress), to: z.string().refine(isAddress), body: text,
});
export type Letter = { title: string; fields: z.infer<typeof fields> };
export function validLetter(data: unknown, author: Person) {
    const parsed = fields.safeParse(data);
    return parsed.success && parsed.data.from === address(author);
}

// Only the setup code uses wp-mem directly. Employees must discover the
// messages in the UI and compose their own replies there.
const table = z.object({
    id: z.number().int().positive(), title: z.literal('Email'), postStatus: z.literal('publish'),
    canCreateRecord: z.boolean(),
    fields: z.array(z.object({ id: z.string(), name: z.string(), type: z.literal('text') })),
});
const columns = { subject: 'Subject', from: 'From address', to: 'To address', body: 'Body' };

export function mailboxId(list: unknown, actor: Person) {
    const matches = z.array(z.looseObject({ title: z.string() })).parse(list)
        .filter(d => d.title.trim().toLowerCase() === 'email');
    if (matches.length !== 1) throw Error('Expected one Email database');
    const db = table.parse(matches[0]);
    if (db.canCreateRecord !== (actor !== 'sam') || db.fields.length !== 4 ||
        Object.entries(columns).some(([id, name]) => !db.fields.some(f => f.id === id && f.name === name))) {
        throw Error('Email database mismatch');
    }
    return db.id;
}

export type Delivery = { letter: Letter; begin(): void; saved(id: number): void };
type Workspace = Window & { wp?: { apiFetch(opts: object): Promise<{ databases?: unknown; record?: unknown }> } };

export async function prepareMail(page: Page, actor: Person, expected: Account, delivery?: Delivery) {
    await verify(page, actor, expected);
    const list = await page.evaluate(async () => {
        const { wp } = window as Workspace;
        return (await wp!.apiFetch({ path: '/wp-mem/v1/databases' })).databases;
    });
    const id = mailboxId(list, actor);
    if (delivery) {
        const { letter } = delivery;
        const data = fields.parse(letter.fields);
        if (actor === 'sam' || data.to !== address(actor) || !senders.has(data.from)) throw Error('Invalid delivery');
        const title = text.parse(letter.title);
        await verify(page, actor, expected);
        delivery.begin();
        const receipt = await page.evaluate(async ({ id, title, data }) => {
            const { wp } = window as Workspace;
            return (await wp!.apiFetch({ path: '/wp-mem/v1/databases/' + id + '/records',
                method: 'POST', data: { title, fields: data, visibility: 'workspace' } })).record;
        }, { id, title, data });
        const saved = z.object({ id: z.number().int().positive(), title: z.literal(title), fields }).parse(receipt);
        if (JSON.stringify(data) !== JSON.stringify(saved.fields)) throw Error('Unexpected delivery receipt');
        delivery.saved(saved.id);
    }
    return id;
}
