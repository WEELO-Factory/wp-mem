import type { Page, Request } from 'playwright';
import { setTimeout as delay } from 'node:timers/promises';
import { site, verify, type Account } from './profile.ts';
import { safeText, type Browser } from './visit.ts';
import type { Person } from './models.ts';
import { validLetter, isAddress } from './mail.ts';
import { visibleControls } from './controls.ts';
import { watchWork } from './work-browser.ts';

type Access = 'read' | 'personal' | 'write' | 'block';

export function access(url: URL, method: string, data: unknown, actor: Person, userId?: number, mailbox?: number): Access {
    if (url.origin !== site || url.username || url.password || url.searchParams.has('rest_route') ||
        url.searchParams.has('_method') || url.searchParams.has('_jsonp')) return 'block';
    const route = url.pathname;
    if (method === 'GET') {
        if (/^\/wp-json\/wp-mem\/v1\/[\w/-]+$/.test(route)) return 'read';
        if (/^\/wp-(content|includes)\/[^?]*\.(css|js|mjs|png|woff2?|svg)$/i.test(route)) return 'read';
        return 'block';
    }
    if (!['POST', 'PATCH'].includes(method) || !route.startsWith('/wp-json/wp-mem/v1/') ||
        !data || typeof data !== 'object' || Array.isArray(data)) return 'block';
    if ([...url.searchParams.keys()].some(k => k !== '_locale')) return 'block';
    const path = route.slice('/wp-json/wp-mem/v1'.length);
    const body = data as Record<string, unknown>;
    if (Object.keys(body).some(k => k.startsWith('_'))) return 'block';
    if (/^\/(tree\/(visit|pin|expanded)|inbox\/read)$/.test(path) && method === 'POST') return 'personal';
    if (actor === 'sam') return 'block';
    // Messages are ordinary records. Only the sender can append one. Later
    // corrections belong in a new message, never in the original author's row.
    const records = path.match(/^\/databases\/(\d+)\/records(?:\/\d+)?$/);
    if (mailbox && records && Number(records[1]) === mailbox) {
        if (method !== 'POST' || path !== '/databases/' + mailbox + '/records' ||
            body.visibility !== 'workspace' || typeof body.title !== 'string' || !safeText(body.title) ||
            !validLetter(body.fields, actor)) return 'block';
    } else if (JSON.stringify(body).includes('@')) return 'block';
    if (mailbox && path === '/capture' && Number(body.databaseId) === mailbox) return 'block';
    // The reader announces the current editor on opening a page. Only allow
    // this user's viewing heartbeat and departure, never a sharing grant.
    if (method === 'POST' && /^\/sharing\/pages\/[1-9]\d*\/presence(?:\/leave)?$/.test(path) &&
        userId && typeof body.session_id === 'string' && body.session_id.startsWith('wm_' + userId + '_') &&
        /^wm_\d+_[a-z0-9]+_[a-z0-9]{1,8}$/.test(body.session_id)) {
        const leave = path.endsWith('/leave');
        if (leave && Object.keys(body).length === 1) return 'personal';
        if (!leave && Object.keys(body).length === 5 && body.mode === 'viewing' &&
            body.block_id === '' && body.block_label === '' && body.selection === null) return 'personal';
    }
    // Typing in Quick capture runs this read-only lookup before a task database exists.
    if (path === '/capture/matches' && method === 'POST' &&
        (body.kind === 'task' || body.kind === 'note') && typeof body.title === 'string' && typeof body.text === 'string' &&
        typeof body.databaseId === 'number' && Number.isSafeInteger(body.databaseId) && body.databaseId >= 0 &&
        Object.keys(body).every(k => ['kind', 'title', 'text', 'databaseId'].includes(k))) return 'read';
    if (path === '/capture' && method === 'POST' && ['task', 'note'].includes(String(body.kind)) &&
        Object.keys(body).every(k => ['kind', 'title', 'text', 'databaseId', 'dueDate', 'parentId', 'clientRequestId'].includes(k))) {
        return 'write';
    }
    if (path === '/document' && method === 'POST' &&
        (body.status === undefined || body.status === 'private' || body.status === 'draft') &&
        Object.keys(body).every(k => ['postType', 'title', 'content', 'status', 'parentId'].includes(k))) return 'write';
    // Both visibility choices are internal. Older clients omit the field.
    if (method === 'POST' && typeof body.title === 'string') {
        if ('visibility' in body && body.visibility !== 'private' && body.visibility !== 'workspace') return 'block';
        if (path === '/databases' &&
            Object.keys(body).every(k => ['title', 'description', 'layout', 'visibility'].includes(k))) return 'write';
        const noTemplate = body.templateId == null || body.templateId === '' || body.templateId === '0' || body.templateId === 0;
        if (/^\/databases\/\d+\/records$/.test(path) && noTemplate &&
            Object.keys(body).every(k => ['title', 'fields', 'templateId', 'visibility'].includes(k))) return 'write';
    }
    if (/^\/databases\/\d+\/records\/\d+$/.test(path) && method === 'PATCH' &&
        Object.keys(body).every(k => ['title', 'fields', 'revision'].includes(k))) return 'write';
    return 'block';
}

function policy(request: Request, actor: Person, userId: number, mailbox?: number, work?: ReturnType<typeof watchWork>): Access {
    if (request.isNavigationRequest()) return 'block';
    let method = request.method();
    const override = request.headers()['x-http-method-override'];
    let body: unknown;
    if (method !== 'GET') {
        if (!request.headers()['content-type']?.startsWith('application/json')) return 'block';
        try { body = JSON.parse(request.postData() ?? ''); } catch { return 'block'; }
    }
    if (override !== undefined) {
        if (method !== 'POST' || override !== 'PATCH' || !work?.canUpdate(request,body)) return 'block';
        method = override;
    }
    return access(new URL(request.url()), method, body, actor, userId, mailbox);
}

