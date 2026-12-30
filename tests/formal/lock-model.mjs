/**
 * Bounded BFS model of the canonical wp-mem lease lock protocol
 * implemented by includes/locks.php.
 *
 * Actors share one option row. Transitions cover acquire, reentrant acquire,
 * renew, guarded write (renew immediately before the write), release of current
 * and older handles, stale release after a lost hold, crash, clock ticks / TTL
 * expiry, and injection of malformed option rows.
 */

const DEFAULT_BOUNDS = {
    actors: 2,
    maxClock: 4,
    ttl: 2,
    maxDepth: 2,
    maxStates: 20000,
};

function cloneState(state) {
    return {
        now: state.now,
        row: state.row ? { ...state.row } : null,
        writes: state.writes,
        lastWriter: state.lastWriter,
        actors: state.actors.map((actor) => ({
            ...actor,
            handles: [...(actor.handles || [])],
        })),
    };
}

function ownerId(state) {
    if (!state.row || state.row.kind !== 'canonical') {
        return -1;
    }
    const holder = state.actors.find(
        (actor) =>
            (actor.token && actor.token === state.row.token) ||
            (actor.hold && state.row.hold && actor.hold === state.row.hold),
    );
    return holder ? holder.id : -2;
}

function canonicalKey(state) {
    const row = state.row
        ? `${state.row.kind}:${state.row.expires}:${ownerId(state)}:${state.row.hold || ''}`
        : 'none';
    const actors = state.actors
        .map(
            (actor) =>
                `${actor.id}:${actor.phase}:${actor.depth}:${actor.crashed ? 1 : 0}:${actor.token || ''}:${actor.hold || ''}:${(actor.handles || []).join(',')}:${actor.staleHold || ''}`,
        )
        .join('|');
    return `${state.now}#${row}#${actors}#${Math.min(state.writes, 3)}#${state.lastWriter}`;
}

function parseRow(row, now) {
    if (!row) {
        return { present: false, reclaimable: true, ownedBy: null };
    }
    if (row.kind !== 'canonical' || row.expires <= 0) {
        return { present: true, reclaimable: true, ownedBy: null };
    }
    return {
        present: true,
        reclaimable: row.expires < now,
        ownedBy: row.token,
        hold: row.hold || '',
    };
}

function liveHolder(state) {
    const parsed = parseRow(state.row, state.now);
    if (!parsed.present || parsed.reclaimable) {
        return null;
    }
    return state.actors.find((actor) => !actor.crashed && actor.token && actor.token === parsed.ownedBy) || null;
}

function initialState(bounds) {
    return {
        now: 0,
        row: null,
        writes: 0,
        lastWriter: -1,
        actors: Array.from({ length: bounds.actors }, (_, id) => ({
            id,
            phase: 'idle',
            token: '',
            hold: '',
            handles: [],
            staleHold: '',
            depth: 0,
            crashed: false,
        })),
    };
}

function checkSafety(state) {
    const parsed = parseRow(state.row, state.now);
    const holders = state.actors.filter(
        (actor) =>
            !actor.crashed &&
            actor.depth > 0 &&
            parsed.present &&
            !parsed.reclaimable &&
            (parsed.ownedBy === actor.token || (actor.hold && parsed.hold === actor.hold)),
    );

    if (holders.length > 1) {
        return {
            invariant: 'MutualExclusion',
            detail: `Actors ${holders.map((actor) => actor.id).join(',')} both hold the lock.`,
        };
    }

    for (const actor of holders) {
        if (!parsed.present || parsed.reclaimable || (parsed.ownedBy !== actor.token && parsed.hold !== actor.hold)) {
            return {
                invariant: 'HolderOwnsRow',
                detail: `Actor ${actor.id} depth=${actor.depth} does not own the live row.`,
            };
        }
        if (actor.depth > 2) {
            return {
                invariant: 'ReentrantDepthSafety',
                detail: `Actor ${actor.id} exceeded modeled reentrant depth.`,
            };
        }
    }

    const writers = state.actors.filter((actor) => actor.phase === 'writing');
    if (writers.length > 1) {
        return {
            invariant: 'GuardedWriteExclusion',
            detail: 'Two actors entered the guarded write after renew.',
        };
    }
    if (writers.length === 1) {
        const writer = writers[0];
        if (writer.crashed || writer.depth < 1 || parsed.ownedBy !== writer.token || parsed.reclaimable) {
            return {
                invariant: 'GuardedWriteRequiresRenew',
                detail: `Actor ${writer.id} wrote without a live renewed lease.`,
            };
        }
    }

    for (const actor of state.actors) {
        if (actor.depth === 0 && actor.phase !== 'idle' && actor.phase !== 'writing') {
            return {
                invariant: 'ReentrantDepthSafety',
                detail: `Actor ${actor.id} has phase ${actor.phase} with depth 0.`,
            };
        }
        if (actor.depth === 0 && (actor.token || actor.hold || (actor.handles || []).length > 0)) {
            return {
                invariant: 'ReentrantDepthSafety',
                detail: `Actor ${actor.id} retained a token after depth reached 0.`,
            };
        }
    }

    return null;
}

