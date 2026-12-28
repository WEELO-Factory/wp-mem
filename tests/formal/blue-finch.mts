// Formal state-machine model and exhaustive BFS model checker for Blue Finch
// (`scripts/blue-finch/{budget,scheduler,runtime}.ts`).
//
// Zero external dependencies; runnable directly with Node >= 22.18 / 24:
//   node tests/formal/blue-finch.mts

import { fileURLToPath } from 'node:url';

export type Step<S> = {
    action: string;
    next: S;
};

export type Invariant<S> = {
    name: string;
    check: (state: S) => string | null;
};

export type Witness<S> = {
    name: string;
    predicate: (state: S) => boolean;
};

export type TraceStep = {
    action: string;
    stateKey: string;
};

export type Counterexample<S> = {
    invariant: string;
    reason: string;
    trace: TraceStep[];
    violatingState: S;
};

export type CheckResult<S> = {
    model: string;
    ok: boolean;
    statesExplored: number;
    transitionsEvaluated: number;
    maxDepth: number;
    invariantsChecked: string[];
    witnessesReached: Record<string, boolean>;
    counterexample: Counterexample<S> | null;
};

type QueueNode<S> = {
    state: S;
    key: string;
    depth: number;
    parent: number;
    action: string;
};

export function exploreBFS<S>(config: {
    model: string;
    initialStates: S[];
    encode: (state: S) => string;
    transitions: (state: S) => Step<S>[];
    invariants: Invariant<S>[];
    witnesses?: Witness<S>[];
    maxStates?: number;
}): CheckResult<S> {
    const maxStates = config.maxStates ?? 250_000;
    const visited = new Set<string>();
    const nodes: QueueNode<S>[] = [];
    const witnesses = config.witnesses ?? [];
    const witnessesReached: Record<string, boolean> = Object.fromEntries(
        witnesses.map(w => [w.name, false]),
    );
    let transitionsEvaluated = 0;
    let maxDepth = 0;

    function buildTrace(index: number): TraceStep[] {
        const trace: TraceStep[] = [];
        let cursor = index;
        while (cursor >= 0) {
            const node = nodes[cursor];
            trace.push({ action: node.action, stateKey: node.key });
            cursor = node.parent;
        }
        return trace.reverse();
    }

    function checkState(nodeIndex: number): Counterexample<S> | null {
        const { state } = nodes[nodeIndex];
        for (const witness of witnesses) {
            if (!witnessesReached[witness.name] && witness.predicate(state)) {
                witnessesReached[witness.name] = true;
            }
        }
        for (const inv of config.invariants) {
            const reason = inv.check(state);
            if (reason !== null) {
                return {
                    invariant: inv.name,
                    reason,
                    trace: buildTrace(nodeIndex),
                    violatingState: state,
                };
            }
        }
        return null;
    }

    for (const initial of config.initialStates) {
        const key = config.encode(initial);
        if (visited.has(key)) continue;
        visited.add(key);
        nodes.push({ state: initial, key, depth: 0, parent: -1, action: 'INIT' });
        const violation = checkState(nodes.length - 1);
        if (violation) {
            return {
                model: config.model,
                ok: false,
                statesExplored: nodes.length,
                transitionsEvaluated,
                maxDepth,
                invariantsChecked: config.invariants.map(i => i.name),
                witnessesReached,
                counterexample: violation,
            };
        }
    }

    let head = 0;
    while (head < nodes.length) {
        const current = nodes[head];
        const steps = config.transitions(current.state);
        for (const step of steps) {
            transitionsEvaluated++;
            const nextKey = config.encode(step.next);
            if (visited.has(nextKey)) continue;
            if (nodes.length >= maxStates) {
                throw Error(`State space bound (${maxStates}) exceeded for ${config.model}`);
            }
            visited.add(nextKey);
            const depth = current.depth + 1;
            if (depth > maxDepth) maxDepth = depth;
            const nextIndex = nodes.length;
            nodes.push({
                state: step.next,
                key: nextKey,
                depth,
                parent: head,
                action: step.action,
            });
            const violation = checkState(nextIndex);
            if (violation) {
                return {
                    model: config.model,
                    ok: false,
                    statesExplored: nodes.length,
                    transitionsEvaluated,
                    maxDepth,
                    invariantsChecked: config.invariants.map(i => i.name),
                    witnessesReached,
                    counterexample: violation,
                };
            }
        }
        head++;
    }

    return {
        model: config.model,
        ok: true,
        statesExplored: nodes.length,
        transitionsEvaluated,
        maxDepth,
        invariantsChecked: config.invariants.map(i => i.name),
        witnessesReached,
        counterexample: null,
    };
}

// ============================================================================
// 1. Budget Ledger Model (`scripts/blue-finch/budget.ts`)
// ============================================================================

export type CostRow = {
    id: number;
    day: number;
    reserved: number;
    actual: number | null; // null => held; >= 0 => settled or rejected (0)
    // Ghost variables for formal invariant verification:
    handleLive: boolean; // false after process crash/restart
    overage: boolean; // true iff external provider reported actual > reserved
};

// Real days per window, independent of the company's simulated clock.
export const pilotDays = { 1: 1, 2: 7, 3: 9 } as const;

export type PilotWindowState = {
    id: keyof typeof pilotDays;
    baseline: number;
    expired: boolean;
    exhausted: boolean;
};

export type BudgetModelState = {
    day: number;
    pilot: PilotWindowState | null;
    costs: CostRow[];
    pauses: number[];
    // Ghost ledger of admitted reservations to verify no reservation is ever lost.
    admittedIds: number[];
    // Ghost tracking for external provider overage (`actual > reserved` in `budget.ts:116-120`).
    hadOverage: boolean;
    overageSettledDay: number | null;
    overagePilotId: number | null;
    reservedWhilePaused: boolean;
};

export type BudgetModelOptions = {
    modelName?: string;
    dailyCap?: number; // integer microdollars; real default = 5_000_000
    maxDays?: number;
    maxCosts?: number;
    amounts?: number[];
    includeOverage?: boolean;
    startInPilot?: 2 | 3;
};

function computeBudgetStatus(state: BudgetModelState, dailyCap: number) {
    let daySpent = 0;
    let dayHeld = 0;
    for (const c of state.costs) {
        if (c.day !== state.day) continue;
        if (c.actual === null) dayHeld += c.reserved;
        else daySpent += c.actual;
    }
    const ceiling = dailyCap * (state.pilot ? pilotDays[state.pilot.id] : 1);
    let pilotSpent = 0;
    let pilotHeld = 0;
    if (state.pilot) {
        for (const c of state.costs) {
            if (c.id <= state.pilot.baseline) continue;
            if (c.actual === null) pilotHeld += c.reserved;
            else pilotSpent += c.actual;
        }
    }
    const available = ceiling - pilotSpent - pilotHeld;
    const exactRemaining = Math.max(0, Math.min(available, dailyCap - daySpent - dayHeld));
    // Exact IEEE-754 USD float conversions from `budget.ts:72-80`:
    const remainingUsd = exactRemaining / 1e6;
    const pilotLimitUsd = ceiling / 1e6;
    const pilotSpentUsd = pilotSpent / 1e6;
    const pilotHeldUsd = pilotHeld / 1e6;
    const pilotExhausted = state.pilot ? (state.pilot.exhausted || available <= 0) : false;
    const paused = (state.pilot ? (state.pilot.expired || pilotExhausted) : false)
        || (daySpent + dayHeld >= dailyCap)
        || state.pauses.includes(state.day);
    return {
        daySpent,
        dayHeld,
        ceiling,
        pilotSpent,
        pilotHeld,
        available,
        exactRemaining,
        remainingUsd,
        pilotLimitUsd,
        pilotSpentUsd,
        pilotHeldUsd,
        pilotExhausted,
        paused,
    };
}

export function checkPilotCeiling(id: 2 | 3) {
    return checkBudgetLedgerModel({
        modelName: id === 2 ? 'BudgetLedger(weekly-ceiling)' : 'BudgetLedger(company-ceiling)',
        startInPilot: id,
        maxDays: 3,
        maxCosts: 3,
        amounts: [2_836_160, 5_000_000],
        includeOverage: false,
    });
}

