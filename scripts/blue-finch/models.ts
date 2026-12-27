import { z } from 'zod';
import { anthropicWorkspace, apiKey } from './credentials.ts';
import type { budget } from './budget.ts';

const sol = 'gpt-6.2-sol';
const opus = 'claude-opus-5-5';
export const observer = 'gpt-6.3-astra';
export const team = {
    jo:   { name: 'Jo Park',   job: 'participant support',  zone: 'Asia/Tokyo',          model: sol,  reportsTo: 'mina' },
    mina: { name: 'Mina Beck', job: 'operations manager',   zone: 'Europe/Vienna',       model: opus, reportsTo: 'alex' },
    leo:  { name: 'Leo Chen',  job: 'publishing',           zone: 'America/Los_Angeles', model: sol,  reportsTo: 'noor' },
    sam:  { name: 'Sam Ellis', job: 'visiting instructor',  zone: 'Australia/Sydney',    model: opus, reportsTo: 'noor' },
    alex: { name: 'Alex Roy',  job: 'general manager',      zone: 'America/Toronto',     model: sol,  reportsTo: null },
    noor: { name: 'Noor Ali',  job: 'programme manager',    zone: 'Europe/London',       model: opus, reportsTo: 'alex' },
    kai:  { name: 'Kai Lim',   job: 'logistics',            zone: 'Asia/Singapore',      model: opus, reportsTo: 'mina' },
    bea:  { name: 'Bea Reis',  job: 'bookings',             zone: 'America/Sao_Paulo',   model: sol,  reportsTo: 'mina' },
    omar: { name: 'Omar Aziz', job: 'venues',               zone: 'Asia/Dubai',          model: sol,  reportsTo: 'mina' },
    tess: { name: 'Tess Bell', job: 'curriculum',           zone: 'Australia/Melbourne', model: opus, reportsTo: 'noor' },
    inez: { name: 'Inez Vega', job: 'accessibility',        zone: 'America/Mexico_City', model: sol,  reportsTo: 'noor' },
    remy: { name: 'Remy Lang', job: 'handbook editor',      zone: 'Europe/Paris',        model: opus, reportsTo: 'noor' },
} as const;
export type Person = keyof typeof team;
export const people = Object.keys(team) as Person[];
export type Model = typeof sol | typeof opus | typeof observer;
export class OpenAICreditError extends Error {}
export const usesOpenAI = (model: Model) => model !== opus;

function provider(model: Model, getKey: typeof apiKey, getWorkspace: () => string | undefined) {
    const claude = !usesOpenAI(model);
    const key = getKey(claude ? 'anthropic' : 'openai');
    if (!key) throw Error('Missing API key for ' + model);
    const headers: Record<string, string> = claude
        ? { 'x-api-key': key, 'anthropic-version': '2023-06-01' }
        : { authorization: 'Bearer ' + key };
    const workspace = claude ? getWorkspace() : undefined;
    if (workspace) headers['anthropic-workspace-id'] = workspace;
    return {
        claude, headers,
        base: claude ? 'https://api.anthropic.com/v1/' : 'https://api.openai.com/v1/',
    };
}

export async function checkModel(model: Model, getKey = apiKey, getWorkspace = anthropicWorkspace) {
    const { headers, base } = provider(model, getKey, getWorkspace);
    const response = await fetch(base + 'models/' + model, {
        headers, redirect: 'error', signal: AbortSignal.timeout(15000),
    });
    if (!response.ok || (await response.json()).id !== model) throw Error('Cannot access ' + model);
    const actual = response.headers.get('anthropic-workspace-id');
    if (actual && headers['anthropic-workspace-id'] && actual !== headers['anthropic-workspace-id']) {
        throw Error('Anthropic returned a different workspace');
    }
}

export type Request = {
    model: Model;
    instructions: string;
    input: unknown;
    schema: z.ZodType;
    png?: Buffer;
    signal?: AbortSignal;
};

// One action per turn, with the same vocabulary and viewport on both providers.
// No model receives a tool, a browser session, a credential or an alternate model.
export type Ask = (request: Request) => Promise<unknown>;
export function modelClient(ledger: ReturnType<typeof budget>, getKey = apiKey, getWorkspace = anthropicWorkspace): Ask {
    return async ({ model, instructions, input, schema, png, signal }) => {
        signal?.throwIfAborted();
        if (png && (png.length < 24 || png.readUInt32BE(0) !== 0x89504e47 ||
            png.readUInt32BE(16) > 1180 || png.readUInt32BE(20) > 840)) throw Error('Outside the budgeted viewport');
        const { claude, headers, base } = provider(model, getKey, getWorkspace);
        const outputLimit = 4096;
        const { $schema, ...shape } = z.toJSONSchema(schema);
        const text = JSON.stringify(input);
        const data = png?.toString('base64');
        const body = claude ? {
            model, system: instructions, max_tokens: outputLimit,
            messages: [{ role: 'user', content: [
                { type: 'text', text },
                ...(data ? [{ type: 'image', source: { type: 'base64', media_type: 'image/png', data } }] : []),
            ] }],
            output_config: { format: { type: 'json_schema', schema: shape } },
        } : {
            model, instructions, store: false, max_output_tokens: outputLimit,
            reasoning: { effort: model === observer ? 'medium' : 'low' },
            input: [{ role: 'user', content: [
                { type: 'input_text', text },
                ...(data ? [{ type: 'input_image', image_url: 'data:image/png;base64,' + data }] : []),
            ] }],
            text: { format: { type: 'json_schema', name: model === observer ? 'review' : 'action', strict: true, schema: shape } },
        };
        const payload = JSON.stringify(body);
        const textBytes = Buffer.byteLength(payload) - (data?.length ?? 0);
        const settle = ledger.reserve(model, textBytes, !!data, outputLimit);
        const timeout = AbortSignal.timeout(120000);
        const response = await fetch(base + (claude ? 'messages' : 'responses'), {
            method: 'POST', headers: { ...headers, 'content-type': 'application/json' },
            redirect: 'error', body: payload,
            signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
        });
        if (!response.ok) {
            const body = await response.json().catch(() => null);
            if (body?.error && typeof body.error.type === 'string' && !body.usage && !body.error.usage) {
                settle.reject(response.status);
                if (!claude && response.status === 429 &&
                    (body.error.code === 'credit_balance_exhausted' || body.error.type === 'insufficient_quota')) {
                    throw new OpenAICreditError('OpenAI API credits unavailable');
                }
            }
            throw Error(model + ' HTTP ' + response.status);
        }
        const result = await response.json();
        settle(result.usage);
        if (claude ? result.stop_reason !== 'end_turn' : result.status !== 'completed') {
            throw Error('Incomplete response from ' + model);
        }
        const blocks = claude ? result.content : result.output.flatMap((o: { content?: unknown[] }) => o.content ?? []);
        const answer = blocks.find((b: { type: string }) => b.type === (claude ? 'text' : 'output_text'));
        if (!answer?.text) throw Error('No structured response from ' + model);
        return JSON.parse(answer.text);
    };
}