function generateTransitions(state, bounds) {
    const nexts = [];
    const parsed = parseRow(state.row, state.now);

    if (state.now < bounds.maxClock) {
        const next = cloneState(state);
        next.now += 1;
        for (const actor of next.actors) {
            if (actor.phase === 'writing') {
                actor.phase = actor.depth > 0 ? 'holding' : 'idle';
            }
        }
        nexts.push({ label: 'Tick', state: next });
    }

    if (!state.row || parsed.reclaimable) {
        const malformed = cloneState(state);
        malformed.row = { kind: 'malformed', expires: 0, token: '', raw: 'corrupt' };
        nexts.push({ label: 'InjectMalformed', state: malformed });

        const zero = cloneState(state);
        zero.row = { kind: 'malformed', expires: 0, token: '0', raw: '0:deadbeef' };
        nexts.push({ label: 'InjectZeroTimestamp', state: zero });
    }

    for (const actor of state.actors) {
        if (actor.crashed) {
            continue;
        }

        if (actor.depth === 0 && (!parsed.present || parsed.reclaimable)) {
            const next = cloneState(state);
            const token = `a${actor.id}t${state.now}`;
            const hold = `a${actor.id}h${state.now}`;
            next.row = {
                kind: 'canonical',
                expires: state.now + bounds.ttl,
                token,
                hold,
                raw: `${state.now + bounds.ttl}:${token}`,
            };
            next.actors[actor.id].phase = 'holding';
            next.actors[actor.id].token = token;
            next.actors[actor.id].hold = hold;
            next.actors[actor.id].handles = [token];
            next.actors[actor.id].depth = 1;
            for (const other of next.actors) {
                if (other.id !== actor.id && other.token && other.token !== token) {
                    other.staleHold = other.hold || other.staleHold;
                    other.depth = 0;
                    other.token = '';
                    other.hold = '';
                    other.handles = [];
                    other.phase = 'idle';
                }
            }
            nexts.push({ label: `Acquire(${actor.id})`, state: next });
        }

        if (actor.depth > 0 && actor.depth < bounds.maxDepth && parsed.ownedBy === actor.token && !parsed.reclaimable) {
            const next = cloneState(state);
            next.actors[actor.id].depth += 1;
            next.actors[actor.id].phase = 'holding';
            nexts.push({ label: `ReentrantAcquire(${actor.id})`, state: next });
        }

        if (actor.depth > 0 && parsed.ownedBy === actor.token && !parsed.reclaimable) {
            const next = cloneState(state);
            const token = `a${actor.id}r${state.now}${actor.depth}`;
            next.row = {
                kind: 'canonical',
                expires: state.now + bounds.ttl,
                token,
                hold: actor.hold,
                raw: `${state.now + bounds.ttl}:${token}`,
            };
            next.actors[actor.id].token = token;
            next.actors[actor.id].handles = [actor.handles[0] || actor.token, token];
            next.actors[actor.id].phase = 'holding';
            nexts.push({ label: `Renew(${actor.id})`, state: next });
        }

        if (
            actor.depth > 0 &&
            parsed.ownedBy === actor.token &&
            !parsed.reclaimable &&
            actor.phase !== 'writing' &&
            state.writes < 3
        ) {
            const next = cloneState(state);
            const token = `a${actor.id}w${state.now}`;
            next.row = {
                kind: 'canonical',
                expires: state.now + bounds.ttl,
                token,
                hold: actor.hold,
                raw: `${state.now + bounds.ttl}:${token}`,
            };
            next.actors[actor.id].token = token;
            next.actors[actor.id].handles = [actor.handles[0] || actor.token, token];
            next.actors[actor.id].phase = 'writing';
            next.writes += 1;
            next.lastWriter = actor.id;
            nexts.push({ label: `GuardedWrite(${actor.id})`, state: next });
        }

        if (actor.depth > 1) {
            const next = cloneState(state);
            next.actors[actor.id].depth -= 1;
            next.actors[actor.id].phase = 'holding';
            nexts.push({ label: `InnerRelease(${actor.id})`, state: next });
        }

        if (actor.depth === 1) {
            const next = cloneState(state);
            if (parsed.ownedBy === actor.token || (actor.hold && parsed.hold === actor.hold)) {
                next.row = null;
            }
            next.actors[actor.id].depth = 0;
            next.actors[actor.id].token = '';
            next.actors[actor.id].hold = '';
            next.actors[actor.id].handles = [];
            next.actors[actor.id].phase = 'idle';
            nexts.push({ label: `Release(${actor.id})`, state: next });
        }

        if (actor.depth === 1 && (actor.handles || []).length > 1) {
            const older = actor.handles[0];
            const next = cloneState(state);
            if (actor.hold && parsed.hold === actor.hold && older !== actor.token) {
                next.row = null;
            }
            next.actors[actor.id].depth = 0;
            next.actors[actor.id].token = '';
            next.actors[actor.id].hold = '';
            next.actors[actor.id].handles = [];
            next.actors[actor.id].phase = 'idle';
            nexts.push({ label: `ReleaseOlderHandle(${actor.id})`, state: next });
        }

        if (actor.staleHold && parsed.present && !parsed.reclaimable && parsed.hold !== actor.staleHold) {
            const next = cloneState(state);
            nexts.push({ label: `StaleRelease(${actor.id})`, state: next });
        }

        if (actor.depth > 0 || actor.phase !== 'idle') {
            const next = cloneState(state);
            next.actors[actor.id].crashed = true;
            next.actors[actor.id].phase = 'idle';
            next.actors[actor.id].depth = 0;
            next.actors[actor.id].token = '';
            next.actors[actor.id].hold = '';
            next.actors[actor.id].handles = [];
            nexts.push({ label: `Crash(${actor.id})`, state: next });
        }
    }

    return nexts;
}