export function checkBudgetLedgerModel(options: BudgetModelOptions = {}): CheckResult<BudgetModelState> {
    const modelName = options.modelName ?? 'BudgetLedger';
    const dailyCap = options.dailyCap ?? 5_000_000;
    const maxDays = options.maxDays ?? 2;
    // Exact Blue Finch microdollar reservation sizes from `budget.test.ts`:
    // 2_163_840 = Astra max reservation, 2_836_160 = exact complement to $5.00 daily cap.
    const amounts = options.amounts ?? [2_163_840, 2_836_160];
    const includeOverage = options.includeOverage ?? true;
    const start = options.startInPilot;
    // Keep the real $35 and $45 ceilings. Fix a prefix of fully spent days
    // and exhaustively explore the last $10 across three Vienna dates.
    const prefix = start ? pilotDays[start] - 2 : 0;
    const costs = Array.from({ length: prefix }, (_, i) => ({
        id: i + 1, day: i - prefix, reserved: dailyCap, actual: dailyCap, handleLive: false, overage: false,
    }));
    const maxCosts = prefix + (options.maxCosts ?? 3);
    const initial: BudgetModelState = {
        day: 0, costs, pauses: [], admittedIds: costs.map(c => c.id),
        pilot: { id: start ?? 1, baseline: 0, expired: false, exhausted: false },
        hadOverage: false, overageSettledDay: null, overagePilotId: null, reservedWhilePaused: false,
    };
    const initialStates = start ? [initial] : [initial, { ...initial, pilot: null }];

    function encode(s: BudgetModelState): string {
        const p = s.pilot ? `${s.pilot.id}:${s.pilot.baseline}:${s.pilot.expired ? 1 : 0}:${s.pilot.exhausted ? 1 : 0}` : '-';
        const c = s.costs.map(r => `${r.id}@${r.day}:${r.reserved}/${r.actual ?? 'H'}:${r.handleLive ? 1 : 0}:${r.overage ? 1 : 0}`).join(',');
        return `d${s.day}|p${p}|z${s.pauses.join(',')}|c[${c}]|o${s.hadOverage ? `${s.overageSettledDay}:${s.overagePilotId ?? '-'}` : '0'}|r${s.reservedWhilePaused ? 1 : 0}`;
    }

    function addPause(pauses: number[], day: number): number[] {
        return pauses.includes(day) ? pauses : [...pauses, day].sort((a, b) => a - b);
    }

    function transitions(s: BudgetModelState): Step<BudgetModelState>[] {
        const out: Step<BudgetModelState>[] = [];
        const st = computeBudgetStatus(s, dailyCap);

        // 1. reserve(amount) — mirrors `budget.ts:85-109` including float round-trip at lines 96 & 99.
        if (s.costs.length < maxCosts) {
            for (const amount of amounts) {
                const roundedRemaining = Math.round(st.remainingUsd * 1e6);
                const roundedPilotAvail = s.pilot
                    ? Math.round((st.pilotLimitUsd - st.pilotSpentUsd - st.pilotHeldUsd) * 1e6)
                    : 0;

                if (!st.paused && amount <= roundedRemaining) {
                    const id = s.costs.length + 1;
                    const row: CostRow = { id, day: s.day, reserved: amount, actual: null, handleLive: true, overage: false };
                    out.push({
                        action: `reserve(${amount})->id#${id}`,
                        next: {
                            ...s,
                            costs: [...s.costs, row],
                            admittedIds: [...s.admittedIds, id],
                            reservedWhilePaused: s.reservedWhilePaused || st.paused,
                        },
                    });
                } else if (s.pilot && !s.pilot.expired && amount > roundedPilotAvail) {
                    if (!s.pilot.exhausted) {
                        out.push({
                            action: `reserve(${amount})->exhaustPilot`,
                            next: { ...s, pilot: { ...s.pilot, exhausted: true } },
                        });
                    }
                } else if (!s.pilot?.expired && !st.pilotExhausted) {
                    if (!s.pauses.includes(s.day)) {
                        out.push({
                            action: `reserve(${amount})->pauseDay(${s.day})`,
                            next: { ...s, pauses: addPause(s.pauses, s.day) },
                        });
                    }
                }
            }
        }

        // 2. settle(id, actual) / reject(id, status) — mirrors `budget.ts:111-128`.
        for (let i = 0; i < s.costs.length; i++) {
            const row = s.costs[i];
            if (!row.handleLive) continue;

            // Normal partial settlement (actual < reserved)
            const partial = Math.floor(row.reserved / 2);
            if (row.actual === null) {
                out.push({
                    action: `settle(id#${row.id},${partial})`,
                    next: {
                        ...s,
                        costs: s.costs.map((c, idx) => idx === i ? { ...c, actual: partial, handleLive: false } : c),
                    },
                });
                // Full settlement (actual === reserved)
                out.push({
                    action: `settle(id#${row.id},${row.reserved})`,
                    next: {
                        ...s,
                        costs: s.costs.map((c, idx) => idx === i ? { ...c, actual: row.reserved, handleLive: false } : c),
                    },
                });
                // Explicit provider rejection (429 / 400 -> actual = 0)
                out.push({
                    action: `reject(id#${row.id},429)`,
                    next: {
                        ...s,
                        costs: s.costs.map((c, idx) => idx === i ? { ...c, actual: 0, handleLive: false } : c),
                    },
                });
                // Non-rejection HTTP failure (503 -> retains reservation, actual stays null)
                out.push({
                    action: `httpError(id#${row.id},503)`,
                    next: {
                        ...s,
                        costs: s.costs.map((c, idx) => idx === i ? { ...c, handleLive: false } : c),
                    },
                });
                // Unexpected provider overage (actual > reserved -> pauses today & exhausts active pilot)
                if (includeOverage && !s.hadOverage) {
                    const over = row.reserved + 500_000;
                    out.push({
                        action: `settleOverage(id#${row.id},${over})`,
                        next: {
                            ...s,
                            costs: s.costs.map((c, idx) => idx === i ? { ...c, actual: over, handleLive: false, overage: true } : c),
                            pilot: s.pilot ? { ...s.pilot, exhausted: true } : null,
                            pauses: addPause(s.pauses, s.day),
                            hadOverage: true,
                            overageSettledDay: s.day,
                            overagePilotId: s.pilot?.id ?? null,
                        },
                    });
                }
            } else {
                // Idempotency check: duplicate settle/reject on already-settled row (`AND actual IS NULL`) is a no-op
                out.push({
                    action: `duplicateSettleOrReject(id#${row.id})`,
                    next: {
                        ...s,
                        costs: s.costs.map((c, idx) => idx === i ? { ...c, handleLive: false } : c),
                    },
                });
            }
        }

        // 3. Process crash / restart — drops all in-memory settle handles while SQLite rows persist.
        if (s.costs.some(c => c.handleLive)) {
            out.push({
                action: 'crashAndRestart',
                next: {
                    ...s,
                    costs: s.costs.map(c => ({ ...c, handleLive: false })),
                },
            });
        }

        // 4. Vienna midnight rollover (`day -> day + 1`).
        if (s.day + 1 < maxDays) {
            out.push({
                action: `viennaMidnight(d${s.day}->d${s.day + 1})`,
                next: { ...s, day: s.day + 1 },
            });
        }

        // Expiry permits a separate, explicit start of the next pilot only.
        if (s.pilot && !s.pilot.expired) {
            out.push({
                action: `expirePilot(${s.pilot.id})`,
                next: { ...s, pilot: { ...s.pilot, expired: true } },
            });
        }
        if (s.pilot?.expired && s.pilot.id !== 3) {
            const id = s.pilot.id === 1 ? 2 : 3;
            const baseline = s.costs.length ? s.costs[s.costs.length - 1].id : 0;
            out.push({
                action: `startPilot(days=${pilotDays[id]},baseline=${baseline})`,
                next: {
                    ...s,
                    pilot: { id, baseline, expired: false, exhausted: false },
                },
            });
        }

        return out;
    }

    const invariants: Invariant<BudgetModelState>[] = [
        {
            name: 'DailyCapNeverExceeded',
            check: s => {
                if (s.hadOverage) return null;
                const totalsByDay = new Map<number, number>();
                for (const c of s.costs) {
                    const contrib = c.actual === null ? c.reserved : c.actual;
                    totalsByDay.set(c.day, (totalsByDay.get(c.day) ?? 0) + contrib);
                }
                for (const [d, total] of totalsByDay) {
                    if (total > dailyCap) {
                        return `Day ${d} total ${total} exceeded daily cap ${dailyCap}`;
                    }
                }
                return null;
            },
        },
        {
            name: 'PilotCapNeverExceeded',
            check: s => {
                if (s.hadOverage || !s.pilot) return null;
                const st = computeBudgetStatus(s, dailyCap);
                const total = s.costs.slice(s.pilot.baseline).reduce((sum, c) => sum + (c.actual ?? c.reserved), 0);
                if (total !== st.pilotSpent + st.pilotHeld || total > dailyCap * pilotDays[s.pilot.id]) {
                    return `Pilot #${s.pilot.id} total ${total} inconsistent with ledger or ceiling ${st.ceiling}`;
                }
                return null;
            },
        },
        {
            name: 'NeverLoseReservation',
            check: s => {
                if (s.costs.length !== s.admittedIds.length) {
                    return `Admitted ${s.admittedIds.length} reservations but ledger has ${s.costs.length}`;
                }
                for (let i = 0; i < s.admittedIds.length; i++) {
                    const row = s.costs[i];
                    if (row.id !== s.admittedIds[i]) {
                        return `Missing or reordered reservation id#${s.admittedIds[i]}`;
                    }
                    if (row.actual === null && row.reserved <= 0) {
                        return `Held reservation id#${row.id} has non-positive reserved=${row.reserved}`;
                    }
                    if (row.actual !== null && row.actual < 0) {
                        return `Settled reservation id#${row.id} has negative actual=${row.actual}`;
                    }
                }
                // Verify crashed (non-live) unsettled rows remain counted in their original day & pilot window.
                for (const row of s.costs) {
                    if (!row.handleLive && row.actual === null) {
                        let dayHeld = 0;
                        for (const c of s.costs) {
                            if (c.day === row.day && c.actual === null) dayHeld += c.reserved;
                        }
                        if (dayHeld < row.reserved) {
                            return `Crashed reservation id#${row.id} lost from day ${row.day} held sum`;
                        }
                        if (s.pilot && row.id > s.pilot.baseline) {
                            const st = computeBudgetStatus(s, dailyCap);
                            if (st.pilotHeld < row.reserved) {
                                return `Crashed reservation id#${row.id} lost from pilot #${s.pilot.id} held sum`;
                            }
                        }
                    }
                }
                return null;
            },
        },
        {
            name: 'FloatRoundTripExact',
            check: s => {
                const st = computeBudgetStatus(s, dailyCap);
                const roundedRem = Math.round(st.remainingUsd * 1e6);
                if (roundedRem !== st.exactRemaining) {
                    return `remaining round-trip mismatch: float=${roundedRem}, exact=${st.exactRemaining}`;
                }
                if (s.pilot) {
                    const roundedPilot = Math.round((st.pilotLimitUsd - st.pilotSpentUsd - st.pilotHeldUsd) * 1e6);
                    if (roundedPilot !== st.available) {
                        return `pilot available round-trip mismatch: float=${roundedPilot}, exact=${st.available}`;
                    }
                }
                return null;
            },
        },
        {
            name: 'OverageFailsClosed',
            check: s => {
                if (s.reservedWhilePaused) return 'Admitted a reservation while budget was paused';
                if (!s.hadOverage) return null;
                const st = computeBudgetStatus(s, dailyCap);
                // The pilot window active at overage time must stay paused/exhausted, and the settlement day must stay paused.
                if (s.pilot && s.pilot.id === s.overagePilotId && !st.paused) {
                    return `Pilot #${s.pilot.id} not paused after unexpected provider overage`;
                }
                if (s.day === s.overageSettledDay && !st.paused) {
                    return `Day ${s.day} not paused after unexpected provider overage`;
                }
                return null;
            },
        },
    ];

    const witnesses: Witness<BudgetModelState>[] = start
        ? [
            { name: 'crossesMidnightWithHeldReservation', predicate: s => s.costs.some(c => c.actual === null && c.day < s.day) },
            { name: 'exhaustsPilotAcrossMidnight', predicate: s => s.day > 0 && s.pilot?.id === start && s.pilot.exhausted },
            { name: 'pausesDayWithoutExhaustingPilot', predicate: s => s.pilot?.id === start && !s.pilot.exhausted && s.pauses.includes(s.day) },
            { name: 'fillsPilotWithHeldReservation', predicate: s => s.pilot?.id === start &&
                s.costs.some(c => c.actual === null) && computeBudgetStatus(s, dailyCap).available === 0 },
        ]
        : [
            { name: 'crossesMidnightWithHeldReservation', predicate: s => s.costs.some(c => c.actual === null && c.day < s.day) },
            { name: 'reachesWeekPilotWithPriorDaySpend', predicate: s => s.pilot?.id === 2 && s.costs.some(c => c.id <= s.pilot!.baseline && c.day === s.day) },
            { name: 'companyRetainsEarlierDailyHold', predicate: s => {
                if (s.pilot?.id !== 3 || !s.pilot.baseline) return false;
                const st = computeBudgetStatus(s, dailyCap);
                return st.dayHeld > 0 && st.pilotHeld === 0 && st.exactRemaining < dailyCap;
            } },
            { name: 'companyExpires', predicate: s => s.pilot?.id === 3 && s.pilot.expired && computeBudgetStatus(s, dailyCap).paused },
            { name: 'crashedReservationPersistsAcrossMidnight', predicate: s => s.costs.some(c => !c.handleLive && c.actual === null && c.day < s.day) },
            { name: 'settlesAfterMidnight', predicate: s => s.costs.some(c => c.actual !== null && c.actual > 0 && c.day < s.day) },
            { name: 'exhaustsPilot', predicate: s => Boolean(s.pilot?.exhausted) },
        ];

    return exploreBFS({
        model: modelName,
        initialStates,
        encode,
        transitions,
        invariants,
        witnesses,
    });
}

