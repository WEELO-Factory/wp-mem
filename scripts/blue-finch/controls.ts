import type { Page } from 'playwright';

export type Control = {
    id: number;
    kind: 'activate' | 'fill' | 'select';
    label: string;
    date?: boolean;
    options?: string[];
};

function scan() {
    const visible = (el: Element) => el.checkVisibility({visibilityProperty:true,opacityProperty:true}) &&
        !el.closest('[inert],[hidden],[aria-hidden=true],#wp-mem-switch,#wp-mem-account-control');
    const overlays = [...document.querySelectorAll('.components-modal__frame,.components-popover,#wp-mem-root [role=dialog]')];
    const root = overlays.filter(visible).at(-1) ?? document.querySelector('#wp-mem-root');
    const controls = [];
    const normal = (s?:string|null) => s?.replace(/\s+/g,' ').trim() || '';
    const elements = root?.querySelectorAll<HTMLElement>('button,[role=button],a[href^="#/"],input,textarea,select') ?? [];
    for (const el of elements) {
        if (!visible(el) || el.matches(':disabled,[readonly],[aria-disabled=true],[autocomplete=username],[autocomplete*=password]')) continue;
        const field = el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement;
        if (el instanceof HTMLInputElement && !['text','search','date'].includes(el.type)) continue;
        if (el instanceof HTMLSelectElement && el.multiple) continue;
        const box = el.getBoundingClientRect();
        const left = Math.max(0,box.left), right = Math.min(innerWidth,box.right);
        const top = Math.max(0,box.top), bottom = Math.min(innerHeight,box.bottom);
        if (right <= left || bottom <= top) continue;
        const x = (left+right)/2;
        if (![0.5,0.12,0.88].some(k => el.contains(document.elementFromPoint(x,top+(bottom-top)*k)))) continue;
        const by = el.getAttribute('aria-labelledby')?.split(/\s+/).map(id => document.getElementById(id)?.innerText).join(' ');
        const label = normal(el.getAttribute('aria-label')) || normal(by) ||
            (field ? normal(el.labels?.[0]?.innerText.split('\n')[0]) || normal(el.getAttribute('placeholder')) : normal(el.innerText));
        if (!label || label.length > 120) continue;
        const choices = el instanceof HTMLSelectElement ? [...el.options] : undefined;
        const labels = new Map<string,number>();
        for (const o of choices ?? []) labels.set(o.label,(labels.get(o.label) ?? 0)+1);
        const options = choices?.filter(o => labels.get(o.label) === 1 && !o.matches(':disabled') &&
            !o.closest('[hidden]') && getComputedStyle(o).display !== 'none').map(o => o.label);
        const kind = options ? 'select' : field ? 'fill' : 'activate';
        const date = el instanceof HTMLInputElement && el.type === 'date';
        const control: Omit<Control,'id'> = { kind, label, ...(date ? {date} : {}), ...(options ? {options} : {}) };
        controls.push({ el, control, values:choices?.map(o => o.value), box:[left,top,right,bottom] });
    }
    return { route:location.href, controls };
}

export function visibleControls(page: Page, safe: (text:string) => boolean) {
    const snapshot = () => page.evaluateHandle(scan);
    let frame: Awaited<ReturnType<typeof snapshot>> | undefined;
    let serial = 0;
    let entries: { control: Control; index:number; box:number[] }[] = [];

    async function capture() {
        await frame?.dispose();
        frame = await snapshot();
        const items = await frame.evaluate(s => s.controls.map(({control,box}) => ({control,box})));
        entries = [];
        let remaining = 5200;
        for (const [index,{control,box}] of items.entries()) {
            if (!safe(control.label)) continue;
            if (control.options) {
                control.options = control.options.filter(v => v && v.length <= 80 && safe(v)).slice(0,30);
                if (!control.options.length) continue;
            }
            const size = Buffer.byteLength(JSON.stringify(control))+15;
            if (size > remaining) continue;
            remaining -= size;
            entries.push({control:{id:++serial,...control},index,box});
            if (entries.length >= 60) break;
        }
        return entries.map(e => e.control);
    }

    async function perform(kind:Control['kind'], id:number, text:string) {
        const entry = entries.find(e => e.control.id === id && e.control.kind === kind);
        const unavailable = 'Control unavailable. Choose a visible control from the new screen.';
        if (!frame || !entry) return unavailable;
        const {control,index} = entry;
        entries = [];
        if (kind === 'select' && !control.options?.includes(text)) return unavailable;
        if (control.date && (!/^\d{4}-\d{2}-\d{2}$/.test(text) || !Number.isFinite(Date.parse(text)) ||
            new Date(text).toISOString().slice(0,10) !== text)) return 'Date unavailable. Use YYYY-MM-DD.';
        const fresh = await snapshot();
        const handle = await frame.evaluateHandle((old,{fresh,index}) => {
            const previous = old.controls[index];
            if (old.route !== fresh.route || !fresh.controls.some(item => item.el === previous.el &&
                JSON.stringify(item.control) === JSON.stringify(previous.control) &&
                JSON.stringify(item.values) === JSON.stringify(previous.values))) return null;
            return previous.el;
        }, {fresh,index});
        try {
            const target = handle.asElement();
            if (!target) return unavailable;
            const options = { timeout:2000 };
            if (kind === 'activate') {
                await target.click(options);
                return 'Clicked ' + control.label.slice(0,90);
            }
            if (kind === 'select') await target.selectOption({label:text},options);
            else await target.fill(text,options);
            return (kind === 'select' ? 'Selected an option in ' : 'Filled ') + control.label.slice(0,90);
        } catch {
            if (page.isClosed()) throw Error('Browser policy stop');
            return 'Control unavailable. Check the current screen before continuing. Never repeat a save.';
        } finally {
            await handle.dispose();
            await fresh.dispose();
        }
    }
    async function scroll(direction: string) {
        const dialog = page.locator('.components-modal__frame:visible,#wp-mem-root [role=dialog]:visible').last();
        const box = await dialog.count() && await dialog.boundingBox();
        if (box) await page.mouse.move(box.x+box.width/2,box.y+box.height/2);
        await page.mouse.wheel(0,direction === 'up' ? -540 : 540);
    }
    function at(x:number,y:number) {
        return entries.find(({box:[l,t,r,b]}) => x >= l && x < r && y >= t && y < b)?.control.id;
    }
    return { capture, perform, scroll, at };
}
