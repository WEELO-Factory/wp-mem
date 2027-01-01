import type { Page, Request, Response } from 'playwright';
import { z } from 'zod';
import type { Person } from './models.ts';
import { site } from './profile.ts';
import { validLetter } from './mail.ts';
import { pendingThreads, priorities, rowSchema, workReview, type Row, type WorkFrame } from './work.ts';

const id = z.int().positive();
const table = z.object({
    id, title:z.string(), postStatus:z.literal('publish'),
    fields:z.array(z.object({ id:z.string(), type:z.string() })),
});
const batch = z.object({
    database: table, records:z.array(rowSchema),
    pagination:z.object({ page:id, total:z.int().nonnegative(), hasMore:z.boolean() }),
});
const receipt = z.object({ ok:z.literal(true), record:rowSchema });
const update = z.object({ revision:id, title:z.string().optional(), fields:z.record(z.string(),z.unknown()).optional() });

async function read(page: Page, path: string) {
    return page.evaluate(async path => {
        const { wp } = window as Window & { wp?: { apiFetch(opts: object): Promise<unknown> } };
        return wp!.apiFetch({ path:'/wp-mem/v1/databases' + path, method:'GET' });
    }, path);
}

async function inventory(page: Page, db: number, title: string) {
    const rows = new Map<number,Row>();
    const sort = encodeURIComponent(JSON.stringify([{field:'id', direction:'asc'}]));
    for (let n = 1; n <= 10; n++) {
        const part = batch.parse(await read(page, '/' + db + '?layout=table&replaceFilters=1&perPage=100&sort=' + sort + '&page=' + n));
        if (part.database.id !== db || part.database.title !== title || part.pagination.page !== n) break;
        for (const row of part.records) {
            if (row.dbId !== db || rows.has(row.id)) throw Error('Inconsistent inventory');
            rows.set(row.id, row);
        }
        if (!part.pagination.hasMore && part.pagination.total === rows.size) return [...rows.values()];
    }
    throw Error('Incomplete inventory');
}

async function sharedWork(page: Page, mailbox: number) {
    const list = z.object({databases:z.array(z.object({ title:z.string() }).passthrough())}).parse(await read(page, ''));
    const matches = list.databases.filter(d => d.title.trim().toLowerCase() === 'tasks');
    const tasks = table.parse(matches[0]);
    const schema = { owner:'person', status:'status', due_date:'date', outcome:'text', evidence:'text' };
    if (matches.length !== 1 || tasks.id === mailbox ||
        !Object.entries(schema).every(([key,type]) => tasks.fields.some(f => f.id === key && f.type === type))) {
        throw Error('Unexpected Tasks database');
    }
    const [rows, mail] = await Promise.all([inventory(page, tasks.id, tasks.title), inventory(page, mailbox, 'Email')]);
    return { db:tasks.id, rows, mail };
}

export async function readPriorities(page: Page, members: Map<number,Person>, mailbox: number) {
    const { rows, mail } = await sharedWork(page,mailbox);
    return priorities(members,rows,mail);
}