// ============================================================================
// 2. Lease Scheduler Model (`scripts/blue-finch/scheduler.ts`)
// ============================================================================

export type ShiftState =
    | 'active'
    | 'completed'
    | 'interrupted'
    | 'uncertain'
    | 'login'
    | 'checked';

export type WorkerPhase =
    | 'running' // active worker, no write check in progress
    | 'checked_before_write' // passed `check()` in `beforeWrite`, about to run `UPDATE attempted=1` (models non-atomic pre-fix `scheduler.ts:104-105`)
    | 'done'; // worker finished or crashed

export type ShiftRecord = {
    id: number;
    actor: number; // 0, 1, 2
    state: ShiftState;
    attempted: boolean;
    lease: number | null;
    savedOutcome: 'none' | 'completed' | 'interrupted';
    worker: WorkerPhase;
    // Ghost variable: true iff a browser write was actually dispatched to WordPress.
    writeDispatched: boolean;
    // Absent before begin(), null record until saved(). Count actual POSTs
    // separately so a lost response cannot hide a second dispatch.
    delivery?: { record: number | null; sends: number };
};

export type SchedulerModelState = {
    now: number;
    enabled: boolean;
    nextShiftId: number;
    shifts: ShiftRecord[];
};

export type SchedulerModelOptions = {
    actors?: number;
    maxShifts?: number;
    maxTime?: number;
    leaseDuration?: number;
    // `false` reproduces the pre-fix TOCTOU between `check()` and `UPDATE shifts SET attempted=1`
    // in `scheduler.ts:103-106` under concurrent lease reclaim; `true` models the atomic conditional UPDATE.
    atomicBeforeWrite?: boolean;
    companyDelivery?: boolean;
    retryPendingDelivery?: boolean; // Deliberately unsafe variant for the negative test.
};

function closeShiftInModel(shift: ShiftRecord, fallback: 'interrupted' | 'login'): ShiftRecord {
    if (shift.state !== 'active') return shift;
    const outcome = shift.savedOutcome === 'none' ? fallback : shift.savedOutcome;
    const pending = shift.attempted || shift.delivery?.record === null;
    const nextState: ShiftState = pending && outcome === 'interrupted' ? 'uncertain' : outcome;
    return { ...shift, state: nextState, lease: null };
}