const sensitive = /@|https?:\/\/|www\.|(?:nonce|token|password|secret|cookie)\s*[:=]|bearer\s|[\w-]{40,}/i;
function clean(value: string) {
    return value.split(/\r?\n/).map(s => s.split('\t').map(cell => {
        const text = cell.trim();
        return isAddress(text) ? text.replace('@', ' at ') : text;
    }).join(' ').replace(/\s+/g, ' ').trim())
        .filter(s => s && safeText(s) && !sensitive.test(s)).join(' · ').slice(0, 770) || 'No readable workspace text';
}

// Install only after the trusted sign-in helper has returned. All inputs are
// browser gestures. Network restrictions remain in force through context.close().
export async function workspace(page: Page, person: Person, expected: Account, beforeWrite: () => void,
    mailbox?: number, members?: Map<number,Person>): Promise<Browser> {
    await verify(page, person, expected);
    const context = page.context();
    const panel = visibleControls(page, text => safeText(text) && !sensitive.test(text));
    let blocked = false;
    context.on('page', popup => { blocked = true; void popup.close().catch(() => {}); });
    page.on('dialog', dialog => { blocked = true; void dialog.dismiss().catch(() => {}); });
    await context.routeWebSocket('**/*', socket => socket.close());
    const work = mailbox && members ? watchWork(page, person, expected.id, members, mailbox) : undefined;
    await context.route('**/*', async route => {
        const request = route.request();
        const decision = policy(request, person, expected.id, mailbox, work);
        if (decision === 'block' || blocked) {
            if (request.isNavigationRequest() || request.method() !== 'GET') blocked = true;
            return route.abort();
        }
        if (decision === 'write') {
            try {
                await verify(page, person, expected);
                beforeWrite();
                work?.attempt(request);
            } catch {
                blocked = true;
                return route.abort();
            }
        }
        return route.continue();
    });
    async function check(actor: Person, signal: AbortSignal) {
        signal.throwIfAborted();
        if (blocked || actor !== person) throw Error('Browser policy stop');
        await verify(page, person, expected);
    }
    return {
        async capture(actor, signal) {
            await check(actor, signal);
            const root = page.locator('#wp-mem-root');
            await root.waitFor({ state: 'visible' });
            const review = await work?.inspect();
            await check(actor, signal);
            const focus = page.locator('[role="dialog"]:visible, [role="alert"]:visible, main:visible').last();
            const observation = clean(await (await focus.count() ? focus : root).innerText());
            const fields = page.locator('input:visible, textarea:visible');
            const hidden = await fields.evaluateAll((elements, pattern) => {
                const match = new RegExp(pattern, 'i');
                return elements.flatMap((e, i) => match.test((e as HTMLInputElement).value) ? [i] : []);
            }, sensitive.source);
            const controls = await panel.capture();
            const png = await page.screenshot({
                scale: 'css', animations: 'disabled', timeout: 10000,
                mask: [page.locator('iframe, video, canvas, img, #wp-mem-switch, input[type=password], input[type=email]'),
                    page.getByText(sensitive), ...hidden.map(i => fields.nth(i))],
            });
            await check(actor, signal);
            const size = page.viewportSize();
            if (!size) throw Error('Unknown viewport');
            return { png, ...size, observation, review, controls, controlAt:panel.at };
        },
        async perform(actor, action, signal) {
            await check(actor, signal);
            if (action.kind === 'assist') {
                if (!work) throw Error('Browser policy stop');
                const assisted = await work.assist();
                if (assisted) await delay(450, undefined, { signal });
                await check(actor, signal);
                return assisted ? 'Discovery missed. Used the internal task shortcut.' : 'Task shortcut unavailable.';
            }
            const { kind, text, x, y } = action;
            let evidence: string;
            switch (kind) {
                case 'activate':
                case 'fill':
                case 'select':
                    evidence = await panel.perform(kind,x,text);
                    break;
                case 'click': {
                    const target = await page.evaluate(([x, y]) => {
                        const el = document.elementFromPoint(x, y)?.closest('button, a, [role="button"], input, textarea, select, label, [role="option"]');
                        if (el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement) {
                            return el.getAttribute('aria-label') || el.labels?.[0]?.innerText || 'form field';
                        }
                        return el?.getAttribute('aria-label') || el?.textContent?.trim() || 'workspace';
                    }, [x, y]);
                    evidence = 'Clicked ' + clean(target).slice(0, 90);
                    await page.mouse.click(x, y);
                    break;
                }
                case 'type':
                    if (!await page.evaluate(() => document.activeElement?.matches(
                        'input[type=text],input[type=search],input:not([type]),textarea,[contenteditable=true]'
                    ))) throw Error('No editable workspace field');
                    await page.keyboard.insertText(text);
                    evidence = 'Entered text in the focused field';
                    break;
                case 'press':
                    await page.keyboard.press(text);
                    evidence = 'Pressed ' + text;
                    break;
                case 'scroll':
                    await panel.scroll(text);
                    evidence = 'Scrolled ' + text;
                    break;
                case 'wait':
                    evidence = 'Waited for the interface';
                    break;
                default: throw Error('Unsupported browser action');
            }
            await delay(kind === 'wait' ? 1400 : 450, undefined, { signal });
            await check(actor, signal);
            return evidence;
        },
    };
}

export async function assetBuild(page: Page) {
    const src = await page.locator('#wp-mem-workspace-js').getAttribute('src');
    const version = src && new URL(src, site).searchParams.get('ver');
    if (!version || !/^[0-9.]{1,24}$/.test(version)) throw Error('Unknown workspace build');
    return 'workspace-' + version;
}