function reconstructTrace(nodes, index) {
    const trace = [];
    let cursor = index;
    while (cursor >= 0) {
        trace.push(nodes[cursor].action);
        cursor = nodes[cursor].parent;
    }
    return trace.reverse();
}

/**
 * Check liveness: every expired or malformed row is reclaimable by some actor.
 *
 * @param {Array<{state: {row: {kind?: string, raw?: string, expires?: number, token?: string, hold?: string}|null, now: number, actors: Array<{id: number, crashed?: boolean, depth: number, token?: string, hold?: string}>}}>} nodes Explored BFS nodes.
 * @returns {{invariant: string, detail: string, stateIdx: number}|null}
 */
function checkLiveness(nodes) {
    for (let i = 0; i < nodes.length; i += 1) {
        const state = nodes[i].state;
        const parsed = parseRow(state.row, state.now);
        if (!state.row || !parsed.reclaimable) {
            continue;
        }
        const idleActor = state.actors.some((actor) => !actor.crashed && actor.depth === 0);
        if (!idleActor) {
            continue;
        }
        const canAcquire = generateTransitions(state, DEFAULT_BOUNDS).some((tr) => tr.label.startsWith('Acquire('));
        if (!canAcquire) {
            return {
                invariant: 'LivenessReclaim',
                detail: `Expired or malformed row ${state.row.raw} could not be acquired.`,
                stateIdx: i,
            };
        }
    }
    return null;
}

/**
 * Exhaustively explore the bounded lock protocol with BFS.
 *
 * @param {Partial<typeof DEFAULT_BOUNDS>} [overrides]
 * @returns {{ok: boolean, statesExplored: number, transitionsExplored: number, violation: {invariant: string, detail: string, trace?: string[]}|null, sawReentrant: boolean, sawMalformedReclaim: boolean, sawExpiryReclaim: boolean, sawOlderHandle: boolean, sawStaleRelease: boolean, holderAfterExplore?: unknown}}
 */