export function checkLeaseSchedulerModel(options: SchedulerModelOptions = {}): CheckResult<SchedulerModelState> {
    const actors = options.actors ?? 3;
    const maxShifts = options.maxShifts ?? (options.companyDelivery ? 2 : 3);
    const maxTime = options.maxTime ?? 2;
    const leaseDuration = options.leaseDuration ?? 1;
    const atomicBeforeWrite = options.atomicBeforeWrite ?? true;

    const initial: SchedulerModelState = {
        now: 0,
        enabled: true,
        nextShiftId: 1,
        shifts: [],
    };

    function encode(s: SchedulerModelState): string {
        const rows = s.shifts
            .map(r => `${r.id}:a${r.actor}:${r.state}:${r.attempted ? 1 : 0}:l${r.lease ?? '-'}:v${r.savedOutcome[0]}:w${r.worker[0]}:d${r.writeDispatched ? 1 : 0}` +
                (r.delivery ? `:mail${r.delivery.sends}/${r.delivery.record ?? '?'}` : ''))
            .join(',');
        return `t${s.now}|e${s.enabled ? 1 : 0}|n${s.nextShiftId}|[${rows}]`;
    }

    function transitions(s: SchedulerModelState): Step<SchedulerModelState>[] {
        const out: Step<SchedulerModelState>[] = [];

        // 1. claim(actor) — mirrors `scheduler.ts:70-88` (`BEGIN IMMEDIATE`, count<2, actor not in active/uncertain/login).
        // Lossless actor-symmetry reduction: all actors obey identical lease rules, so a fresh actor
        // only needs to be claimed in canonical order (smallest unused actor index).
        const activeCount = s.shifts.filter(r => r.state === 'active').length;
        if (s.enabled && activeCount < 2 && s.shifts.length < maxShifts) {
            const maxUsedActor = s.shifts.reduce((m, r) => Math.max(m, r.actor), -1);
            const upperActor = Math.min(actors - 1, maxUsedActor + 1);
            for (let actor = 0; actor <= upperActor; actor++) {
                const held = s.shifts.some(r => r.actor === actor && (r.state === 'active' || r.state === 'uncertain' || r.state === 'login'));
                if (held) continue;
                const shift: ShiftRecord = {
                    id: s.nextShiftId,
                    actor,
                    state: 'active',
                    attempted: false,
                    lease: s.now + leaseDuration,
                    savedOutcome: 'none',
                    worker: 'running',
                    writeDispatched: false,
                };
                out.push({
                    action: `claim(actor=${actor})->shift#${shift.id}`,
                    next: { ...s, nextShiftId: s.nextShiftId + 1, shifts: [...s.shifts, shift] },
                });
            }
        }

        // 2. Per-worker transitions for any live worker (`worker !== 'done'`).
        for (let i = 0; i < s.shifts.length; i++) {
            const sh = s.shifts[i];
            // One scheduled visit gets incoming mail. The next visit can be
            // for the same person, but never reuses the first visit's key.
            const mail = sh.delivery;
            const preparing = options.companyDelivery && sh.id === 1 && mail?.record == null;
            if (preparing) {
                const advance = (action: string, delivery: ShiftRecord['delivery']) => out.push({
                    action: `${action}(shift#${sh.id})`,
                    next: { ...s, shifts: s.shifts.map(r => r === sh ? { ...r, delivery } : r) },
                });
                if (sh.worker === 'running') {
                    if (!mail) {
                        // INSERT ... SELECT checks the live lease and enabled flag atomically.
                        if (s.enabled && sh.state === 'active' && sh.lease !== null && sh.lease > s.now) {
                            advance('beginDelivery', { record: null, sends: 0 });
                        }
                    } else if (mail.sends === 0) {
                        advance('postDelivery', { record: null, sends: 1 });
                    } else {
                        // A late receipt can fill in the record, never release a reclaimed hold.
                        advance('saveDeliveryReceipt', { ...mail, record: 123 });
                    }
                } else if (options.retryPendingDelivery && mail && sh.state === 'uncertain') {
                    advance('retryWithoutReceipt', { ...mail, sends: mail.sends + 1 });
                }
            }
            if (sh.worker === 'done') continue;

            if (sh.worker === 'running') {
                // Employee actions start only after prepareMail returns.
                if (!preparing && atomicBeforeWrite) {
                    // Single atomic conditional UPDATE (`state='active' AND lease>now AND enabled`).
                    if (s.enabled && sh.state === 'active' && sh.lease !== null && sh.lease > s.now) {
                        out.push({
                            action: `beforeWriteAtomic(shift#${sh.id})`,
                            next: {
                                ...s,
                                shifts: s.shifts.map((r, idx) => idx === i
                                    ? { ...r, attempted: true, writeDispatched: true }
                                    : r),
                            },
                        });
                    }
                } else if (!preparing) {
                    // Pre-fix two-step `beforeWrite()`: Step 1 = `check()` passes.
                    if (s.enabled && sh.state === 'active' && sh.lease !== null && sh.lease > s.now) {
                        out.push({
                            action: `beforeWriteCheck(shift#${sh.id})`,
                            next: {
                                ...s,
                                shifts: s.shifts.map((r, idx) => idx === i
                                    ? { ...r, worker: 'checked_before_write' }
                                    : r),
                            },
                        });
                    }
                }

                // 2b. Save completed visit and close shift cleanly (`finish` + `finally: closeShift`).
                if (!preparing && sh.state === 'active') {
                    out.push({
                        action: `completeVisit(shift#${sh.id})`,
                        next: {
                            ...s,
                            shifts: s.shifts.map((r, idx) => idx === i
                                ? closeShiftInModel({ ...r, savedOutcome: 'completed', worker: 'done' }, 'interrupted')
                                : r),
                        },
                    });
                }

                // Mail preparation precedes the employee visit, so errors
                // there leave no saved visit outcome for closeShift to read.
                out.push({
                    action: preparing ? `interruptDelivery(shift#${sh.id})` : `interruptWithEvidence(shift#${sh.id})`,
                    next: {
                        ...s,
                        shifts: s.shifts.map((r, idx) => idx === i
                            ? closeShiftInModel({ ...r, savedOutcome: preparing ? 'none' : 'interrupted', worker: 'done' }, 'interrupted')
                            : r),
                    },
                });

                // 2d. ProfileError (auth challenge) before saving evidence -> `fallback = 'login'`.
                if (!mail && sh.savedOutcome === 'none') {
                    out.push({
                        action: `profileError(shift#${sh.id})`,
                        next: {
                            ...s,
                            shifts: s.shifts.map((r, idx) => idx === i
                                ? closeShiftInModel({ ...r, worker: 'done' }, 'login')
                                : r),
                        },
                    });
                }

                // 2e. Hard process crash — worker dies without running `finally { closeShift }`.
                out.push({
                    action: `crashWorker(shift#${sh.id})`,
                    next: {
                        ...s,
                        shifts: s.shifts.map((r, idx) => idx === i ? { ...r, worker: 'done' } : r),
                    },
                });
            } else if (sh.worker === 'checked_before_write') {
                // Pre-fix Step 2: unguarded `UPDATE shifts SET attempted=1 WHERE id=?` + dispatch write!
                out.push({
                    action: `beforeWriteUpdateAndDispatch(shift#${sh.id})`,
                    next: {
                        ...s,
                        shifts: s.shifts.map((r, idx) => idx === i
                            ? { ...r, attempted: true, writeDispatched: true, worker: 'running' }
                            : r),
                    },
                });
            }
        }

        // 3. tick() — reclaims every active shift whose `lease <= now` (`scheduler.ts:126-128`).
        if (s.shifts.some(r => r.state === 'active' && r.lease !== null && r.lease <= s.now)) {
            out.push({
                action: `tickReclaim(t=${s.now})`,
                next: {
                    ...s,
                    shifts: s.shifts.map(r => (r.state === 'active' && r.lease !== null && r.lease <= s.now)
                        ? closeShiftInModel(r, 'interrupted')
                        : r),
                },
            });
        }

        // 4. Operator `release(id)` for any held (`uncertain` | `login`) shift (`scheduler.ts:179-187`).
        for (let i = 0; i < s.shifts.length; i++) {
            const sh = s.shifts[i];
            if (sh.state === 'uncertain' || sh.state === 'login') {
                out.push({
                    action: `release(shift#${sh.id})`,
                    next: {
                        ...s,
                        shifts: s.shifts.map((r, idx) => idx === i ? { ...r, state: 'checked' } : r),
                    },
                });
            }
        }

        // 5. Pause / resume scheduler (`setEnabled`).
        out.push({
            action: s.enabled ? 'pauseScheduler' : 'resumeScheduler',
            next: { ...s, enabled: !s.enabled },
        });

        // 6. Advance logical clock (`now -> now + 1`).
        if (s.now < maxTime) {
            out.push({
                action: `advanceClock(t${s.now}->t${s.now + 1})`,
                next: { ...s, now: s.now + 1 },
            });
        }

        return out;
    }

    const invariants: Invariant<SchedulerModelState>[] = [
        {
            name: 'MaxTwoConcurrentLeases',
            check: s => {
                const active = s.shifts.filter(r => r.state === 'active').length;
                return active > 2 ? `Active shifts = ${active} > 2` : null;
            },
        },
        {
            name: 'AtMostOneActiveOrHeldPerActor',
            check: s => {
                for (let a = 0; a < actors; a++) {
                    const count = s.shifts.filter(
                        r => r.actor === a && (r.state === 'active' || r.state === 'uncertain' || r.state === 'login'),
                    ).length;
                    if (count > 1) return `Actor ${a} has ${count} active/held shifts`;
                }
                return null;
            },
        },
        {
            name: 'UncertainWriteAlwaysHeld',
            check: s => {
                for (const r of s.shifts) {
                    if (r.writeDispatched && r.savedOutcome !== 'completed' && r.state === 'interrupted') {
                        return `Shift #${r.id} (actor ${r.actor}) dispatched a write without completing, yet closed as 'interrupted' instead of holding in 'uncertain'`;
                    }
                }
                return null;
            },
        },
        {
            name: 'NoConcurrentFollowUpAfterUncertainWrite',
            check: s => {
                for (const r of s.shifts) {
                    if (r.writeDispatched && r.savedOutcome !== 'completed' && r.state !== 'checked') {
                        const later = s.shifts.find(o => o.actor === r.actor && o.id > r.id);
                        if (later) {
                            return `Actor ${r.actor} claimed shift #${later.id} while shift #${r.id} had an unreviewed uncertain write (state=${r.state})`;
                        }
                    }
                }
                return null;
            },
        },
    ];

    const witnesses: Witness<SchedulerModelState>[] = [
        { name: 'twoConcurrentLeasesActive', predicate: s => s.shifts.filter(r => r.state === 'active').length === 2 },
        { name: 'reclaimedDeadWriteToUncertain', predicate: s => s.shifts.some(r => r.state === 'uncertain' && r.writeDispatched) },
        { name: 'releasedHoldAllowsFutureVisit', predicate: s => s.shifts.some(r => r.state === 'checked') && s.shifts.some(r => r.state === 'active') },
        { name: 'loginHoldIsolatedToOneActor', predicate: s => s.shifts.some(r => r.state === 'login') && s.shifts.some(r => r.state === 'active') },
    ];

    if (options.companyDelivery) {
        invariants.push({
            name: 'AtMostOneDeliveryPerVisit',
            check: s => s.shifts.some(r => r.delivery && r.delivery.sends > 1)
                ? 'A visit dispatched a second mail POST after a lost response' : null,
        }, {
            name: 'UnconfirmedDeliveryAlwaysHeld',
            check: s => s.shifts.some(r => r.delivery?.record === null &&
                !['active', 'uncertain', 'checked'].includes(r.state))
                ? 'A pending delivery closed without holding its profile' : null,
        });
        witnesses.push(
            { name: 'lostReceiptHeld', predicate: s => s.shifts.some(r => r.state === 'uncertain' && !r.attempted &&
                r.worker === 'done' && r.savedOutcome === 'none' && r.delivery?.sends === 1 && r.delivery.record === null) },
            { name: 'confirmedDeliveryWithoutEmployeeWrite', predicate: s => s.shifts.some(r =>
                r.state === 'interrupted' && r.delivery?.record === 123 && !r.attempted) },
            { name: 'lateReceiptKeepsHold', predicate: s => s.shifts.some(r => r.state === 'uncertain' &&
                r.delivery?.record === 123 && !r.attempted) },
            { name: 'checkedDeliveryAllowsNewVisit', predicate: s => s.shifts[0]?.state === 'checked' &&
                s.shifts[0].delivery?.record === null && s.shifts[1]?.actor === s.shifts[0].actor },
        );
    }

    return exploreBFS({
        model: options.companyDelivery ? 'LeaseScheduler(company-delivery)' :
            atomicBeforeWrite ? 'LeaseScheduler' : 'LeaseScheduler(pre-fix-non-atomic-beforeWrite)',
        initialStates: [initial],
        encode,
        transitions,
        invariants,
        witnesses,
    });
}

// ============================================================================
// 3. Crash-Resumable GitHub Issue-Filing Model (`scripts/blue-finch/runtime.ts`)
// ============================================================================

export type JobStage =
    | 'ready'
    | 'creating'
    | 'created'
    | 'placing'
    | 'backlog'
    | 'closed'
    | 'duplicate'
    | 'public-review';

export type BoardStatus = 'none' | 'todo' | 'backlog' | 'in-progress';

export type JobPc =
    | 'idle'
    | 'file_claimed' // executed `UPDATE stage='creating'`, before `tracker.create()`
    | 'file_created_on_gh' // `tracker.create()` succeeded on GitHub, before `UPDATE stage='created'`
    | 'place_added' // `tracker.add()` succeeded, before `UPDATE stage='placing'`
    | 'place_marked' // `UPDATE stage='placing', item, initial` committed, before `tracker.setBacklog()`
    | 'place_set_backlog'; // `tracker.setBacklog()` succeeded, before readback + `UPDATE stage='backlog'`

export type GhIssue = {
    number: number;
    markerKey: string; // embedded `<!-- blue-finch:v1:<key> -->`
    normalizedTitle: string;
    state: 'OPEN' | 'CLOSED';
    visibleInList: boolean; // models eventual-consistency / delayed receipt visibility
    titleEditedByHuman: boolean;
    itemAdded: boolean;
    boardStatus: BoardStatus;
    humanTriageMoved: boolean;
    humanTriageAfterPlacing: boolean;
};

export type FilingJob = {
    key: string;
    rawTitle: string;
    normalizedTitle: string;
    stage: JobStage;
    issueNumber: number | null;
    itemAdded: boolean;
    initialStatus: BoardStatus | null;
    pc: JobPc;
};

export type FilingModelState = {
    canFile: boolean;
    jobs: FilingJob[];
    issues: GhIssue[];
    // Ghost counters:
    createCallsByKey: Record<string, number>;
    createCallsByNormTitle: Record<string, number>;
    humanTriageOverwritten: boolean;
    humanTriageAfterPlacingOverwritten: boolean;
};

export type FilingModelOptions = {
    // Mode 'single': exhaustive single-job lifecycle across every crash point, delayed receipts,
    // human title edit, human close, human project triage, and `canFile=false` (`public-review`).
    // Mode 'multi': two findings with distinct symptom keys (`k1`, `k2`) whose titles differ only in
    // punctuation (same `normalize(title)`), testing normalized deduplication across crashes/delays.
    mode?: 'single' | 'multi';
    // `false` reproduces pre-fix `runtime.ts:58` (`COLLATE NOCASE` instead of `normalize(title)`) +
    // `file()` not checking sibling `'creating'` jobs; `true` models the normalized dedupe fix.
    dedupeNormalizedJobs?: boolean;
    // `true` checks whether human triage occurring in the crash window between `tracker.add()`
    // and `UPDATE jobs SET stage='placing'` can be overwritten on recovery (known documented window).
    checkPrePlacingTriageWindow?: boolean;
};

export function normalizeTitle(title: string): string {
    return title.toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
}

