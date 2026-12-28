/**
 * Bounded BFS model of the canonical wp-mem lease lock protocol
 * implemented by includes/locks.php.
 *
 * Actors share one option row. Transitions cover acquire, reentrant acquire,
 * renew, guarded write (renew immediately before the write), release, crash,
 * clock ticks / TTL expiry, and injection of malformed option rows.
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
        actors: state.actors.map((actor) => ({ ...actor })),
    };
}

function ownerId(state) {
    if (!state.row || state.row.kind !== 'canonical') {
        return -1;
    }
    const holder = state.actors.find((actor) => actor.token && actor.token === state.row.token);
    return holder ? holder.id : -2;
}

function canonicalKey(state) {
    const row = state.row
        ? `${state.row.kind}:${state.row.expires}:${ownerId(state)}`
        : 'none';
    const actors = state.actors
        .map((actor) => `${actor.id}:${actor.phase}:${actor.depth}:${actor.crashed ? 1 : 0}:${actor.token ? 1 : 0}`)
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
            parsed.ownedBy === actor.token,
    );

    if (holders.length > 1) {
        return {
            invariant: 'MutualExclusion',
            detail: `Actors ${holders.map((actor) => actor.id).join(',')} both hold the lock.`,
        };
    }

    for (const actor of holders) {
        if (!parsed.present || parsed.reclaimable || parsed.ownedBy !== actor.token) {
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
        if (actor.depth === 0 && actor.token) {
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
            next.row = {
                kind: 'canonical',
                expires: state.now + bounds.ttl,
                token,
                raw: `${state.now + bounds.ttl}:${token}`,
            };
            next.actors[actor.id].phase = 'holding';
            next.actors[actor.id].token = token;
            next.actors[actor.id].depth = 1;
            for (const other of next.actors) {
                if (other.id !== actor.id && other.token && other.token !== token) {
                    other.depth = 0;
                    other.token = '';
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
                raw: `${state.now + bounds.ttl}:${token}`,
            };
            next.actors[actor.id].token = token;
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
                raw: `${state.now + bounds.ttl}:${token}`,
            };
            next.actors[actor.id].token = token;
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
            if (parsed.ownedBy === actor.token) {
                next.row = null;
            }
            next.actors[actor.id].depth = 0;
            next.actors[actor.id].token = '';
            next.actors[actor.id].phase = 'idle';
            nexts.push({ label: `Release(${actor.id})`, state: next });
        }

        if (actor.depth > 0 || actor.phase !== 'idle') {
            const next = cloneState(state);
            next.actors[actor.id].crashed = true;
            next.actors[actor.id].phase = 'idle';
            next.actors[actor.id].depth = 0;
            next.actors[actor.id].token = '';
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
 * @param {Array<{state: object}>} nodes Explored BFS nodes.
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
 * @returns {{ok: boolean, statesExplored: number, transitionsExplored: number, violation: object|null, sawReentrant: boolean, sawMalformedReclaim: boolean, sawExpiryReclaim: boolean}}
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
        };
    }

    if (!sawReentrant || !sawMalformedReclaim || !sawExpiryReclaim) {
        return {
            ok: false,
            statesExplored: nodes.length,
            transitionsExplored,
            violation: {
                invariant: 'Coverage',
                detail: `Model missed required paths: reentrant=${sawReentrant} malformed=${sawMalformedReclaim} expiry=${sawExpiryReclaim}.`,
                trace: [],
            },
            sawReentrant,
            sawMalformedReclaim,
            sawExpiryReclaim,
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
        holderAfterExplore: liveHolder(nodes[0].state),
    };
}

export { DEFAULT_BOUNDS };