export function runLockModelCheck(overrides = {}) {
    const bounds = { ...DEFAULT_BOUNDS, ...overrides };
    const initial = initialState(bounds);
    const nodes = [{ state: initial, parent: -1, action: 'Init' }];
    const visited = new Map([[canonicalKey(initial), 0]]);
    let transitionsExplored = 0;
    let sawReentrant = false;
    let sawMalformedReclaim = false;
    let sawExpiryReclaim = false;
    let sawOlderHandle = false;
    let sawStaleRelease = false;

    const initialViolation = checkSafety(initial);
    if (initialViolation) {
        return {
            ok: false,
            statesExplored: 1,
            transitionsExplored: 0,
            violation: { ...initialViolation, trace: ['Init'] },
            sawReentrant,
            sawMalformedReclaim,
            sawExpiryReclaim,
            sawOlderHandle,
            sawStaleRelease,
        };
    }

    let head = 0;
    while (head < nodes.length) {
        const current = nodes[head];
        const transitions = generateTransitions(current.state, bounds);
        for (const transition of transitions) {
            transitionsExplored += 1;
            if (transition.label.startsWith('ReentrantAcquire(') || transition.label.startsWith('InnerRelease(')) {
                sawReentrant = true;
            }
            if (transition.label.startsWith('ReleaseOlderHandle(')) {
                sawOlderHandle = true;
            }
            if (transition.label.startsWith('StaleRelease(')) {
                sawStaleRelease = true;
            }
            if (
                transition.label.startsWith('Acquire(') &&
                current.state.row &&
                current.state.row.kind === 'malformed'
            ) {
                sawMalformedReclaim = true;
            }
            if (
                transition.label.startsWith('Acquire(') &&
                current.state.row &&
                current.state.row.kind === 'canonical' &&
                current.state.row.expires < current.state.now
            ) {
                sawExpiryReclaim = true;
            }

            const key = canonicalKey(transition.state);
            if (visited.has(key)) {
                continue;
            }
            if (nodes.length >= bounds.maxStates) {
                return {
                    ok: false,
                    statesExplored: nodes.length,
                    transitionsExplored,
                    violation: {
                        invariant: 'StateBound',
                        detail: `Exceeded maxStates=${bounds.maxStates}.`,
                        trace: reconstructTrace(nodes, head),
                    },
                    sawReentrant,
                    sawMalformedReclaim,
                    sawExpiryReclaim,
                    sawOlderHandle,
                    sawStaleRelease,
                };
            }

            const index = nodes.length;
            visited.set(key, index);
            nodes.push({ state: transition.state, parent: head, action: transition.label });

            const violation = checkSafety(transition.state);
            if (violation) {
                return {
                    ok: false,
                    statesExplored: nodes.length,
                    transitionsExplored,
                    violation: { ...violation, trace: reconstructTrace(nodes, index) },
                    sawReentrant,
                    sawMalformedReclaim,
                    sawExpiryReclaim,
                    sawOlderHandle,
                    sawStaleRelease,
                };
            }
        }
        head += 1;
    }

    const liveness = checkLiveness(nodes);
    if (liveness) {
        return {
            ok: false,
            statesExplored: nodes.length,
            transitionsExplored,
            violation: { ...liveness, trace: reconstructTrace(nodes, liveness.stateIdx) },
            sawReentrant,
            sawMalformedReclaim,
            sawExpiryReclaim,
            sawOlderHandle,
            sawStaleRelease,
        };
    }

    if (!sawReentrant || !sawMalformedReclaim || !sawExpiryReclaim || !sawOlderHandle || !sawStaleRelease) {
        return {
            ok: false,
            statesExplored: nodes.length,
            transitionsExplored,
            violation: {
                invariant: 'Coverage',
                detail: `Model missed required paths: reentrant=${sawReentrant} malformed=${sawMalformedReclaim} expiry=${sawExpiryReclaim} olderHandle=${sawOlderHandle} staleRelease=${sawStaleRelease}.`,
                trace: [],
            },
            sawReentrant,
            sawMalformedReclaim,
            sawExpiryReclaim,
            sawOlderHandle,
            sawStaleRelease,
        };
    }

    return {
        ok: true,
        statesExplored: nodes.length,
        transitionsExplored,
        violation: null,
        sawReentrant,
        sawMalformedReclaim,
        sawExpiryReclaim,
        sawOlderHandle,
        sawStaleRelease,
        holderAfterExplore: liveHolder(nodes[0].state),
    };
}

export { DEFAULT_BOUNDS };