export function checkIssueFilingModel(options: FilingModelOptions = {}): CheckResult<FilingModelState> {
    const mode = options.mode ?? 'single';
    const dedupeNormalizedJobs = options.dedupeNormalizedJobs ?? true;
    const checkPrePlacingTriageWindow = options.checkPrePlacingTriageWindow ?? false;

    function recordJob(jobs: FilingJob[], key: string, rawTitle: string, issues: GhIssue[]): FilingJob[] {
        const norm = normalizeTitle(rawTitle);
        const visible = issues.filter(i => i.visibleInList);
        if (visible.some(t => t.markerKey === key || t.normalizedTitle === norm)) return jobs;
        const pending = jobs.find(j => dedupeNormalizedJobs
            ? (j.key === key || j.normalizedTitle === norm)
            : (j.key === key || j.rawTitle.toLowerCase() === rawTitle.toLowerCase()));
        if (pending) return jobs;
        return [...jobs, {
            key,
            rawTitle,
            normalizedTitle: norm,
            stage: 'ready',
            issueNumber: null,
            itemAdded: false,
            initialStatus: null,
            pc: 'idle',
        }];
    }

    const initialStates: FilingModelState[] = mode === 'single'
        ? [
            // Fresh single finding ready to file
            {
                canFile: true,
                jobs: [{
                    key: 'k1', rawTitle: 'Search hides project', normalizedTitle: 'search hides project',
                    stage: 'ready', issueNumber: null, itemAdded: false, initialStatus: null, pc: 'idle',
                }],
                issues: [],
                createCallsByKey: {},
                createCallsByNormTitle: {},
                humanTriageOverwritten: false,
                humanTriageAfterPlacingOverwritten: false,
            },
            // Public repo without filing approval (`canFile = false`)
            {
                canFile: false,
                jobs: [{
                    key: 'k1', rawTitle: 'Search hides project', normalizedTitle: 'search hides project',
                    stage: 'ready', issueNumber: null, itemAdded: false, initialStatus: null, pc: 'idle',
                }],
                issues: [],
                createCallsByKey: {},
                createCallsByNormTitle: {},
                humanTriageOverwritten: false,
                humanTriageAfterPlacingOverwritten: false,
            },
            // Pre-existing human issue with matching normalized title
            {
                canFile: true,
                jobs: [{
                    key: 'k1', rawTitle: 'Search: hides project', normalizedTitle: 'search hides project',
                    stage: 'ready', issueNumber: null, itemAdded: false, initialStatus: null, pc: 'idle',
                }],
                issues: [{
                    number: 1, markerKey: 'human', normalizedTitle: 'search hides project',
                    state: 'OPEN', visibleInList: true, titleEditedByHuman: false,
                    itemAdded: true, boardStatus: 'in-progress', humanTriageMoved: false,
                    humanTriageAfterPlacing: false,
                }],
                createCallsByKey: {},
                createCallsByNormTitle: {},
                humanTriageOverwritten: false,
                humanTriageAfterPlacingOverwritten: false,
            },
        ]
        : [
            // Two findings with distinct keys and punctuation-variant titles arriving via `record()`
            (() => {
                const issues: GhIssue[] = [];
                let jobs: FilingJob[] = [];
                jobs = recordJob(jobs, 'k1', 'Search: hides project', issues);
                jobs = recordJob(jobs, 'k2', 'Search hides project', issues);
                return {
                    canFile: true,
                    jobs,
                    issues,
                    createCallsByKey: {},
                    createCallsByNormTitle: {},
                    humanTriageOverwritten: false,
                    humanTriageAfterPlacingOverwritten: false,
                };
            })(),
        ];

    function encode(s: FilingModelState): string {
        const j = s.jobs.map(x => `${x.key}:${x.stage}:#${x.issueNumber ?? '-'}:i${x.itemAdded ? 1 : 0}:s${x.initialStatus ?? '-'}:p${x.pc}`).join(',');
        const g = s.issues.map(x => `#${x.number}:${x.markerKey}:${x.state[0]}:v${x.visibleInList ? 1 : 0}:e${x.titleEditedByHuman ? 1 : 0}:a${x.itemAdded ? 1 : 0}:b${x.boardStatus}:h${x.humanTriageMoved ? 1 : 0}${x.humanTriageAfterPlacing ? 1 : 0}`).join(',');
        const ck = Object.entries(s.createCallsByKey).sort().map(([k, v]) => `${k}=${v}`).join(',');
        const ct = Object.entries(s.createCallsByNormTitle).sort().map(([k, v]) => `${k}=${v}`).join(',');
        return `f${s.canFile ? 1 : 0}|J[${j}]|G[${g}]|K[${ck}]|T[${ct}]|O${s.humanTriageOverwritten ? 1 : 0}${s.humanTriageAfterPlacingOverwritten ? 1 : 0}`;
    }

    function transitions(s: FilingModelState): Step<FilingModelState>[] {
        const out: Step<FilingModelState>[] = [];

        // `processQueue()` public-review gate (`runtime.ts:156`): hold `'ready'` jobs if `!canFile`.
        if (!s.canFile && s.jobs.some(j => j.stage === 'ready' && j.pc === 'idle')) {
            out.push({
                action: 'holdPublicReview',
                next: {
                    ...s,
                    jobs: s.jobs.map(j => (j.stage === 'ready' && j.pc === 'idle')
                        ? { ...j, stage: 'public-review' }
                        : j),
                },
            });
        }

        // Per-job transitions in `file()` (`runtime.ts:89-108`) and `place()` (`runtime.ts:110-125`).
        for (let i = 0; i < s.jobs.length; i++) {
            const job = s.jobs[i];
            const visibleIssues = s.issues.filter(t => t.visibleInList);

            // --- `file()` phase ---
            if (job.pc === 'idle' && (job.stage === 'ready' || job.stage === 'creating')) {
                const byMarker = visibleIssues.find(t => t.markerKey === job.key);
                if (byMarker) {
                    // External-receipt reconciliation! Works even if human edited title or closed issue.
                    const nextStage: JobStage = byMarker.state === 'OPEN' ? 'created' : 'closed';
                    out.push({
                        action: `reconcileByMarker(${job.key}->#${byMarker.number}:${nextStage})`,
                        next: {
                            ...s,
                            jobs: s.jobs.map((x, idx) => idx === i
                                ? { ...x, stage: nextStage, issueNumber: byMarker.number, pc: 'idle' }
                                : x),
                        },
                    });
                } else if (job.stage === 'ready' && s.canFile) {
                    const dup = visibleIssues.find(t => !t.titleEditedByHuman && t.normalizedTitle === job.normalizedTitle);
                    const siblingCreating = dedupeNormalizedJobs && s.jobs.some(
                        (other, idx) => idx !== i && other.normalizedTitle === job.normalizedTitle && other.stage === 'creating',
                    );
                    const siblingFiled = dedupeNormalizedJobs
                        ? s.jobs.find((other, idx) => idx !== i && other.normalizedTitle === job.normalizedTitle && other.issueNumber !== null)
                        : undefined;

                    if (dup) {
                        out.push({
                            action: `markDuplicate(${job.key}->#${dup.number})`,
                            next: {
                                ...s,
                                jobs: s.jobs.map((x, idx) => idx === i
                                    ? { ...x, stage: 'duplicate', issueNumber: dup.number }
                                    : x),
                            },
                        });
                    } else if (siblingFiled) {
                        out.push({
                            action: `markSiblingDuplicate(${job.key}->#${siblingFiled.issueNumber})`,
                            next: {
                                ...s,
                                jobs: s.jobs.map((x, idx) => idx === i
                                    ? { ...x, stage: 'duplicate', issueNumber: siblingFiled.issueNumber }
                                    : x),
                            },
                        });
                    } else if (!siblingCreating) {
                        // Step 1 of `file`: `UPDATE jobs SET stage='creating' WHERE key=? AND stage='ready'`
                        out.push({
                            action: `claimCreating(${job.key})`,
                            next: {
                                ...s,
                                jobs: s.jobs.map((x, idx) => idx === i
                                    ? { ...x, stage: 'creating', pc: 'file_claimed' }
                                    : x),
                            },
                        });
                    }
                }
                // Note: if `!byMarker && job.stage === 'creating'`, `file()` throws 'Issue creation needs reconciliation'
                // (self-loop / no state mutation).
            }

            // Crash right after `UPDATE stage='creating'`, BEFORE `tracker.create()` reaches GitHub.
            if (job.pc === 'file_claimed') {
                out.push({
                    action: `crashBeforeGitHubCreate(${job.key})`,
                    next: {
                        ...s,
                        jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'idle' } : x),
                    },
                });
                // Execute `tracker.create()` -> GitHub creates issue (either immediately visible or delayed!).
                for (const visibleInList of [true, false]) {
                    const num = s.issues.length + 1;
                    const created: GhIssue = {
                        number: num,
                        markerKey: job.key,
                        normalizedTitle: job.normalizedTitle,
                        state: 'OPEN',
                        visibleInList,
                        titleEditedByHuman: false,
                        itemAdded: false,
                        boardStatus: 'none',
                        humanTriageMoved: false,
                        humanTriageAfterPlacing: false,
                    };
                    out.push({
                        action: `githubCreate(${job.key}->#${num},visible=${visibleInList})`,
                        next: {
                            ...s,
                            issues: [...s.issues, created],
                            jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'file_created_on_gh' } : x),
                            createCallsByKey: {
                                ...s.createCallsByKey,
                                [job.key]: (s.createCallsByKey[job.key] ?? 0) + 1,
                            },
                            createCallsByNormTitle: {
                                ...s.createCallsByNormTitle,
                                [job.normalizedTitle]: (s.createCallsByNormTitle[job.normalizedTitle] ?? 0) + 1,
                            },
                        },
                    });
                }
            }

            if (job.pc === 'file_created_on_gh') {
                const gh = s.issues.find(t => t.markerKey === job.key)!;
                // Crash AFTER GitHub created the issue, BEFORE `UPDATE stage='created'` (lost response).
                out.push({
                    action: `crashAfterGitHubCreate(${job.key})`,
                    next: {
                        ...s,
                        jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'idle' } : x),
                    },
                });
                // Normal commit: `UPDATE jobs SET stage='created'|'closed', issue=?, number=?`
                out.push({
                    action: `recordCreateReceipt(${job.key}->#${gh.number})`,
                    next: {
                        ...s,
                        jobs: s.jobs.map((x, idx) => idx === i
                            ? { ...x, stage: gh.state === 'OPEN' ? 'created' : 'closed', issueNumber: gh.number, pc: 'idle' }
                            : x),
                    },
                });
            }

            // --- `place()` phase (`runtime.ts:110-125`) ---
            if (job.pc === 'idle' && (job.stage === 'created' || job.stage === 'placing') && job.issueNumber !== null) {
                const ghIdx = s.issues.findIndex(t => t.number === job.issueNumber);
                const gh = s.issues[ghIdx];
                if (gh && gh.state === 'OPEN') {
                    // Step 1 of `place`: `item = job.item ?? tracker.add(board, issue)` (idempotent on GitHub)
                    if (!job.itemAdded) {
                        out.push({
                            action: `trackerAdd(${job.key},#${gh.number})`,
                            next: {
                                ...s,
                                issues: s.issues.map((t, idx) => idx === ghIdx
                                    ? { ...t, itemAdded: true, boardStatus: t.itemAdded ? t.boardStatus : 'todo' }
                                    : t),
                                jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'place_added' } : x),
                            },
                        });
                    } else {
                        // Already have `job.item`: read `current = tracker.status(...)` directly.
                        out.push({
                            action: `resumePlaceReadStatus(${job.key},#${gh.number})`,
                            next: {
                                ...s,
                                jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'place_added' } : x),
                            },
                        });
                    }
                }
            }

            if (job.pc === 'place_added' && job.issueNumber !== null) {
                const gh = s.issues.find(t => t.number === job.issueNumber)!;
                // Crash after `tracker.add()`, before `UPDATE stage='placing'`.
                out.push({
                    action: `crashAfterTrackerAdd(${job.key})`,
                    next: {
                        ...s,
                        jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'idle' } : x),
                    },
                });
                if (gh.boardStatus === 'backlog') {
                    // Already Backlog -> skip `setBacklog()`, mark `stage='backlog'`.
                    out.push({
                        action: `confirmAlreadyBacklog(${job.key})`,
                        next: {
                            ...s,
                            jobs: s.jobs.map((x, idx) => idx === i
                                ? { ...x, stage: 'backlog', itemAdded: true, pc: 'idle' }
                                : x),
                        },
                    });
                } else if (job.stage === 'placing' && gh.boardStatus !== job.initialStatus) {
                    // Status changed during recovery -> halt for manual check (no mutation, reset pc to idle).
                    out.push({
                        action: `haltStatusChanged(${job.key},initial=${job.initialStatus},current=${gh.boardStatus})`,
                        next: {
                            ...s,
                            jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'idle' } : x),
                        },
                    });
                } else {
                    // `UPDATE jobs SET stage='placing', item=?, initial=?`
                    out.push({
                        action: `markPlacing(${job.key},initial=${gh.boardStatus})`,
                        next: {
                            ...s,
                            jobs: s.jobs.map((x, idx) => idx === i
                                ? { ...x, stage: 'placing', itemAdded: true, initialStatus: gh.boardStatus, pc: 'place_marked' }
                                : x),
                        },
                    });
                }
            }

            if (job.pc === 'place_marked' && job.issueNumber !== null) {
                const ghIdx = s.issues.findIndex(t => t.number === job.issueNumber);
                const gh = s.issues[ghIdx];
                // Crash BEFORE `tracker.setBacklog()` executes on GitHub.
                out.push({
                    action: `crashBeforeSetBacklog(${job.key})`,
                    next: {
                        ...s,
                        jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'idle' } : x),
                    },
                });
                // Execute `tracker.setBacklog(board, item)` on GitHub.
                out.push({
                    action: `trackerSetBacklog(${job.key},#${gh.number})`,
                    next: {
                        ...s,
                        issues: s.issues.map((t, idx) => idx === ghIdx ? { ...t, boardStatus: 'backlog' } : t),
                        jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'place_set_backlog' } : x),
                        humanTriageOverwritten: s.humanTriageOverwritten || gh.humanTriageMoved,
                        humanTriageAfterPlacingOverwritten: s.humanTriageAfterPlacingOverwritten || gh.humanTriageAfterPlacing,
                    },
                });
            }

            if (job.pc === 'place_set_backlog' && job.issueNumber !== null) {
                const gh = s.issues.find(t => t.number === job.issueNumber)!;
                // Crash AFTER `tracker.setBacklog()` (timeout / lost response) BEFORE `UPDATE stage='backlog'`.
                out.push({
                    action: `crashAfterSetBacklog(${job.key})`,
                    next: {
                        ...s,
                        jobs: s.jobs.map((x, idx) => idx === i ? { ...x, pc: 'idle' } : x),
                    },
                });
                // Readback passes -> `UPDATE jobs SET stage='backlog'`.
                if (gh.boardStatus === 'backlog') {
                    out.push({
                        action: `commitBacklog(${job.key})`,
                        next: {
                            ...s,
                            jobs: s.jobs.map((x, idx) => idx === i ? { ...x, stage: 'backlog', pc: 'idle' } : x),
                        },
                    });
                }
            }
        }

        // --- External GitHub / Maintainer environment transitions (only when workers are idle between retries, or during crashes) ---
        for (let g = 0; g < s.issues.length; g++) {
            const gh = s.issues[g];
            // Delayed receipt becomes visible in `tracker.list()`.
            if (!gh.visibleInList) {
                out.push({
                    action: `githubReceiptVisible(#${gh.number})`,
                    next: {
                        ...s,
                        issues: s.issues.map((t, idx) => idx === g ? { ...t, visibleInList: true } : t),
                    },
                });
            }
            if (mode === 'single') {
                // Maintainer edits issue title (marker still identifies it!).
                if (!gh.titleEditedByHuman && gh.markerKey !== 'human') {
                    out.push({
                        action: `maintainerEditTitle(#${gh.number})`,
                        next: {
                            ...s,
                            issues: s.issues.map((t, idx) => idx === g ? { ...t, titleEditedByHuman: true } : t),
                        },
                    });
                }
                // Maintainer closes issue before placement completes.
                if (gh.state === 'OPEN' && s.jobs.every(j => j.pc === 'idle')) {
                    out.push({
                        action: `maintainerCloseIssue(#${gh.number})`,
                        next: {
                            ...s,
                            issues: s.issues.map((t, idx) => idx === g ? { ...t, state: 'CLOSED' } : t),
                        },
                    });
                }
                // Maintainer triages project item to `in-progress` while worker is idle (between crash & recovery).
                if (gh.itemAdded && gh.boardStatus !== 'in-progress' && s.jobs.every(j => j.pc === 'idle')) {
                    const jobAlreadyPlacing = s.jobs.some(
                        j => j.issueNumber === gh.number && (j.stage === 'placing' || j.stage === 'backlog') && j.initialStatus !== 'in-progress',
                    );
                    out.push({
                        action: `maintainerMoveToInProgress(#${gh.number})`,
                        next: {
                            ...s,
                            issues: s.issues.map((t, idx) => idx === g
                                ? {
                                    ...t,
                                    boardStatus: 'in-progress',
                                    humanTriageMoved: true,
                                    humanTriageAfterPlacing: t.humanTriageAfterPlacing || jobAlreadyPlacing,
                                }
                                : t),
                        },
                    });
                }
            }
        }

        return out;
    }

    const invariants: Invariant<FilingModelState>[] = [
        {
            name: 'NeverDoubleFileByKey',
            check: s => {
                for (const [key, count] of Object.entries(s.createCallsByKey)) {
                    if (count > 1) return `Job key '${key}' invoked createIssue ${count} times`;
                }
                const byKey = new Map<string, number>();
                for (const gh of s.issues) {
                    if (gh.markerKey === 'human') continue;
                    const n = (byKey.get(gh.markerKey) ?? 0) + 1;
                    byKey.set(gh.markerKey, n);
                    if (n > 1) return `GitHub holds ${n} issues with marker '${gh.markerKey}'`;
                }
                return null;
            },
        },
        {
            name: 'NeverDoubleFileByNormalizedTitle',
            check: s => {
                for (const [norm, count] of Object.entries(s.createCallsByNormTitle)) {
                    if (count > 1) return `Normalized title '${norm}' created ${count} issues`;
                }
                const byNorm = new Map<string, number>();
                for (const gh of s.issues) {
                    const n = (byNorm.get(gh.normalizedTitle) ?? 0) + 1;
                    byNorm.set(gh.normalizedTitle, n);
                    if (n > 1) return `GitHub holds ${n} issues for normalized title '${gh.normalizedTitle}'`;
                }
                return null;
            },
        },
        {
            name: checkPrePlacingTriageWindow ? 'NeverOverwriteHumanTriage(includingPrePlacing)' : 'NeverOverwriteHumanTriageAfterPlacing',
            check: s => (checkPrePlacingTriageWindow ? s.humanTriageOverwritten : s.humanTriageAfterPlacingOverwritten)
                ? 'Recovery called setBacklog after maintainer moved project item to in-progress'
                : null,
        },
        {
            name: 'NeverFileWhenPublicFilingDisabled',
            check: s => (!s.canFile && s.issues.some(i => i.markerKey !== 'human'))
                ? 'Created a GitHub issue while canFile=false'
                : null,
        },
        {
            name: 'BacklogStageHasConfirmedIssueAndItem',
            check: s => {
                for (const j of s.jobs) {
                    if (j.stage === 'backlog') {
                        if (j.issueNumber === null || !j.itemAdded) {
                            return `Job '${j.key}' reached backlog without confirmed issue/item`;
                        }
                        const gh = s.issues.find(t => t.number === j.issueNumber);
                        if (!gh || !gh.itemAdded) {
                            return `Job '${j.key}' references missing GitHub issue/item #${j.issueNumber}`;
                        }
                    }
                }
                return null;
            },
        },
    ];

    const witnesses: Witness<FilingModelState>[] = mode === 'single'
        ? [
            { name: 'reachesBacklog', predicate: s => s.jobs.some(j => j.stage === 'backlog') },
            { name: 'reconcilesDelayedReceiptAfterTitleEdit', predicate: s => s.jobs.some(j => j.stage === 'created') && s.issues.some(i => i.titleEditedByHuman) },
            { name: 'preservesHumanTriageAfterCrash', predicate: s => s.jobs.some(j => j.stage === 'placing' && j.pc === 'idle') && s.issues.some(i => i.humanTriageMoved && i.boardStatus === 'in-progress') },
            { name: 'reachesPublicReviewWithoutFiling', predicate: s => s.jobs.some(j => j.stage === 'public-review') && s.issues.length === 0 },
            { name: 'reachesDuplicateOnHumanIssue', predicate: s => s.jobs.some(j => j.stage === 'duplicate') },
            { name: 'reconcilesClosedIssueWithoutPlacing', predicate: s => s.jobs.some(j => j.stage === 'closed') },
        ]
        : [
            { name: 'reachesBacklogWithoutDoubleFiling', predicate: s => s.jobs.some(j => j.stage === 'backlog') && s.issues.length === 1 },
        ];

    return exploreBFS({
        model: `IssueFiling(${mode}${dedupeNormalizedJobs ? '' : ',pre-fix-nocase-dedupe'}${checkPrePlacingTriageWindow ? ',pre-placing-triage-window' : ''})`,
        initialStates,
        encode,
        transitions,
        invariants,
        witnesses,
    });
}