async function screen(page: Page) {
    return page.evaluate(() => {
        const main = document.querySelector('#wp-mem-root main, main#wp-mem-root');
        const visible = (el: Element | null | undefined) => {
            if (!el?.checkVisibility({ visibilityProperty:true, opacityProperty:true })) return false;
            const r = el.getBoundingClientRect();
            return r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < innerHeight && r.right > 0 && r.left < innerWidth;
        };
        const modal = Array.from(document.querySelectorAll('[role=dialog],.components-popover')).some(visible);
        const heading = main?.querySelector('h1');
        const properties = main?.querySelector('article .wm-record-properties button');
        const route = location.hash;
        const open = visible(heading) && !modal;
        return {
            heading: heading?.textContent ?? '',
            record: open && visible(properties) && properties?.textContent?.trim().toLowerCase() === 'tasks' ?
                Number(/^#\/read\/(\d+)$/.exec(route)?.[1] ?? 0) : 0,
            table: open && visible(main?.querySelector('table')) ? Number(/^#\/database\/(\d+)(?:\/|$)/.exec(route)?.[1] ?? 0) : 0,
            safe: !!main && !modal && !document.activeElement?.matches('input,textarea,select,[contenteditable=true]') &&
                !/^#\/(edit|new)/.test(route),
        };
    });
}

export function watchWork(page: Page, actor: Person, user: number, members: Map<number,Person>, mailbox: number) {
    let db: number;
    let review: ReturnType<typeof workReview> | undefined;
    const writes: Response[] = [];
    const mailPath = '/wp-json/wp-mem/v1/databases/'+mailbox+'/records';
    let pending = new Set<string>();
    let replies = 0;
    const attempts = new Map<Request,'task'|'other'>();
    // Keep outstanding network requests separate from cumulative receipt gaps.
    // A response arriving during inspection still needs its own readback.
    const saving = () => attempts.size > 0 || writes.length > 0;
    page.on('requestfinished', request => attempts.delete(request));
    page.on('requestfailed', request => attempts.delete(request));
    const writeChecks = { attempted:0, readBack:0 };
    const otherWrites = { attempted:0, httpOk:0 };
    let failed = false;
    let evidence: WorkFrame['evidence'] = {
        available:false, waiting:0, mailChecked:false, tasks:[], delegated:[], writeChecks, otherWrites,
    };

    function taskRoute(request: Request) {
        if (!review || failed) return;
        const url = new URL(request.url());
        const match = /^\/wp-json\/wp-mem\/v1\/databases\/([1-9]\d*)\/records(?:\/([1-9]\d*))?$/.exec(url.pathname);
        if (url.origin === site && match && Number(match[1]) === db) return match[2] ? 'update' : 'create';
    }

    function canUpdate(request: Request, body: unknown) {
        return taskRoute(request) === 'update' && update.safeParse(body).success;
    }

    function attempt(request: Request) {
        const task = !!taskRoute(request);
        attempts.set(request, task ? 'task' : 'other');
        if (task) writeChecks.attempted++;
        else otherWrites.attempted++;
    }

    async function start() {
        if (members.get(user) !== actor) throw Error('Unexpected task owner');
        const { db:tasks, rows, mail } = await sharedWork(page,mailbox);
        db = tasks;
        pending = pendingThreads(actor,mail);
        return workReview(user, members, rows, pending.size);
    }

    page.on('response', response => {
        const request = response.request();
        const kind = attempts.get(request);
        if (!kind || !response.ok()) return;
        if (kind === 'task') writes.push(response);
        else {
            otherWrites.httpOk++;
            if (pending.size && new URL(request.url()).pathname === mailPath) {
                writes.push(response);
            }
        }
    });

    async function reload(key: number, table = db) {
        const { record } = z.object({record:rowSchema}).parse(await read(page, '/' + table + '/records/' + key));
        if (record.dbId !== table || record.id !== key) throw Error('Unexpected record');
        return record;
    }

    async function inspect(): Promise<WorkFrame> {
        if (failed) return { assist:false, evidence:{ ...evidence, available:false } };
        try {
            review ??= await start();
            for (const response of writes.splice(0)) {
                const { record } = receipt.parse(await response.json());
                if (new URL(response.url()).pathname === mailPath) {
                    if (record.dbId !== mailbox) throw Error('Unexpected mail receipt');
                    const stored = await reload(record.id,mailbox);
                    const submitted = response.request().postDataJSON();
                    const matches = stored.title === submitted.title && validLetter(stored.fields,actor) &&
                        Object.entries(stored.fields).every(([key,value]) => submitted.fields[key] === value);
                    if (matches && stored.revision === record.revision && stored.postStatus === 'publish' &&
                        stored.creator.id === user && stored.lastEditor.id === user &&
                        pending.delete(JSON.stringify([stored.title,stored.fields.to]))) replies++;
                    continue;
                }
                if (record.dbId !== db) throw Error('Unexpected receipt');
                const stored = await reload(record.id);
                if (stored.lastEditor.id !== user) {
                    review.changed(stored);
                    continue;
                }
                if (stored.revision !== record.revision || record.lastEditor.id !== user) continue;
                review.saved(stored, response.request().postDataJSON());
                writeChecks.readBack++;
            }
            const view = await screen(page);
            const opening = review.pending(view.record);
            if (opening) review.validate(opening, await reload(opening.id));
            const frame = review.frame(view, mailbox);
            frame.saving = saving();
            frame.evidence.replies = replies;
            frame.evidence.writeChecks = writeChecks;
            frame.evidence.otherWrites = otherWrites;
            evidence = frame.evidence;
            return frame;
        } catch {
            failed = true;
            return { assist:false, evidence:{ ...evidence, available:false } };
        }
    }

    async function assist() {
        const row = review?.missing();
        if (failed || !row || !review || saving()) return false;
        try {
            const fresh = await reload(row.id);
            if (!(await screen(page)).safe || saving() || !review.missed(row, fresh)) return false;
            return await page.evaluate(({ id, user, site }) => {
                const config = (window as Window & { wpMemConfig?: { userId:number } }).wpMemConfig;
                if (location.origin !== site || config?.userId !== user || !document.querySelector('#wp-mem-root')) return false;
                location.hash = '/read/' + id;
                return true;
            }, { id:row.id, user, site });
        } catch {
            failed = true;
            return false;
        }
    }
    return { attempt, canUpdate, inspect, assist };
}