// ============================================================================
// 4. Coupled End-to-End Blue Finch Protocol Model (budget + scheduler + runtime)
// ============================================================================

export type CoupledVisit = {
    id: number;
    actor: 0 | 1;
    shiftState: 'active' | 'completed' | 'interrupted' | 'uncertain' | 'checked';
    attempted: boolean;
    writeDispatched: boolean;
    lease: number | null;
    reviewed: boolean;
};

export type CoupledState = {
    day: number; // 0 | 1 (Vienna midnight rollover)
    clock: number; // 0 | 1 | 2
    pilotExhausted: boolean;
    dayPaused: [boolean, boolean];
    // Cost entries: [day, reserved, actual | null, liveHandle]
    costs: { id: number; day: number; reserved: number; actual: number | null; live: boolean }[];
    visits: CoupledVisit[];
    jobStage: 'none' | 'ready' | 'creating' | 'created' | 'placing' | 'backlog';
    ghIssueCreatedCount: number;
    ghIssueVisible: boolean;
    ghBoardStatus: BoardStatus;
};

export function checkCoupledBlueFinchModel(): CheckResult<CoupledState> {
    const DAILY_CAP = 5_000_000;
    const PILOT_CAP = 5_000_000;
    const CALL_RESERVE = 2_500_000; // $2.50 per call -> at most 2 calls across $5 pilot
    const CALL_ACTUAL = 1_500_000; // $1.50 settled -> frees $1.00 when settled

    const initial: CoupledState = {
        day: 0,
        clock: 0,
        pilotExhausted: false,
        dayPaused: [false, false],
        costs: [],
        visits: [],
        jobStage: 'none',
        ghIssueCreatedCount: 0,
        ghIssueVisible: false,
        ghBoardStatus: 'none',
    };

    function totals(s: CoupledState) {
        let dayTotal = 0;
        let pilotTotal = 0;
        for (const c of s.costs) {
            const v = c.actual === null ? c.reserved : c.actual;
            pilotTotal += v;
            if (c.day === s.day) dayTotal += v;
        }
        const remaining = Math.max(0, Math.min(PILOT_CAP - pilotTotal, DAILY_CAP - dayTotal));
        const paused = s.pilotExhausted || pilotTotal >= PILOT_CAP || dayTotal >= DAILY_CAP || s.dayPaused[s.day];
        return { dayTotal, pilotTotal, remaining, paused };
    }

    function encode(s: CoupledState): string {
        const c = s.costs.map(x => `${x.id}@${x.day}:${x.actual ?? 'H'}:${x.live ? 1 : 0}`).join(',');
        const v = s.visits.map(x => `${x.id}:a${x.actor}:${x.shiftState[0]}${x.shiftState[1]}:${x.attempted ? 1 : 0}${x.writeDispatched ? 1 : 0}:l${x.lease ?? '-'}:r${x.reviewed ? 1 : 0}`).join(',');
        return `d${s.day}t${s.clock}|e${s.pilotExhausted ? 1 : 0}p${s.dayPaused[0] ? 1 : 0}${s.dayPaused[1] ? 1 : 0}|C[${c}]|V[${v}]|J:${s.jobStage}:${s.ghIssueCreatedCount}:${s.ghIssueVisible ? 1 : 0}:${s.ghBoardStatus}`;
    }

    function transitions(s: CoupledState): Step<CoupledState>[] {
        const out: Step<CoupledState>[] = [];
        const b = totals(s);

        // 1. Claim a visit lease (up to 2 concurrent visits, 1 per actor) when budget not paused.
        // Lossless actor-symmetry reduction: claim actor 0 before actor 1.
        const activeCount = s.visits.filter(v => v.shiftState === 'active').length;
        if (!b.paused && activeCount < 2 && s.visits.length < 2) {
            const maxUsed = s.visits.reduce((m, v) => Math.max(m, v.actor), -1);
            const actorsToTry: (0 | 1)[] = maxUsed < 0 ? [0] : [0, 1];
            for (const actor of actorsToTry) {
                if (s.visits.some(v => v.actor === actor && (v.shiftState === 'active' || v.shiftState === 'uncertain'))) {
                    continue;
                }
                const visit: CoupledVisit = {
                    id: s.visits.length + 1,
                    actor,
                    shiftState: 'active',
                    attempted: false,
                    writeDispatched: false,
                    lease: s.clock + 1,
                    reviewed: false,
                };
                out.push({
                    action: `claimVisit(actor=${actor})->v#${visit.id}`,
                    next: { ...s, visits: [...s.visits, visit] },
                });
            }
        }

        // 2. Active visit actions: reserve model call, atomic beforeWrite, complete visit.
        for (let i = 0; i < s.visits.length; i++) {
            const v = s.visits[i];
            if (v.shiftState !== 'active') continue;

            // 2a. Reserve budget for actor model call (exact float round-trip check).
            if (s.costs.length < 3) {
                const roundedRem = Math.round((b.remaining / 1e6) * 1e6);
                if (!b.paused && CALL_RESERVE <= roundedRem) {
                    const id = s.costs.length + 1;
                    out.push({
                        action: `visitReserve(v#${v.id})->c#${id}`,
                        next: {
                            ...s,
                            costs: [...s.costs, { id, day: s.day, reserved: CALL_RESERVE, actual: null, live: true }],
                        },
                    });
                } else if (CALL_RESERVE > Math.round(((PILOT_CAP / 1e6) - (b.pilotTotal / 1e6)) * 1e6) && !s.pilotExhausted) {
                    out.push({
                        action: `visitReserveExhaust(v#${v.id})`,
                        next: { ...s, pilotExhausted: true },
                    });
                }
            }

            // 2b. Atomic `beforeWrite` (`state='active' AND lease > clock`).
            if (!v.attempted && v.lease !== null && v.lease > s.clock) {
                out.push({
                    action: `visitWrite(v#${v.id})`,
                    next: {
                        ...s,
                        visits: s.visits.map((x, idx) => idx === i ? { ...x, attempted: true, writeDispatched: true } : x),
                    },
                });
            }

            // 2c. Complete visit cleanly (closes lease; evidence waits for observer review).
            out.push({
                action: `visitComplete(v#${v.id})`,
                next: {
                    ...s,
                    visits: s.visits.map((x, idx) => idx === i ? { ...x, shiftState: 'completed', lease: null } : x),
                },
            });
        }

        // 3. Budget settle / reject / crash for live reservations.
        for (let i = 0; i < s.costs.length; i++) {
            const c = s.costs[i];
            if (!c.live || c.actual !== null) continue;
            out.push({
                action: `settle(c#${c.id})`,
                next: { ...s, costs: s.costs.map((x, idx) => idx === i ? { ...x, actual: CALL_ACTUAL, live: false } : x) },
            });
            out.push({
                action: `reject429(c#${c.id})`,
                next: { ...s, costs: s.costs.map((x, idx) => idx === i ? { ...x, actual: 0, live: false } : x) },
            });
        }
        if (s.costs.some(c => c.live)) {
            out.push({
                action: 'crashDropHandles',
                next: { ...s, costs: s.costs.map(c => ({ ...c, live: false })) },
            });
        }

        // 4. Tick lease expiry reclaim (`lease <= clock`).
        if (s.visits.some(v => v.shiftState === 'active' && v.lease !== null && v.lease <= s.clock)) {
            out.push({
                action: `tickReclaim(t=${s.clock})`,
                next: {
                    ...s,
                    visits: s.visits.map(v => (v.shiftState === 'active' && v.lease !== null && v.lease <= s.clock)
                        ? { ...v, shiftState: v.attempted ? 'uncertain' : 'interrupted', lease: null }
                        : v),
                },
            });
        }

        // 5. Release uncertain hold.
        for (let i = 0; i < s.visits.length; i++) {
            if (s.visits[i].shiftState === 'uncertain') {
                out.push({
                    action: `release(v#${s.visits[i].id})`,
                    next: { ...s, visits: s.visits.map((x, idx) => idx === i ? { ...x, shiftState: 'checked' } : x) },
                });
            }
        }

        // 6. Observer reviews a completed visit (reserves Astra budget if fits) -> queues filing job `'ready'`.
        for (let i = 0; i < s.visits.length; i++) {
            const v = s.visits[i];
            if (v.shiftState === 'completed' && !v.reviewed && !b.paused && s.costs.length < 3) {
                const roundedRem = Math.round((b.remaining / 1e6) * 1e6);
                if (CALL_RESERVE <= roundedRem) {
                    const id = s.costs.length + 1;
                    out.push({
                        action: `observerReview(v#${v.id})->c#${id}`,
                        next: {
                            ...s,
                            costs: [...s.costs, { id, day: s.day, reserved: CALL_RESERVE, actual: null, live: true }],
                            visits: s.visits.map((x, idx) => idx === i ? { ...x, reviewed: true } : x),
                            jobStage: s.jobStage === 'none' ? 'ready' : s.jobStage,
                        },
                    });
                }
            }
        }

        // 7. GitHub issue filing (`ready -> creating -> created -> placing -> backlog`) with crash/delay.
        if (s.jobStage === 'ready') {
            // Claim `creating` and either crash before POST, POST with delayed receipt, or POST & record receipt.
            out.push({
                action: 'fileCrashBeforePost',
                next: { ...s, jobStage: 'creating' },
            });
            out.push({
                action: 'filePostDelayedCrash',
                next: { ...s, jobStage: 'creating', ghIssueCreatedCount: s.ghIssueCreatedCount + 1, ghIssueVisible: false },
            });
            out.push({
                action: 'filePostAndRecord',
                next: { ...s, jobStage: 'created', ghIssueCreatedCount: s.ghIssueCreatedCount + 1, ghIssueVisible: true },
            });
        } else if (s.jobStage === 'creating') {
            if (s.ghIssueCreatedCount > 0 && !s.ghIssueVisible) {
                out.push({
                    action: 'ghReceiptArrives',
                    next: { ...s, ghIssueVisible: true },
                });
            }
            if (s.ghIssueCreatedCount > 0 && s.ghIssueVisible) {
                out.push({
                    action: 'fileReconcileReceipt',
                    next: { ...s, jobStage: 'created' },
                });
            }
        } else if (s.jobStage === 'created') {
            out.push({
                action: 'placeMarkPlacing',
                next: { ...s, jobStage: 'placing', ghBoardStatus: s.ghBoardStatus === 'none' ? 'todo' : s.ghBoardStatus },
            });
        } else if (s.jobStage === 'placing') {
            out.push({
                action: 'placeSetBacklogAndCommit',
                next: { ...s, jobStage: 'backlog', ghBoardStatus: 'backlog' },
            });
        }

        // 8. Clock tick & Vienna midnight rollover.
        if (s.clock < 1) {
            out.push({ action: `tickClock(${s.clock}->${s.clock + 1})`, next: { ...s, clock: s.clock + 1 } });
        }
        if (s.day === 0) {
            out.push({ action: 'viennaMidnight(d0->d1)', next: { ...s, day: 1 } });
        }

        return out;
    }

    const invariants: Invariant<CoupledState>[] = [
        {
            name: 'NeverDoubleFileIssue',
            check: s => s.ghIssueCreatedCount > 1
                ? `Created ${s.ghIssueCreatedCount} GitHub issues for one finding`
                : null,
        },
        {
            name: 'NeverExceedDailyOrPilotCap',
            check: s => {
                let d0 = 0;
                let d1 = 0;
                for (const c of s.costs) {
                    const v = c.actual === null ? c.reserved : c.actual;
                    if (c.day === 0) d0 += v;
                    else d1 += v;
                }
                if (d0 > DAILY_CAP) return `Day 0 spend+held ${d0} > ${DAILY_CAP}`;
                if (d1 > DAILY_CAP) return `Day 1 spend+held ${d1} > ${DAILY_CAP}`;
                if (d0 + d1 > PILOT_CAP) return `Pilot spend+held ${d0 + d1} > ${PILOT_CAP}`;
                return null;
            },
        },
        {
            name: 'NeverLoseReservationAcrossCrashOrMidnight',
            check: s => {
                for (const c of s.costs) {
                    if (c.actual === null && c.reserved !== CALL_RESERVE) {
                        return `Held reservation #${c.id} corrupted`;
                    }
                }
                const expectedPilot = s.costs.reduce((sum, c) => sum + (c.actual === null ? c.reserved : c.actual), 0);
                if (totals(s).pilotTotal !== expectedPilot) {
                    return `Pilot ledger total ${totals(s).pilotTotal} != expected ${expectedPilot}`;
                }
                return null;
            },
        },
        {
            name: 'MaxTwoLeasesAndUncertainWriteHeld',
            check: s => {
                if (s.visits.filter(v => v.shiftState === 'active').length > 2) return 'More than 2 active leases';
                for (const v of s.visits) {
                    if (v.writeDispatched && v.shiftState === 'interrupted') {
                        return `Visit #${v.id} dispatched write but closed as interrupted`;
                    }
                }
                return null;
            },
        },
    ];

    const witnesses: Witness<CoupledState>[] = [
        { name: 'fullPipelineReachesBacklogAfterMidnight', predicate: s => s.day === 1 && s.jobStage === 'backlog' && s.ghIssueCreatedCount === 1 },
        { name: 'crashedReservationAndUncertainHoldCoexist', predicate: s => s.costs.some(c => !c.live && c.actual === null) && s.visits.some(v => v.shiftState === 'uncertain') },
    ];

    return exploreBFS({
        model: 'CoupledBlueFinch',
        initialStates: [initial],
        encode,
        transitions,
        invariants,
        witnesses,
    });
}

// ============================================================================
// 5. Microdollar / IEEE-754 USD Float Round-Trip Check (`budget.ts:96,99`)
// ============================================================================

export function verifyFloatRoundTripBounds() {
    // Verify `Math.round((k / 1e6) * 1e6) === k` for every integer microdollar in [0, 5_000_000]
    // (the full range of `state.remaining` in `budget.ts:79,96`).
    let checkedRemaining = 0;
    for (let k = 0; k <= 5_000_000; k++) {
        checkedRemaining++;
        if (Math.round((k / 1e6) * 1e6) !== k) {
            return { ok: false, checkedRemaining, checkedPilotDiffs: 0, failure: `remaining mismatch at k=${k}` };
        }
    }
    // Verify `Math.round(((ceiling / 1e6) - (spent / 1e6) - (held / 1e6)) * 1e6) === ceiling - spent - held`
    // Include both sides of the weekly and company ceiling boundaries.
    const samples = [
        0, 1, 2, 3, 7, 10, 100, 1_000, 10_000, 100_000, 290_000, 300_000,
        672_320, 1_500_000, 2_163_840, 2_836_160, 4_327_680, 4_999_999, 5_000_000,
        10_000_000, 17_345_679, 29_999_999, 34_999_999, 35_000_000, 35_000_001,
        39_999_999, 40_000_000, 44_999_999, 45_000_000, 45_000_001,
    ];
    let checkedPilotDiffs = 0;
    for (const days of Object.values(pilotDays)) {
        const ceiling = days * 5_000_000;
        for (const spent of samples) {
            for (const held of samples) {
                if (spent + held > ceiling + 5_000_000) continue;
                checkedPilotDiffs++;
                const got = Math.round(((ceiling / 1e6) - (spent / 1e6) - (held / 1e6)) * 1e6);
                const expected = ceiling - spent - held;
                if (got !== expected) {
                    return {
                        ok: false,
                        checkedRemaining,
                        checkedPilotDiffs,
                        failure: `pilot diff mismatch at ceiling=${ceiling}, spent=${spent}, held=${held}: got=${got}, expected=${expected}`,
                    };
                }
            }
        }
    }
    return { ok: true, checkedRemaining, checkedPilotDiffs, failure: null };
}

export function runAllFormalChecks() {
    const budget = checkBudgetLedgerModel({ modelName: 'BudgetLedger(daily-and-pilot)' });
    const budgetWeekly = checkPilotCeiling(2);
    const budgetCompany = checkPilotCeiling(3);
    const scheduler = checkLeaseSchedulerModel({ atomicBeforeWrite: true });
    const delivery = checkLeaseSchedulerModel({ companyDelivery: true });
    const filingSingle = checkIssueFilingModel({ mode: 'single', dedupeNormalizedJobs: true });
    const filingMulti = checkIssueFilingModel({ mode: 'multi', dedupeNormalizedJobs: true });
    const coupled = checkCoupledBlueFinchModel();
    const floatRoundTrip = verifyFloatRoundTripBounds();

    // Documented counterexamples discovered by the formal model checker:
    const preFixSchedulerCounterexample = checkLeaseSchedulerModel({ atomicBeforeWrite: false });
    const preFixFilingCounterexample = checkIssueFilingModel({ mode: 'multi', dedupeNormalizedJobs: false });
    const prePlacingTriageWindow = checkIssueFilingModel({
        mode: 'single',
        dedupeNormalizedJobs: true,
        checkPrePlacingTriageWindow: true,
    });

    return {
        verified: [budget, budgetWeekly, budgetCompany, scheduler, delivery, filingSingle, filingMulti, coupled],
        floatRoundTrip,
        documentedCounterexamples: [
            preFixSchedulerCounterexample,
            preFixFilingCounterexample,
            prePlacingTriageWindow,
        ],
    };
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const { verified, floatRoundTrip, documentedCounterexamples } = runAllFormalChecks();
    let failed = false;
    console.log('=== Blue Finch Formal Model Checker (Exhaustive BFS) ===');
    for (const r of verified) {
        const witnessesOk = Object.values(r.witnessesReached).every(Boolean);
        const status = r.ok && witnessesOk ? 'PASS' : 'FAIL';
        if (status !== 'PASS') failed = true;
        console.log(
            `[${status}] ${r.model}: states=${r.statesExplored}, transitions=${r.transitionsEvaluated}, ` +
            `maxDepth=${r.maxDepth}, invariants=${r.invariantsChecked.length}, ` +
            `witnesses=${Object.values(r.witnessesReached).filter(Boolean).length}/${Object.keys(r.witnessesReached).length}`,
        );
        if (r.counterexample) {
            console.error(`  COUNTEREXAMPLE (${r.counterexample.invariant}): ${r.counterexample.reason}`);
            for (const step of r.counterexample.trace) console.error(`    -> ${step.action}`);
        }
        if (!witnessesOk) {
            console.error('  UNREACHED WITNESSES:', Object.entries(r.witnessesReached).filter(([, ok]) => !ok).map(([k]) => k));
        }
    }
    console.log(
        `[${floatRoundTrip.ok ? 'PASS' : 'FAIL'}] FloatRoundTrip(budget.ts:96,99): ` +
        `remainingChecked=${floatRoundTrip.checkedRemaining}, pilotDiffsChecked=${floatRoundTrip.checkedPilotDiffs}`,
    );
    if (!floatRoundTrip.ok) {
        failed = true;
        console.error(`  FAILURE: ${floatRoundTrip.failure}`);
    }
    console.log('\n=== Counterexamples Discovered by Model Checker ===');
    for (const r of documentedCounterexamples) {
        if (r.counterexample) {
            console.log(`[FOUND] ${r.model}: violated ${r.counterexample.invariant} in ${r.counterexample.trace.length - 1} steps (${r.statesExplored} states explored)`);
            console.log(`  Reason: ${r.counterexample.reason}`);
            for (const step of r.counterexample.trace) console.log(`    -> ${step.action}`);
        } else {
            console.log(`[NONE] ${r.model}: no counterexample found`);
        }
    }
    if (failed) process.exitCode = 1;
}
